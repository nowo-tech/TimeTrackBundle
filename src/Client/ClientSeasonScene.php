<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use InvalidArgumentException;

use function sprintf;

/**
 * Since 2.17.0 (Beacon spec 324): the background image of a {@see ClientSeason} (`GET me.season.scene`).
 *
 * - `url`: a root-relative path (`/…`, sent absolute on the client API origin) or an absolute https URL on that origin
 *   or on one of `client_api.season.allowed_origins`; checked per request by {@see ClientSeasonPresenter}. Its shape is
 *   checked here ({@see ClientSeasonRules::url()}). Serve it immutable (a content hash in the name).
 * - `width` / `height`: the image size in pixels, 1–{@see self::MAX_SIZE} (an outer bound; the host caps its assets).
 * - `alt`: plain text for screen readers, at most {@see self::ALT_MAX_LENGTH} characters, or `""` for a decorative image.
 *
 * Immutable and stateless (FrankenPHP worker mode, kernel reset false).
 */
final readonly class ClientSeasonScene
{
    /** Largest width or height, in pixels. */
    public const MAX_SIZE = 4096;

    /** Longest `alt`, in grapheme clusters. */
    public const ALT_MAX_LENGTH = 150;

    /** Longest `alt`, in bytes. */
    public const ALT_MAX_BYTES = 600;

    public string $url;

    public int $width;

    public int $height;

    public string $alt;

    /**
     * @param string $alt `""` for a decorative image; otherwise plain text, cleaned like the greetings
     *
     * @throws InvalidArgumentException a value outside its range or shape
     */
    public function __construct(string $url, int $width, int $height, string $alt = '')
    {
        if ($width < 1 || $width > self::MAX_SIZE || $height < 1 || $height > self::MAX_SIZE) {
            throw new InvalidArgumentException(sprintf('The season scene width and height must be 1-%d pixels.', self::MAX_SIZE));
        }
        $this->url    = ClientSeasonRules::url($url, 'The season scene url');
        $this->width  = $width;
        $this->height = $height;
        $this->alt    = ClientSeasonRules::text($alt, 'The season scene alt', self::ALT_MAX_LENGTH, self::ALT_MAX_BYTES, true);
    }
}
