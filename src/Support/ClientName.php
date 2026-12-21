<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Support;

use Nowo\TimeTrackBundle\Enum\ClientType;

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
    private const QUOTES = '/["\x{00AB}\x{00BB}\x{201C}-\x{201F}\x{2033}\x{2036}\x{301D}-\x{301F}\x{FF02}]/u';

    /**
     * The name as stored: line breaks and control characters become spaces, invisible and direction characters
     * (`\p{C}`: zero-width, bidirectional overrides, …) go, trimmed, capped. The client type when nothing is left.
     */
    public static function clean(string $name, ClientType $clientType): string
    {
        $spaced = (string) preg_replace('/[\p{Cc}\x{2028}\x{2029}]+/u', ' ', $name);
        $clean  = (string) preg_replace(['/\p{C}+/u', '/^\p{Z}+|\p{Z}+$/u'], '', $spaced);

        return $clean === '' ? $clientType->value : mb_substr($clean, 0, self::MAX_LENGTH);
    }

    /**
     * The name to put between quotation marks: cleaned again (a request stored before 2.13.0), and with no double
     * quotation mark of its own, so it cannot end the quotation.
     */
    public static function quotable(string $name, ClientType $clientType): string
    {
        return (string) preg_replace(self::QUOTES, "'", self::clean($name, $clientType));
    }
}
