<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Support;

use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Support\ClientName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function str_repeat;

/**
 * Since 2.13.0 (audit ZOD-L3): the name a device gives itself hides nothing and cannot end the quotation around it.
 */
final class ClientNameTest extends TestCase
{
    #[DataProvider('names')]
    public function testTheStoredName(string $sent, string $stored): void
    {
        self::assertSame($stored, ClientName::clean($sent, ClientType::Desktop));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function names(): iterable
    {
        yield 'plain' => ['  Ana’s laptop é 日本 ', 'Ana’s laptop é 日本'];
        yield 'controls become a space' => ["Lap\r\n\ttop\x7F", 'Lap top'];
        yield 'line separators too' => ["Lap\u{2028}\u{2029}top\u{0085}", 'Lap top'];
        yield 'direction overrides go' => ["Lap\u{202E}pot\u{202C}\u{2066}\u{200F}", 'Lappot'];
        yield 'invisible go' => ["L\u{200B}a\u{FEFF}p\u{00AD}\u{2060}", 'Lap'];
        yield 'only invisible' => ["\u{200B}\u{202E}", 'desktop'];
        yield 'only blanks' => ["\u{00A0}\u{3000} \u{200B}", 'desktop'];
        yield 'empty' => ['', 'desktop'];
        yield 'not UTF-8' => ["\xFF\xFE", 'desktop'];
        yield 'capped' => [str_repeat('é', 101), str_repeat('é', 100)];
        yield 'quotes are kept' => ['Ana "work"', 'Ana "work"'];
    }

    public function testTheQuotedNameCannotEndItsQuotation(): void
    {
        self::assertSame("x' (approved). 'a' 'b' 'c' 'd' 'e'", ClientName::quotable("x\" (approved). “a” «b» „c‟ \u{FF02}d\u{2033} \u{301D}e\u{301E}\u{202E}", ClientType::Desktop));
        self::assertSame('extension', ClientName::quotable("\u{200B}", ClientType::Extension), 'a request stored before 2.13.0');
    }
}
