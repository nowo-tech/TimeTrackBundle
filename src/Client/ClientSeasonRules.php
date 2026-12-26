<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use InvalidArgumentException;

use function function_exists;
use function grapheme_strlen;
use function is_int;
use function mb_strlen;
use function preg_match;
use function preg_replace;
use function sprintf;
use function str_contains;
use function strlen;

/**
 * Since 2.17.0 (Beacon spec 324): the intrinsic checks the season value objects ({@see ClientSeason},
 * {@see ClientSeasonScene}, {@see ClientSeasonOrnament}) run in their constructors. Pure functions, no state.
 *
 * @internal
 */
final class ClientSeasonRules
{
    /** A season or ornament key: lower-case ASCII words joined by single dashes (an OPEN list: never an enum). */
    public const KEY_PATTERN = '/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/';

    /** Longest key, in characters. */
    public const KEY_MAX_LENGTH = 40;

    /** Longest image URL, in bytes. */
    public const URL_MAX_BYTES = 2048;

    /**
     * The key when it has the shape of {@see self::KEY_PATTERN} and 1–{@see self::KEY_MAX_LENGTH} characters.
     *
     * @throws InvalidArgumentException otherwise
     */
    public static function key(string $key, string $field): string
    {
        if (strlen($key) > self::KEY_MAX_LENGTH || preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException(sprintf('%s must match %s with 1-%d characters.', $field, self::KEY_PATTERN, self::KEY_MAX_LENGTH));
        }

        return $key;
    }

    /**
     * The URL when it has an acceptable shape: 1–{@see self::URL_MAX_BYTES} bytes of valid UTF-8 with no whitespace,
     * control character or backslash. Whether it may be published (scheme, origin, path) is decided per request by
     * {@see ClientSeasonPresenter}.
     *
     * @throws InvalidArgumentException otherwise
     */
    public static function url(string $url, string $field): string
    {
        if ($url === '' || strlen($url) > self::URL_MAX_BYTES || str_contains($url, '\\') || preg_match('/[\s\p{Z}\p{Cc}]/u', $url) !== 0) {
            throw new InvalidArgumentException(sprintf('%s must be 1-%d bytes of UTF-8 with no whitespace, control character or backslash.', $field, self::URL_MAX_BYTES));
        }

        return $url;
    }

    /**
     * Plain text cleaned with the `daysOff` label rules ({@see ClientDaysOffNormalizer::label()}): control characters
     * and line / paragraph separators become a space, format characters (bidi, zero-width, BOM, soft hyphen, tag
     * characters) except ZWJ and the invisible fillers are removed, Unicode blanks are trimmed. The result must have at
     * most `$maxGraphemes` grapheme clusters (code points without ext-intl) and `$maxBytes` bytes; it may be empty only
     * when `$allowEmpty`. Nothing is cut: a longer text is refused, so a greeting is never shown truncated.
     *
     * @throws InvalidArgumentException on invalid UTF-8, an empty text that may not be empty, or a text too long
     */
    public static function text(string $text, string $field, int $maxGraphemes, int $maxBytes, bool $allowEmpty = false): string
    {
        if (preg_match('//u', $text) !== 1) {
            throw new InvalidArgumentException(sprintf('%s must be valid UTF-8.', $field));
        }
        $text = (string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]+/u', ' ', $text);
        $text = (string) preg_replace('/(?!\x{200D})[\p{Cf}\x{3164}\x{115F}\x{034F}\x{FFF9}-\x{FFFB}]/u', '', $text);
        $text = (string) preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $text);
        if ($text === '') {
            if ($allowEmpty) {
                return '';
            }

            throw new InvalidArgumentException(sprintf('%s must not be empty.', $field));
        }
        if (self::graphemes($text) > $maxGraphemes || strlen($text) > $maxBytes) {
            throw new InvalidArgumentException(sprintf('%s must have at most %d characters and %d bytes.', $field, $maxGraphemes, $maxBytes));
        }

        return $text;
    }

    /**
     * Grapheme clusters (user-perceived characters) of valid UTF-8; code points without ext-intl.
     */
    public static function graphemes(string $text): int
    {
        $length = function_exists('grapheme_strlen') ? grapheme_strlen($text) : null;

        return is_int($length) ? $length : mb_strlen($text, 'UTF-8');
    }
}
