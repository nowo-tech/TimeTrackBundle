<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use InvalidArgumentException;

/**
 * Since 2.17.0 (Beacon spec 324): the small decoration of a {@see ClientSeason} (`GET me.season.ornament`), e.g. an SVG
 * the clients render only with `<img>`, never inline.
 *
 * - `key`: an OPEN slug ({@see ClientSeasonRules::KEY_PATTERN}, 1–40 characters; e.g. `leaf`, `pumpkin`). Only its
 *   shape is checked; clients ignore a key they do not know.
 * - `url`: same rules as {@see ClientSeasonScene::$url}. When it may not be published for a request, the season is kept
 *   and `ornament` is sent as null.
 *
 * Immutable and stateless (FrankenPHP worker mode, kernel reset false).
 */
final readonly class ClientSeasonOrnament
{
    public string $key;

    public string $url;

    /**
     * @throws InvalidArgumentException a key or URL of the wrong shape
     */
    public function __construct(string $key, string $url)
    {
        $this->key = ClientSeasonRules::key($key, 'The season ornament key');
        $this->url = ClientSeasonRules::url($url, 'The season ornament url');
    }
}
