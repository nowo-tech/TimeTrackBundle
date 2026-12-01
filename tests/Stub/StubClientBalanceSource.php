<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Stub;

use InvalidArgumentException;
use Nowo\TimeTrackBundle\Client\ClientBalanceSourceInterface;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;
use Nowo\TimeTrackBundle\WorkingTime\BalanceReport;
use RuntimeException;

use function in_array;

/**
 * Since 2.8.0 (TT-4): a host balance register. `$available` lists the contexts with a balance; a range starting on
 * `$refusedFrom` is refused; `$empty` answers no report. Records every report asked.
 */
final class StubClientBalanceSource implements ClientBalanceSourceInterface
{
    /** @var list<string> */
    public array $available = ['org:acme', ''];

    public ?string $refusedFrom = null;

    public bool $empty = false;

    /** Audit ZGZ-I1: the register is down (isAvailable() throws). */
    public bool $fail = false;

    /** @var list<array{string|null, string, string, string}> user id, context, from, to */
    public array $asked = [];

    public function isAvailable(TimeTrackUserRef $user, string $contextKey): bool
    {
        if ($this->fail) {
            throw new RuntimeException('register down for ' . $contextKey);
        }

        return in_array($contextKey, $this->available, true);
    }

    public function report(TimeTrackUserRef $user, string $contextKey, string $from, string $to): ?BalanceReport
    {
        $this->asked[] = [$user->id, $contextKey, $from, $to];
        if ($from === $this->refusedFrom) {
            throw new InvalidArgumentException('closed month');
        }
        if ($this->empty) {
            return null;
        }
        $totals = ['expectedSeconds' => 28_800, 'workedSeconds' => 30_600, 'diffSeconds' => 1_800, 'overtimeSeconds' => 0];

        return new BalanceReport($from, $to, 'Europe/Madrid', [], [], $totals, null, [], 'register', true, ['id' => 'host', 'version' => '1'], []);
    }
}
