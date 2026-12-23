<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Support;

use Normalizer;
use Nowo\TimeTrackBundle\Enum\ClientType;

use function class_exists;
use function is_string;
use function mb_substr;
use function preg_replace;

/**
 * Since 2.13.0 (audit ZOD-L3): the name a device gives itself. Whoever starts a device request chooses it, so it is only
 * a claim: it must not hide or reorder text, and on the approval page it must not read as the page's own words.
 */
final class ClientName
{
    public const MAX_LENGTH = 100;

    /** Every double quotation mark a language of the bundle, or a look-alike, could close the quoted name with. */
    private const QUOTES = '/["\x{00AB}\x{00BB}\x{02BA}\x{02DD}\x{02EE}\x{05F4}\x{201C}-\x{201F}\x{2033}\x{2034}\x{2036}\x{2037}\x{2057}\x{275D}\x{275E}\x{2E42}\x{3003}\x{301D}-\x{301F}\x{FF02}\x{1F676}-\x{1F678}]/u';

    /** Since 2.14.0: two or more single quotation marks or look-alikes in a row, which read as a double one. */
    private const APOSTROPHES = '/[\'`\x{00B4}\x{02B9}\x{02BB}-\x{02BD}\x{055A}\x{05F3}\x{1FBD}\x{1FBF}\x{2018}-\x{201B}\x{2032}\x{2035}\x{275B}\x{275C}\x{A78C}\x{FF07}]{2,}/u';

    /**
     * Since 2.14.0: characters that are not `\p{C}` but show nothing, or nothing a reader can see: fillers that render
     * blank (Hangul, Braille), the combining grapheme joiner, variation selectors and the Khmer and Mongolian invisible
     * signs, and (U+1D159) a musical null notehead.
     */
    private const BLANK = '/[\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{2800}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{1D159}\x{E0100}-\x{E01EF}]+/u';

    /**
     * The name as stored: line breaks and control characters become spaces, invisible and direction characters
     * (`\p{C}`: zero-width, bidirectional overrides, …) go, trimmed, capped. The client type when nothing is left.
     * Since 2.14.0 the name is put in Unicode normalisation form C first (never NFKC: it would change real names), the
     * characters that render blank go too (fillers, variation selectors, …), a character carries at most two combining
     * marks, every run of spaces (wide, narrow, ideographic) becomes one space, and the cap leaves no space at the end.
     */
    public static function clean(string $name, ClientType $clientType): string
    {
        $composed = class_exists(Normalizer::class) ? Normalizer::normalize($name, Normalizer::FORM_C) : false;
        $spaced   = (string) preg_replace('/[\p{Cc}\x{2028}\x{2029}]+/u', ' ', is_string($composed) ? $composed : $name);
        $clean    = self::trim((string) preg_replace(['/\p{C}+/u', self::BLANK, '/(\p{M}{2})\p{M}+/u', '/\p{Z}+/u'], ['', '', '$1', ' '], $spaced));

        return $clean === '' ? $clientType->value : self::trim(mb_substr($clean, 0, self::MAX_LENGTH));
    }

    /**
     * The name to put between quotation marks: cleaned again (a request stored before 2.13.0), and with no double
     * quotation mark of its own, so it cannot end the quotation. Since 2.14.0 neither can single quotation marks in a
     * row: they become one.
     */
    public static function quotable(string $name, ClientType $clientType): string
    {
        return (string) preg_replace([self::QUOTES, self::APOSTROPHES], "'", self::clean($name, $clientType));
    }

    private static function trim(string $name): string
    {
        return (string) preg_replace('/^\p{Z}+|\p{Z}+$/u', '', $name);
    }
}
