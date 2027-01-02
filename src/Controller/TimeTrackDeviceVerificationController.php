<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Controller;

use Nowo\TimeTrackBundle\Client\DeviceScopeRequest;
use Nowo\TimeTrackBundle\Entity\DeviceAuthorization;
use Nowo\TimeTrackBundle\Exception\DeviceAuthorizationNotPendingException;
use Nowo\TimeTrackBundle\Exception\DeviceAuthorizationRefusedException;
use Nowo\TimeTrackBundle\Exception\DeviceCodeAttemptsExceededException;
use Nowo\TimeTrackBundle\Exception\DeviceConfirmationsChangedException;
use Nowo\TimeTrackBundle\Form\DeviceDecisionType;
use Nowo\TimeTrackBundle\Form\DeviceUserCodeType;
use Nowo\TimeTrackBundle\Security\TimeTrackAccessCheckerInterface;
use Nowo\TimeTrackBundle\Service\DeviceAuthorizationService;
use Nowo\TimeTrackBundle\Ui\TimeTrackPages;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_filter;
use function array_values;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * Optional default device verification page (contract v0.2 §2/§6; route `client_api.device_flow.default_page`, on by
 * default when the device flow is enabled; hosts with their own page, like Beacon, turn it off and call
 * {@see DeviceAuthorizationService} themselves). Session-authenticated (behind the host firewall), signed-in user
 * only: enter the user code → see client name, type and scopes → approve or deny (CSRF bound to action and request).
 */
final class TimeTrackDeviceVerificationController extends AbstractController
{
    public const TEMPLATE_CODE = '@NowoTimeTrackBundle/time_track/device_code.html.twig';

    public const TEMPLATE_CONFIRM = '@NowoTimeTrackBundle/time_track/device_confirm.html.twig';

    /** Since 2.7.0: step 2 of a request offering several scope families (one checkbox per family). */
    public const TEMPLATE_FAMILIES = '@NowoTimeTrackBundle/time_track/device_families.html.twig';

    /**
     * @param bool $allowUnauthenticated Demo-only bypass of the access checker (the page still needs a signed-in user)
     */
    public function __construct(
        private readonly DeviceAuthorizationService $deviceService,
        private readonly TimeTrackAccessCheckerInterface $accessChecker,
        private readonly TimeTrackPages $pages,
        private readonly ?TranslatorInterface $translator = null,
        private readonly bool $allowUnauthenticated = false,
    ) {
    }

    /**
     * GET: code form (prefilled from `?code=`); POST: code lookup, or approve / deny of a request. Every answer forbids
     * framing (`X-Frame-Options: DENY`, CSP `frame-ancestors 'none'`: a framed page pre-filled with an attacker's code
     * would be a two-click clickjacking target) and caching.
     */
    #[Route('/tools/time-track/device', name: 'nowo_time_track_device_verify', methods: ['GET', 'POST'])]
    public function verify(Request $request): Response
    {
        $response = $this->handle($request);
        // @igor-ignore - Request-scoped value or I/O delegate (response, clock value, repository call); no worker state.
        $response->headers->add(['X-Frame-Options' => 'DENY', 'Content-Security-Policy' => "frame-ancestors 'none'", 'Cache-Control' => 'no-store, private']);

        return $response;
    }

