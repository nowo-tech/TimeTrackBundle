<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Stub;

use Nowo\CorrelationContract\CorrelationId;
use Nowo\CorrelationContract\CorrelationIdProviderInterface;

/**
 * Since 2.5.0: a correlation id provider whose current id a test sets (null = outside any unit of work).
 */
final class StubCorrelationIdProvider implements CorrelationIdProviderInterface
{
    public ?string $current = null;

    public function current(): ?CorrelationId
    {
        return $this->current === null ? null : new CorrelationId($this->current);
    }

    public function currentOrGenerate(): CorrelationId
    {
        return $this->current() ?? CorrelationId::generate();
    }
}
