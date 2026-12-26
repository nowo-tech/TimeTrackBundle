<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Client;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Nowo\TimeTrackBundle\Client\ClientSeason;
use Nowo\TimeTrackBundle\Client\ClientSeasonOrnament;
use Nowo\TimeTrackBundle\Client\ClientSeasonPresenter;
use Nowo\TimeTrackBundle\Client\ClientSeasonRules;
use Nowo\TimeTrackBundle\Client\ClientSeasonScene;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

use function function_exists;
use function str_repeat;

use const DATE_ATOM;

/**
 * Since 2.17.0 (Beacon spec 324, spec 327): the intrinsic checks of the season value objects. Keys are OPEN slugs
 * (shape only), greetings are plain text of at most 120 characters (cleaned, never cut), `scene.alt` may be empty,
 * `validUntil` is kept in UTC, image URLs have a safe shape; and every class is immutable and stateless (FrankenPHP
 * worker mode, kernel reset false).
 */
final class ClientSeasonValueObjectsTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function validKeys(): iterable
    {
        yield 'known' => ['winter'];
        yield 'spec 327 autumn' => ['autumn'];
        yield 'spec 327 halloween' => ['halloween'];
        yield 'unknown key passes' => ['aurora-borealis-2027'];
        yield 'one character' => ['x'];
        yield 'digits' => ['2027'];
        yield '40 characters' => [str_repeat('a', 40)];
    }

    #[DataProvider('validKeys')]
    public function testOpenKeysOfTheRightShapePassUnchanged(string $key): void
    {
        $season = $this->season(key: $key);

        self::assertSame($key, $season->key);
        self::assertSame($key, (new ClientSeasonOrnament($key, '/o.svg'))->key, 'the ornament key follows the same rule');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidKeys(): iterable
    {
        yield 'empty' => [''];
        yield '41 characters' => [str_repeat('a', 41)];
        yield 'upper case' => ['Winter'];
        yield 'double dash' => ['a--b'];
        yield 'leading dash' => ['-a'];
        yield 'trailing dash' => ['a-'];
        yield 'underscore' => ['a_b'];
        yield 'space' => ['a b'];
        yield 'non ascii' => ['invierno-ñ'];
        yield 'trailing newline' => ["winter\n"];
    }

    #[DataProvider('invalidKeys')]
    public function testKeysOfAnotherShapeThrow(string $key): void
    {
        try {
            $this->season(key: $key);
            self::fail('season key ' . $key);
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        new ClientSeasonOrnament($key, '/o.svg');
    }

    public function testTheAnonymousGreetingMayBeEmptyButTheGreetingMayNot(): void
    {
        self::assertSame('', $this->season(greetingAnonymous: '')->greetingAnonymous);
        self::assertSame('', $this->season(greetingAnonymous: " \u{00A0}\t\u{200B}\u{202E}")->greetingAnonymous, 'blank or invisible only: empty');
        self::assertSame('Hola', $this->season(greeting: 'Hola', greetingAnonymous: '')->greeting, 'the personal greeting is unchanged');

        $this->expectException(InvalidArgumentException::class);
        $this->season(greeting: '');
    }

    public function testGreetingsArePlainTextOfAtMost120Characters(): void
    {
        $season = $this->season(greeting: "  Hola\tAna\u{202E}\u{200B}  <b>!</b>\n", greetingAnonymous: "\u{FEFF}Hola");
        self::assertSame('Hola Ana  <b>!</b>', $season->greeting, 'controls become spaces, bidi / zero-width removed, trimmed; nothing escaped');
        self::assertSame('Hola', $season->greetingAnonymous);

        self::assertSame(str_repeat('a', 120), $this->season(greeting: str_repeat('a', 120))->greeting);
        self::assertSame(str_repeat('é', 120), $this->season(greetingAnonymous: str_repeat('é', 120))->greetingAnonymous);
        if (function_exists('grapheme_strlen')) {
            // A ZWJ family is one character; ZWJ is kept.
            $family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";
            self::assertSame(str_repeat($family, 20), $this->season(greeting: str_repeat($family, 20))->greeting);
        }

        foreach ([
            'greeting 121'            => fn (): ClientSeason => $this->season(greeting: str_repeat('a', 121)),
            'anonymous 121'           => fn (): ClientSeason => $this->season(greetingAnonymous: str_repeat('a', 121)),
            'empty'                   => fn (): ClientSeason => $this->season(greeting: ''),
            'blank'                   => fn (): ClientSeason => $this->season(greeting: " \u{00A0}\t"),
            'blank greeting'          => fn (): ClientSeason => $this->season(greeting: "\u{200B}\u{202E}"),
            'too many bytes'          => fn (): ClientSeason => $this->season(greeting: str_repeat("e\u{0301}\u{0302}\u{0303}", 120)),
            'invalid UTF-8'           => fn (): ClientSeason => $this->season(greeting: "Hola \xC3"),
            'invalid UTF-8 anonymous' => fn (): ClientSeason => $this->season(greetingAnonymous: "\xFF"),
        ] as $case => $build) {
            try {
                $build();
                self::fail($case);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSceneBoundsAndAnEmptyAlt(): void
    {
        $scene = new ClientSeasonScene('/s.webp', 1, 4096, '');
        self::assertSame([1, 4096, ''], [$scene->width, $scene->height, $scene->alt], 'alt "" = a decorative image');
        self::assertSame('', (new ClientSeasonScene('/s.webp', 4096, 1, "\u{200B}\n"))->alt, 'an alt of invisible characters only is decorative');
        self::assertSame(str_repeat('a', 150), (new ClientSeasonScene('/s.webp', 10, 10, str_repeat('a', 150)))->alt);
        self::assertSame('Snow <on> hills', (new ClientSeasonScene('/s.webp', 10, 10, "Snow <on>\u{202E} hills"))->alt);

        foreach ([[0, 10, ''], [10, 0, ''], [4097, 10, ''], [10, 4097, ''], [-1, 10, ''], [10, 10, str_repeat('a', 151)], [10, 10, str_repeat("e\u{0301}\u{0302}\u{0303}", 150)], [10, 10, "\xC3"]] as [$width, $height, $alt]) {
            try {
                new ClientSeasonScene('/s.webp', $width, $height, $alt);
                self::fail($width . 'x' . $height);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testUrlShape(): void
    {
        $long = '/' . str_repeat('a', 2047);
        self::assertSame($long, (new ClientSeasonScene($long, 1, 1))->url, '2048 bytes');

        foreach (['', '/' . str_repeat('a', 2048), '/a b', "/a\tb", "/a\nb", "/a\u{00A0}b", "/a\u{2028}b", "/a\x00b", "/a\x7Fb", '/a\\b', "/a\xC3"] as $url) {
            foreach ([static fn (): ClientSeasonScene => new ClientSeasonScene($url, 1, 1), static fn (): ClientSeasonOrnament => new ClientSeasonOrnament('leaf', $url)] as $build) {
                try {
                    $build();
                    self::fail('url ' . $url);
                } catch (InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function testValidUntilIsKeptInUtc(): void
    {
        $season = $this->season(validUntil: new DateTimeImmutable('2027-01-01 00:00:00', new DateTimeZone('Europe/Madrid')));

        self::assertSame('UTC', $season->validUntil->getTimezone()->getName());
        self::assertSame('2026-12-31T23:00:00+00:00', $season->validUntil->format(DATE_ATOM));
        self::assertNull($season->ornament);
    }

    public function testTheSeasonClassesAreImmutableAndStateless(): void
    {
        foreach ([ClientSeason::class, ClientSeasonScene::class, ClientSeasonOrnament::class, ClientSeasonPresenter::class] as $class) {
            $reflection = new ReflectionClass($class);
            self::assertTrue($reflection->isFinal(), $class);
            self::assertTrue($reflection->isReadOnly(), $class . ' is readonly (no state changes after construction)');
            self::assertSame([], $reflection->getStaticProperties(), $class . ' has no static state');
        }
        self::assertSame([], (new ReflectionClass(ClientSeasonRules::class))->getProperties(), 'the rules are pure functions');
    }

    private function season(
        string $key = 'winter',
        string $greeting = 'Hello Ana',
        string $greetingAnonymous = 'Hello',
        ?DateTimeImmutable $validUntil = null,
    ): ClientSeason {
        return new ClientSeason($key, new ClientSeasonScene('/s.webp', 1920, 1080, 'Snow'), $greeting, $greetingAnonymous, $validUntil ?? new DateTimeImmutable('2027-01-01 00:00:00 UTC'));
    }
}