    private function handle(Request $request): Response
    {
        $user = $this->getUser();
        if (!$user instanceof UserInterface || (!$this->allowUnauthenticated && !$this->accessChecker->canAccess($user))) {
            throw new AccessDeniedException('Sign in to connect a device.');
        }

        if ($request->isMethod('POST') && $request->request->has('decision')) {
            return $this->decide($request, $user);
        }

        $form = $this->factory()->create(DeviceUserCodeType::class, ['user_code' => $request->query->getString('code')]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{user_code: string} $data */
            $data = $form->getData();

            try {
                $authorization = $this->deviceService->findPending($data['user_code'], $user);
            } catch (DeviceCodeAttemptsExceededException) {
                $authorization = null;
                $form->get('user_code')->addError(new FormError($this->trans('device.too_many_attempts')));
            }

            // Since 2.2.0 (audit ZBV-L1): a request whose scope family is no longer registered is never shown.
            if ($authorization instanceof DeviceAuthorization && !$this->deviceService->isFamilyAvailable($authorization)) {
                return $this->result('device.expired', 'warning');
            }
            // Since 2.4.0 (Beacon spec 262): a family the host does not let this user use is never shown; the request is
            // denied at once, so the device stops polling (`access_denied`) instead of waiting for the expiry.
            // Since 2.7.0: a multi-family request with no family the user may approve is handled the same way.
            if ($authorization instanceof DeviceAuthorization && (!$this->deviceService->isGrantableTo($authorization, $user) || $this->deviceService->approvableFamilies($authorization, $user) === [])) {
                return $this->notGranted($authorization, $user, $request);
            }
            if ($authorization instanceof DeviceAuthorization) {
                return $this->confirm($authorization, $user);
            }

            if ($form->get('user_code')->getErrors()->count() === 0) {
                $form->get('user_code')->addError(new FormError($this->trans('device.invalid_code')));
            }
        }

        return $this->render(self::TEMPLATE_CODE, ['page' => $this->pages->deviceCodePage($form->createView())] + $this->pages->layoutContext());
    }

    private function decide(Request $request, UserInterface $user): Response
    {
        $decision      = $request->request->getString('decision');
        $authorization = $this->deviceService->findPendingById($request->request->getString('request'));
        if (!in_array($decision, ['approve', 'deny'], true) || !$authorization instanceof DeviceAuthorization) {
            return $this->result('device.expired', 'warning');
        }

        $form = $this->decisionForm($authorization, $decision, $user, false);
        $form->handleRequest($request);
        // Since 2.7.0 (audit ZFZ-I5): a valid CSRF token with a family the person may no longer approve (the list changed
        // since the page was shown, or a forged value) shows the request again with the current list; nothing is decided.
        if ($form->isSubmitted() && $form->getErrors()->count() === 0 && $form->has('families') && !$form->get('families')->isValid()) {
            return $this->confirm($authorization, $user);
        }
        if (!$form->isSubmitted() || !$form->isValid()) {
            throw new AccessDeniedException('Invalid CSRF token.');
        }
        // Since 2.14.0 (audit ZOD-v-L1): the families to confirm changed since the page was shown (the host changed a
        // family's exchange setting): a box ticked beforehand would confirm a family nobody ticked, an empty one would
        // approve without its box. The request is shown again as it is now; nothing is decided. approve() compares the
        // same list again under the request's lock (audit ZPF-I1).
        $shown = $this->shownConfirmations($request);
        if ($decision === 'approve' && $shown !== $this->deviceService->confirmationsOf($authorization)) {
            return $this->confirm($authorization, $user);
        }

        try {
            if ($decision === 'approve') {
                // Since 2.7.0 (Q-BD-6 option B): only the ticked families are approved; nothing ticked denies the request.
                // Since 2.13.0 (audit ZOD-M1) also for the only family of a request, when its exchange is denied. No box left:
                // the person lost every family of the request since the page was shown.
                if ($this->hasBoxes($authorization) && !$form->has('families')) {
                    return $this->notGranted($authorization, $user, $request);
                }
                $ticked = $form->has('families') ? $this->tickedFamilies($form) : null;
                if ($ticked === []) {
                    $this->deviceService->deny($authorization, $user, $request->getClientIp(), DeviceAuthorizationRefusedException::NOTHING_SELECTED);

                    return $this->result('device.nothing_ticked', 'info');
                }
                // What the person ticked is what they confirmed: the page never ticks a family of denied exchange itself.
                $this->deviceService->approve($authorization, $user, $request->getClientIp(), $ticked, $ticked ?? [], $shown, $this->shownScopes($request));

                return $this->result('device.approved', 'success');
            }

            $this->deviceService->deny($authorization, $user, $request->getClientIp());
        } catch (DeviceConfirmationsChangedException) {
            return $this->confirm($authorization, $user);
        } catch (DeviceAuthorizationNotPendingException) {
            // Since 1.27.0: decided, exchanged or expired by another request meanwhile (a double submit, another tab).
            return $this->result('device.expired', 'warning');
        } catch (DeviceAuthorizationRefusedException $refused) {
            // Since 2.2.0 (audit ZBV-M1, ZBV-L1): refused and denied under the lock, nothing issued.
            return match ($refused->reason) {
                DeviceAuthorizationRefusedException::LINK_MISMATCH      => $this->result('device.link_mismatch', 'warning'),
                DeviceAuthorizationRefusedException::FAMILY_NOT_GRANTED => $this->result('device.not_granted', 'warning'),
                DeviceAuthorizationRefusedException::NOT_CONFIRMED      => $this->result('device.nothing_ticked', 'info'),
                default                                                 => $this->result('device.expired', 'warning'),
            };
        }

        return $this->result('device.denied', 'info');
    }

