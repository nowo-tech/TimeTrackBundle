<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Stub;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Client\ClientSeason;
use Nowo\TimeTrackBundle\Client\ClientSeasonOrnament;
use Nowo\TimeTrackBundle\Client\ClientSeasonScene;
use Nowo\TimeTrackBundle\Client\ClientUserSeasonSourceInterface;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;
use RuntimeException;

use function explode;
use function sprintf;

/**
 * Test season source (2.17.0): answers a season built from the question (the greeting names the identifier's local part
 * and the locale, so a test sees whose answer it got), or null with `$none`; `$fail` makes every call throw with a
 * message that holds "secret" host data. `$key`, `$sceneUrl`, `$ornamentUrl` and `$validUntil` shape the answer.
 * Records each question (identifier, locale, context) so a test counts the calls. Its state is test state, reset per
 * test: a real source keeps no per-user value in its properties.
 */
final class StubClientSeasonSource implements ClientUserSeasonSourceInterface
{
    public const SECRET = 'secret-host-detail';

    public bool $none = false;

    public bool $fail = false;

    public bool $noAnonymous = false;

    public string $key = 'winter';

    public string $sceneUrl = '/api/time-track/v1/season/assets/0123abcd.webp';

    public ?string $ornamentUrl = '/api/time-track/v1/season/assets/4567ef01.svg';

    public string $validUntil = '+7 days';

    /** @var list<array{string, string, string|null}> */
    public array $asked = [];

    public function seasonFor(TimeTrackUserRef $user, string $locale, ?string $context): ?ClientSeason
    {
        $this->asked[] = [$user->identifier, $locale, $context];
        if ($this->fail) {
            throw new RuntimeException(sprintf('season store down for %s (%s)', $user->identifier, self::SECRET));
        }
        if ($this->none) {
            return null;
        }

        return new ClientSeason(
            $this->key,
            new ClientSeasonScene($this->sceneUrl, 1920, 1080, 'Snow on the hills'),
            sprintf('Hello %s (%s)', explode('@', $user->identifier)[0], $locale),
            $this->noAnonymous ? '' : sprintf('Hello (%s)', $locale),
            new DateTimeImmutable($this->validUntil),
            $this->ornamentUrl !== null ? new ClientSeasonOrnament('snowflake', $this->ornamentUrl) : null,
        );
    }

    public function reset(): void
    {
        $this->none        = false;
        $this->fail        = false;
        $this->noAnonymous = false;
        $this->key         = 'winter';
        $this->sceneUrl    = '/api/time-track/v1/season/assets/0123abcd.webp';
        $this->ornamentUrl = '/api/time-track/v1/season/assets/4567ef01.svg';
        $this->validUntil  = '+7 days';
        $this->asked       = [];
    }
}
