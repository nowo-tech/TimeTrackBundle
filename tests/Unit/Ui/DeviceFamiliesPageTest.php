<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Ui;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Client\ConfigDeviceScopeFamilyProvider;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamilyRegistry;
use Nowo\TimeTrackBundle\Client\DeviceScopeRequest;
use Nowo\TimeTrackBundle\Entity\DeviceAuthorization;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Ui\TimeTrackPages;
use Nowo\UiKitBundle\View\Label;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormView;

/**
 * Since 2.7.0: the checkbox labels of a multi-family request and its approval page (Approve is the form's submit, Deny
 * a header action).
 */
final class DeviceFamiliesPageTest extends TestCase
{
    public function testChoicesNameTheFamilyAndItsScopes(): void
    {
        $registry = new DeviceScopeFamilyRegistry([new ConfigDeviceScopeFamilyProvider(['chat' => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read your conversations']]])]);
        $families = [new DeviceScopeRequest('time', ['timer:read']), new DeviceScopeRequest('chat', ['chat:read']), new DeviceScopeRequest('voice', ['voice:call'])];

        self::assertSame(['Zeiterfassung (timer:read)' => 'time', 'Chat (Read your conversations)' => 'chat', 'voice (voice:call)' => 'voice'], (new TimeTrackPages(families: $registry))->familyChoices($families, 'Zeiterfassung'));
        self::assertSame(['Time tracking (timer:read)' => 'time', 'chat (chat:read)' => 'chat'], (new TimeTrackPages())->familyChoices([$families[0], $families[1]]));
    }

    /** Since 2.18.0 (audit ZWB-5): a time choice cut down to `identity:read` is named by what it grants. */
    public function testAnIdentityOnlyTimeChoiceIsNamedByTheIdentityScope(): void
    {
        $families = [new DeviceScopeRequest('time', ['identity:read']), new DeviceScopeRequest('chat', ['chat:read'])];

        self::assertSame(['Wer du bist' => 'time', 'chat (chat:read)' => 'chat'], (new TimeTrackPages())->familyChoices($families, 'Zeiterfassung', 'Wer du bist'));
        self::assertSame([TimeTrackPages::IDENTITY_LABEL => 'time'], (new TimeTrackPages())->familyChoices([$families[0]]));
    }

    public function testThePageIsAFormWithDenyInTheHeader(): void
    {
        $request = new DeviceAuthorization('d', 'u', ClientType::Desktop, 'Laptop', ['timer:read'], new DateTimeImmutable('2026-12-01 10:10'), new DateTimeImmutable('2026-12-01 10:00'), '203.0.113.0/24');
        $page    = (new TimeTrackPages())->deviceFamiliesPage($request, new FormView(), new FormView());

        self::assertInstanceOf(Label::class, $page->header->intro);
        self::assertSame(['%client%' => 'Laptop', '%network%' => '203.0.113.0/24', '%expires%' => '2026-12-01 10:10'], $page->header->intro->params);
        self::assertSame('time-track-device-deny', $page->secondaryActions[0]->attributes['data-testid'] ?? null);
        self::assertSame(['data-testid' => 'time-track-device-families'], $page->attributes);
    }
}