    /**
     * Since 2.7.0: the family keys ticked in the approve form.
     *
     * @param FormInterface<mixed> $form
     *
     * @return list<string>
     */
    private function tickedFamilies(FormInterface $form): array
    {
        $ticked = $form->has('families') ? $form->get('families')->getData() : [];

        return is_array($ticked) ? array_values(array_filter($ticked, is_string(...))) : [];
    }

    private function notGranted(DeviceAuthorization $authorization, UserInterface $user, Request $request): Response
    {
        $this->deviceService->denyNotGranted($authorization, $user, $request->getClientIp());

        return $this->result('device.not_granted', 'warning');
    }

    private function confirm(DeviceAuthorization $authorization, UserInterface $user): Response
    {
        // Since 2.16.0 (audit ZPK-v-1): asked once; the same list fills the form (boxes, shown_scopes) and the page.
        $approvable = $this->deviceService->approvableFamilies($authorization, $user);
        $approve    = $this->decisionForm($authorization, 'approve', $user, true, $approvable)->createView();
        $deny       = $this->decisionForm($authorization, 'deny', $user)->createView();
        if ($this->hasBoxes($authorization)) {
            return $this->render(self::TEMPLATE_FAMILIES, ['page' => $this->pages->deviceFamiliesPage($authorization, $approve, $deny, $this->trans('reports.source_' . $authorization->getClientType()->value))] + $this->pages->layoutContext());
        }

        // Since 2.16.0 (Beacon 2026-12-23): only the scopes the person may hold are shown; approve() grants no other.
        if ($approvable === []) {
            return $this->result('device.not_granted', 'warning');
        }

        return $this->render(self::TEMPLATE_CONFIRM, ['page' => $this->pages->deviceConfirmPage($authorization, $approve, $deny, $approvable[0]->scopes)] + $this->pages->layoutContext());
    }

    /**
     * Since 2.13.0 (audit ZOD-M1): whether the approve form has one box per family: several are offered, or the only one
     * must be confirmed by the person ({@see DeviceAuthorizationService::needsConfirmation()}).
     */
    private function hasBoxes(DeviceAuthorization $authorization): bool
    {
        return $authorization->isMultiFamily() || $this->deviceService->needsConfirmation($authorization->getScopeFamily());
    }

    /**
     * Since 2.14.0 (audit ZOD-v-L1): the families that needed a confirmation when the page was shown (the approve form's
     * hidden field, comma-separated). A form without the field (a page shown before 2.14.0) showed none, so it differs
     * when any family needs one now. A value that is not text never reaches here (the form is invalid: 403).
     *
     * @return list<string>
     */
    private function shownConfirmations(Request $request): array
    {
        $posted = $request->request->all()[DeviceDecisionType::CONFIRMATIONS] ?? '';

        return is_string($posted) && $posted !== '' ? explode(',', $posted) : [];
    }

    /**
     * Since 2.16.0 (audit ZPK-2): the approve form's hidden JSON field, family => scopes shown.
     *
     * @param list<DeviceScopeRequest> $shown
     */
    private function shownScopesValue(array $shown): string
    {
        $value = [];
        foreach ($shown as $family) {
            $value[$family->family] = $family->scopes;
        }

        return json_encode((object) $value, JSON_THROW_ON_ERROR);
    }

