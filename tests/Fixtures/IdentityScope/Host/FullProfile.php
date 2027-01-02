<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Fixtures\IdentityScope\Host;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Port\Internal\ClientUserDaysOffProviderInterface;
use Nowo\TimeTrackBundle\Port\Internal\ClientUserPrivacyProviderInterface;
use Nowo\TimeTrackBundle\Port\Internal\ClientUserProfileProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Since 2.18.0 (audit ZWB-v-1): a host profile provider with every optional part — working hours, days off with a
 * leave day, and a privacy block. Counts the time-data questions (none for an identity-only `GET me`).
 */
#[Autoconfigure(public: true)]
final class FullProfile implements ClientUserProfileProviderInterface, ClientUserDaysOffProviderInterface, ClientUserPrivacyProviderInterface
{
    /** @var list<string> the time-data questions asked (working hours, days off, privacy) */
    public array $asked = [];

    public function getDisplayName(UserInterface $user): string
    {
        return 'Ana Person';
    }

    public function getWorkingHours(UserInterface $user): array
    {
        $this->asked[] = 'workingHours';

        return ['timezone' => 'UTC', 'slots' => [['day' => 1, 'from' => '09:00', 'to' => '17:00']]];
    }

    public function getDaysOff(UserInterface $user, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $this->asked[] = 'daysOff';

        return [
            ['date' => $from->format('Y-m-d'), 'kind' => 'holiday', 'label' => 'Holiday'],
            ['date' => $from->modify('+1 day')->format('Y-m-d'), 'kind' => 'leave', 'label' => 'Sick leave'],
        ];
    }

    public function getPrivacy(UserInterface $user, ?string $locale): array
    {
        $this->asked[] = 'privacy';

        return ['url' => 'https://beacon.test/privacy', 'version' => '3', 'controllerName' => null, 'dpoContact' => null, 'noticeSummary' => 'Summary'];
    }

    public function reset(): void
    {
        $this->asked = [];
    }
}
