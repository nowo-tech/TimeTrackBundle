<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Enum;

use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Enum\TimeEntrySource;
use PHPUnit\Framework\TestCase;

final class EnumTest extends TestCase
{
    public function testClientTypeValues(): void
    {
        self::assertSame(ClientType::Extension, ClientType::from('extension'));
        self::assertSame(ClientType::Desktop, ClientType::from('desktop'));
    }

    public function testTimeEntrySourceValues(): void
    {
        self::assertSame(TimeEntrySource::Web, TimeEntrySource::from('web'));
    }
}