    /**
     * Since 2.16.0 (audit ZPK-2): the scopes the page showed per family (the approve form's hidden JSON field). Null for
     * a form without the field (a page shown before 2.16.0 listed every requested scope); a value that is not a JSON
     * object of lists shows nothing, so nothing is granted.
     *
     * @return array<string, list<string>>|null
     */
    private function shownScopes(Request $request): ?array
    {
        $posted = $request->request->all()[DeviceDecisionType::SHOWN_SCOPES] ?? null;
        if (!is_string($posted)) {
            return null;
        }
        $decoded = json_decode($posted, true);
        $shown   = [];
        foreach (is_array($decoded) ? $decoded : [] as $family => $scopes) {
            if (is_string($family) && is_array($scopes)) {
                $shown[$family] = array_values(array_filter($scopes, is_string(...)));
            }
        }

        return $shown;
    }

    private function result(string $messageKey, string $tone): Response
    {
        return $this->render(self::TEMPLATE_CONFIRM, ['page' => $this->pages->deviceResultPage($messageKey, $tone)] + $this->pages->layoutContext());
    }

    /**
     * @param bool $forPage Since 2.16.0: the form is shown (its hidden `shown_scopes` value is filled), not read from a post
     * @param list<DeviceScopeRequest>|null $shownFamilies Since 2.16.0 (audit ZPK-v-1): the families the page shows, asked once by the caller (null = asked here)
     *
     * @return FormInterface<mixed>
     */
    private function decisionForm(DeviceAuthorization $authorization, string $decision, UserInterface $user, bool $forPage = true, ?array $shownFamilies = null): FormInterface
    {
        // Since 2.7.0: the approve form of a multi-family request has one checkbox per family the user may approve.
        // Since 2.13.0 a family whose device token exchange is denied is not ticked beforehand, and has its box also when it
        // is the only one requested.
        // Since 2.16.0 the families are asked for the page too (its shown scopes); a posted form only needs its boxes, so
        // the host is asked no more often than before when the decision is read.
        $boxes      = $this->hasBoxes($authorization);
        $shown      = $decision === 'approve' && ($forPage || $boxes) ? ($shownFamilies ?? $this->deviceService->approvableFamilies($authorization, $user)) : [];
        $approvable = $boxes ? $shown : [];
        $families   = $approvable === [] ? [] : $this->pages->familyChoices($approvable, $this->translator?->trans('device.family_time', [], 'NowoTimeTrackBundle'), $this->translator?->trans('device.scope_identity_read', [], 'NowoTimeTrackBundle'));

        return $this->factory()->createNamed('', DeviceDecisionType::class, ['decision' => $decision, 'request' => $authorization->getId()], [
            'csrf_token_id' => $this->deviceService->csrfTokenId($decision, $authorization),
            'id_suffix'     => $decision,
            'families'      => $families,
            'ticked'        => $this->deviceService->preselectedFamilies($approvable),
            // Since 2.14.0 (audit ZOD-v-L1): compared with the families to confirm when the form is sent.
            'confirmations' => $decision === 'approve' ? implode(',', $this->deviceService->confirmationsOf($authorization)) : null,
            // Since 2.16.0 (audit ZPK-2): the scopes shown per family; approve() grants only those still visible.
            // The posted value is read from the request (shownScopes()); the field only has to exist on the posted form.
            'shown_scopes' => $decision === 'approve' ? ($forPage ? $this->shownScopesValue($shown) : '') : null,
            // A box ticked on a page shown before its family was withdrawn is no forged request: it is answered below.
            'allow_extra_fields' => $decision === 'approve' && $families === [],
        ]);
    }

    private function factory(): FormFactoryInterface
    {
        /** @var FormFactoryInterface $factory */
        $factory = $this->container->get('form.factory');

        return $factory;
    }

    private function trans(string $key): string
    {
        return $this->translator instanceof TranslatorInterface ? $this->translator->trans($key, [], 'NowoTimeTrackBundle') : $key;
    }
}
