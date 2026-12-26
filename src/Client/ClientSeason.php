<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Since 2.17.0 (Beacon spec 324): the season the clients decorate their screens with until `validUntil`, returned by a
 * host {@see ClientUserSeasonSourceInterface} and published as `GET me.season`.
 *
 * - `key`: an OPEN slug ({@see ClientSeasonRules::KEY_PATTERN}, 1–40 characters; e.g. `winter`, `autumn`,
 *   `halloween`). Only its shape is checked, never a list: clients ignore a key they do not know and still show the
 *   scene and the greetings; a new key means a new season.
 * - `greeting`: plain text, at most {@see self::GREETING_MAX_LENGTH} characters; it may hold the first word of the
 *   person's display name.
 * - `greetingAnonymous`: the same greeting without the person's name (the desktop lock screen), same rules, but since
 *   2.17.1 it may be empty (`''`, also when the text is only invisible characters): a day with a personal greeting only
 *   (e.g. a birthday outside any season) has no anonymous one. `greeting` stays required.
 * - `validUntil`: converted to UTC. Past or now: the season is not sent. More than
 *   {@see ClientSeasonPresenter::HORIZON_DAYS} days ahead: the season is dropped (warning).
 *
 * The greetings are cleaned with the `daysOff` label rules ({@see ClientSeasonRules::text()}) and never cut: a longer
 * text throws. Immutable and stateless (FrankenPHP worker mode, kernel reset false).
 */
final readonly class ClientSeason
{
    /** Longest greeting, in grapheme clusters (user-perceived characters). */
    public const GREETING_MAX_LENGTH = 120;

    /** Longest greeting, in bytes. */
    public const GREETING_MAX_BYTES = 480;

    public string $key;

    public ClientSeasonScene $scene;

    public string $greeting;

    public string $greetingAnonymous;

    public DateTimeImmutable $validUntil;

    public ?ClientSeasonOrnament $ornament;

    /**
     * @throws InvalidArgumentException a key or greeting of the wrong shape
     */
    public function __construct(string $key, ClientSeasonScene $scene, string $greeting, string $greetingAnonymous, DateTimeInterface $validUntil, ?ClientSeasonOrnament $ornament = null)
    {
        $this->key               = ClientSeasonRules::key($key, 'The season key');
        $this->scene             = $scene;
        $this->greeting          = ClientSeasonRules::text($greeting, 'The season greeting', self::GREETING_MAX_LENGTH, self::GREETING_MAX_BYTES);
        $this->greetingAnonymous = ClientSeasonRules::text($greetingAnonymous, 'The season greeting_anonymous', self::GREETING_MAX_LENGTH, self::GREETING_MAX_BYTES, true);
        $this->validUntil        = DateTimeImmutable::createFromInterface($validUntil)->setTimezone(new DateTimeZone('UTC'));
        $this->ornament          = $ornament;
    }
}
