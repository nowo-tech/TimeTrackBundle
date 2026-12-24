<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Nowo\TimeTrackBundle\Service\DeviceAuthorizationService;
use Override;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;

use function array_values;
use function is_string;

/**
 * Approve / deny form of a device request on the default verification page: hidden `decision` and `request` fields
 * (flat names, empty block prefix) and a CSRF token bound to the action and the request id
 * ({@see DeviceAuthorizationService::csrfTokenId()}, required option `csrf_token_id`).
 *
 * @extends AbstractType<array{decision?: string|null, request?: string|null, families?: list<string>}>
 */
#[FormKitConfig(TimerActionType::FORM_KIT_PROFILE)]
final class DeviceDecisionType extends AbstractType
{
    use FormOptionsTrait;

    /** Since 2.14.0: name of the hidden field with the families shown as needing a confirmation (option `confirmations`). */
    public const CONFIRMATIONS = 'confirmations';

    /** Since 2.16.0 (audit ZPK-2): name of the hidden field with the scopes the page shows per family (option `shown_scopes`, JSON). */
    public const SHOWN_SCOPES = 'shown_scopes';

    /**
     * @param FormBuilderInterface<mixed> $builder
     * @param array<string, mixed> $options
     */
    #[Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        foreach (['decision', 'request'] as $name) {
            if (!isset($this->formOptionsMerger)) {
                $builder->add($name, HiddenType::class);

                continue;
            }

            $this->addWithDefaults($builder, $name, HiddenType::class, ['label' => null]);
        }

        // Since 2.14.0 (audit ZOD-v-L1): the families the page shows as needing a confirmation, as it shows them.
        if (is_string($options['confirmations'])) {
            $field = ['data' => $options['confirmations'], 'empty_data' => '', 'mapped' => false];
            if (isset($this->formOptionsMerger)) {
                $this->addWithDefaults($builder, self::CONFIRMATIONS, HiddenType::class, ['label' => null] + $field);
            } else {
                $builder->add(self::CONFIRMATIONS, HiddenType::class, $field);
            }
        }

        // Since 2.16.0 (audit ZPK-2): the scopes the page shows per family; approve() grants no other.
        if (is_string($options['shown_scopes'])) {
            $field = ['data' => $options['shown_scopes'], 'empty_data' => '', 'mapped' => false];
            if (isset($this->formOptionsMerger)) {
                $this->addWithDefaults($builder, self::SHOWN_SCOPES, HiddenType::class, ['label' => null] + $field);
            } else {
                $builder->add(self::SHOWN_SCOPES, HiddenType::class, $field);
            }
        }

        /** @var array<string, string> $families */
        $families = $options['families'];
        if ($families === []) {
            return;
        }
        // Since 2.7.0 (Q-BD-6 option B): one checkbox per family the user may approve, all ticked (since 2.13.0 those of
        // the option `ticked`, when given); only the ticked families posted are approved (deny by default).
        $choice = [
            'choices'                   => $families,
            'expanded'                  => true,
            'multiple'                  => true,
            'required'                  => false,
            'data'                      => $options['ticked'] ?? array_values($families),
            'label'                     => 'device.families',
            'help'                      => 'device.families_help',
            'translation_domain'        => 'NowoTimeTrackBundle',
            'choice_translation_domain' => false,
        ];
        if (!isset($this->formOptionsMerger)) {
            $builder->add('families', ChoiceType::class, $choice);

            return;
        }
        $this->addWithDefaults($builder, 'families', ChoiceType::class, $choice);
    }

    /**
     * @param FormView<mixed> $view
     * @param FormInterface<mixed> $form
     * @param array<string, mixed> $options
     */
    #[Override]
    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        foreach ($view->children as $child) {
            $child->vars['id'] .= '_' . $options['id_suffix'];
        }
    }

    /**
     * POST, CSRF on (`csrf_token_id` required), `id_suffix` keeps the two forms' HTML ids unique. Since 2.7.0 `families`
     * (label => family key) adds one checkbox per family of a multi-family request (approve form only). Since 2.13.0
     * `ticked` lists the family keys ticked beforehand (null = all). Since 2.14.0 `confirmations` (a string) adds the
     * hidden field {@see self::CONFIRMATIONS} with that value (null = no field). Since 2.16.0 `shown_scopes` (a JSON
     * string, family => scopes) adds the hidden field {@see self::SHOWN_SCOPES} (null = no field).
     */
    #[Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'method'          => 'POST',
            'csrf_protection' => true,
            'csrf_field_name' => '_token',
            'id_suffix'       => 'decision',
            'families'        => [],
            'ticked'          => null,
            'confirmations'   => null,
            'shown_scopes'    => null,
        ]);
        $resolver->setRequired('csrf_token_id');
        $resolver->setAllowedTypes('csrf_token_id', 'string');
        $resolver->setAllowedTypes('id_suffix', 'string');
        $resolver->setAllowedTypes('families', 'array');
        $resolver->setAllowedTypes('ticked', ['null', 'array']);
        $resolver->setAllowedTypes('confirmations', ['null', 'string']);
        $resolver->setAllowedTypes('shown_scopes', ['null', 'string']);
    }

    /**
     * Empty block prefix: the fields post flat (`_token`, `decision`, `request`).
     */
    #[Override]
    public function getBlockPrefix(): string
    {
        return '';
    }
}
