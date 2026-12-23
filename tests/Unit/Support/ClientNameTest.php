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
        // Since 2.14.0 (audit ZOD-v-I2).
        yield 'blank fillers go' => ["L\u{2800}a\u{3164}p\u{115F}\u{1160}\u{FFA0}t\u{034F}o\u{FE0F}p\u{180B}\u{17B4}\u{E0100}", 'Laptop'];
        yield 'only blank fillers' => ["\u{2800}\u{3164} \u{FFA0}", 'desktop'];
        yield 'the cap leaves no space at the end' => [str_repeat('a', 99) . ' b', str_repeat('a', 99)];
        yield 'apostrophes are kept when stored' => ["Ana''s", "Ana''s"];
        // Since 2.14.0 (audit ZPF-I3).
        yield 'composed (NFC), never NFKC' => ["Jose\u{0301} \u{FB01}le ①", "Jos\u{00E9} \u{FB01}le ①"];
        yield 'at most two combining marks per character' => ['a' . str_repeat("\u{0336}", 90) . "b\u{0301}\u{0308}", "a\u{0336}\u{0336}b\u{0301}\u{0308}"];
        yield 'runs of spaces become one' => ["Lap\u{3000}\u{3000}\u{2003}top \u{200A} pc", 'Lap top pc'];
        yield 'musical null notehead goes' => ["Lap\u{1D159}top", 'Laptop'];
    }

    public function testTheQuotedNameCannotEndItsQuotation(): void
    {
        self::assertSame("x' (approved). 'a' 'b' 'c' 'd' 'e'", ClientName::quotable("x\" (approved). “a” «b» „c‟ \u{FF02}d\u{2033} \u{301D}e\u{301E}\u{202E}", ClientType::Desktop));
        self::assertSame('extension', ClientName::quotable("\u{200B}", ClientType::Extension), 'a request stored before 2.13.0');
        // Since 2.14.0 (audit ZOD-v-I2): more double-quote look-alikes, and single ones in a row.
        self::assertSame("a' b' c' d' e' f' g' Ana’s", ClientName::quotable("a\u{02BA} b\u{05F4} c'' d\u{2019}\u{2019} e`\u{00B4} f\"' g\u{02DD} Ana’s", ClientType::Desktop));
        self::assertSame("x' (approved)", ClientName::quotable("x\u{2800}\u{FE0F}'' (approved)", ClientType::Desktop), 'a blank between two marks is no gap');
        // Since 2.14.0 (audit ZPF-I3): more look-alikes of a closing double quote, doubled single ones, and two
        // apostrophes joined by a hair space (which becomes a plain, visible space).
        self::assertSame("a' b' c' d' e' f' g' h'", ClientName::quotable("a\u{02EE} b\u{3003} c\u{275D} d\u{275E} e\u{2E42} f\u{1F676} g\u{1F678} h\u{1F677}", ClientType::Desktop));
        self::assertSame("a' b' c' d' e'", ClientName::quotable("a\u{A78C}\u{A78C} b\u{055A}\u{055A} c\u{1FBF}\u{1FBF} d\u{1FBD}\u{1FBD} e\u{275B}\u{275C}", ClientType::Desktop));
        self::assertSame("x' ' (approved)", ClientName::quotable("x'\u{200A}' (approved)", ClientType::Desktop));
    }
}
