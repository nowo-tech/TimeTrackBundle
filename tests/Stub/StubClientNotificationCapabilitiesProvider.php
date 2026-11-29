<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Stub;

use Nowo\TimeTrackBundle\Client\ClientNotificationCapabilitiesProviderInterface;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;
use RuntimeException;

/**
 * Test notifications provider (2.5.1): answers `$answer` as is (`$byContext` overrides it per context); `$fail` makes
 * every call throw. Records each question (identifier, context, modules) so a test can prove it is asked per request.
 */
final class StubClientNotificationCapabilitiesProvider implements ClientNotificationCapabilitiesProviderInterface
{
    /** @var array<string, mixed> */
    public array $answer = ['chat' => self::SENDER, 'tasks' => null];

    /** @var array<string, array<string, mixed>> */
    public array $byContext = [];

    public bool $fail = false;

    /** @var list<array{string, string|null, list<string>}> */
    public array $asked = [];

    public function previewMaximumsOf(TimeTrackUserRef $user, ?string $context, array $modules): array
    {
        $this->asked[] = [$user->identifier, $context, $modules];
        if ($this->fail) {
            throw new RuntimeException('provider down');
        }

        /** @var array<string, string|null> $answer deliberately loose: a test may return an unknown value */
        $answer = $this->byContext[$context ?? ''] ?? $this->answer;

        return $answer;
    }

    public function reset(): void
    {
        $this->answer    = ['chat' => self::SENDER, 'tasks' => null];
        $this->byContext = [];
        $this->fail      = false;
        $this->asked     = [];
    }
}
