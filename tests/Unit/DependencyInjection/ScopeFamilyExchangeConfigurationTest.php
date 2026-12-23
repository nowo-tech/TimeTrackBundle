<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\DependencyInjection;

use App\Entity\User;
use Nowo\TimeTrackBundle\Client\ConfigDeviceScopeFamilyProvider;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamily;
use Nowo\TimeTrackBundle\DependencyInjection\Configuration;
use Nowo\TimeTrackBundle\DependencyInjection\TimeTrackExtension;
use Nowo\TimeTrackBundle\Enum\DeviceFamilyExchange;
use Nowo\TimeTrackBundle\Form\DeviceDecisionType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Form\Forms;

use function ksort;

/**
 * Since 2.13.0: `exchange` and `exchange_scopes` of `client_api.device_flow.scope_families.<key>`: absent by default,
 * and a list that cannot be what the host meant fails the container build.
 */
final class ScopeFamilyExchangeConfigurationTest extends TestCase
{
    private const SCOPES = ['vault:read' => 'List', 'vault:task-read' => 'Read', 'vault:write' => 'Write'];

    public function testNothingSetKeepsTheShapeAndEverySetting(): void
    {
        self::assertSame(['label' => 'Vault', 'scopes' => self::SCOPES], $this->process([[]]));

        $families = $this->provided([]);
        self::assertSame(DeviceFamilyExchange::Allowed, $families->exchange);
        self::assertSame(['vault:read', 'vault:task-read', 'vault:write'], $families->exchangeableScopes());
        self::assertSame(['vault:read', 'vault:task-read', 'vault:write'], $this->provided(['exchange' => 'allowed'])->exchangeableScopes());
        self::assertSame([], $this->provided(['exchange' => 'denied'])->exchangeableScopes());
        $limited = $this->provided(['exchange' => 'limited', 'exchange_scopes' => ['vault:task-read', 'vault:read']]);
        self::assertSame(DeviceFamilyExchange::Limited, $limited->exchange);
        self::assertSame(['vault:read', 'vault:task-read'], $limited->exchangeableScopes());
    }

    /** Since 2.15.0 (K2): the family's own session windows, unset by default, reach the provider. */
    public function testTheSessionWindowsReachTheProvider(): void
    {
        $unset = $this->provided([]);
        self::assertNull($unset->sessionIdleTtl);
        self::assertNull($unset->sessionAbsoluteTtl);

        $vault = $this->provided(['session_idle_ttl' => 604_800, 'session_absolute_ttl' => 2_592_000]);
        self::assertSame(604_800, $vault->sessionIdleTtl);
        self::assertSame(2_592_000, $vault->sessionAbsoluteTtl);
        self::assertSame(['label' => 'Vault', 'scopes' => self::SCOPES, 'session_absolute_ttl' => 2_592_000, 'session_idle_ttl' => 604_800], $this->process([['session_idle_ttl' => 604_800, 'session_absolute_ttl' => 2_592_000]]));
    }

    /** A later configuration file replaces the list: it never widens the one before by adding to it. */
    public function testALaterFileReplacesTheList(): void
    {
        $family = $this->process([['exchange' => 'limited', 'exchange_scopes' => ['vault:read', 'vault:write']], ['exchange_scopes' => ['vault:read']]]);
        self::assertSame(['vault:read'], $family['exchange_scopes'] ?? null);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function refused(): iterable
    {
        yield 'unknown setting' => [['exchange' => 'never']];
        yield 'a boolean' => [['exchange' => false]];
        yield 'null' => [['exchange' => null]];
        yield 'a scope the family does not have' => [['exchange' => 'limited', 'exchange_scopes' => ['vault:read', 'vault:reveal']]];
        yield 'a scope that is not a string' => [['exchange' => 'limited', 'exchange_scopes' => [7]]];
        yield 'limited to nothing' => [['exchange' => 'limited', 'exchange_scopes' => []]];
        yield 'limited without a list' => [['exchange' => 'limited']];
        yield 'not a list' => [['exchange' => 'limited', 'exchange_scopes' => 'vault:read']];
        yield 'a list without limited' => [['exchange_scopes' => ['vault:read']]];
        yield 'an empty list without limited' => [['exchange_scopes' => []]];
        yield 'a null list with allowed' => [['exchange' => 'allowed', 'exchange_scopes' => null]];
        yield 'a list with denied' => [['exchange' => 'denied', 'exchange_scopes' => ['vault:read']]];
        yield 'an idle window under ten minutes' => [['session_idle_ttl' => 599]];
        yield 'a cap under a minute' => [['session_absolute_ttl' => 59]];
        yield 'a cap over ten years' => [['session_absolute_ttl' => 315_360_001]];
        yield 'an idle window that is not a number' => [['session_idle_ttl' => '7 days']];
    }

    /**
     * @param array<string, mixed> $family
     */
    #[DataProvider('refused')]
    public function testAMistakeFailsTheBuild(array $family): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->process([$family]);
    }

    /** The approval form ticks the families named, all of them without the option. */
    public function testTheApprovalFormTicksTheFamiliesNamed(): void
    {
        $options = ['csrf_token_id' => 'x', 'csrf_protection' => false, 'families' => ['Time' => 'time', 'Vault' => 'vault']];
        $ticked  = static fn (array $extra): mixed => Forms::createFormFactory()->createNamed('', DeviceDecisionType::class, null, $extra + $options)->get('families')->getData();
        self::assertSame(['time', 'vault'], $ticked([]));
        self::assertSame(['time'], $ticked(['ticked' => ['time']]));
        self::assertSame([], $ticked(['ticked' => []]));
    }

    /**
     * @param list<array<string, mixed>> $files The `vault` family's extra keys, by configuration file
     *
     * @return array<string, mixed>
     */
    private function process(array $files): array
    {
        $configs = [];
        foreach ($files as $i => $extra) {
            $configs[] = ['client_api' => ['device_flow' => ['scope_families' => ['vault' => $extra + ($i === 0 ? ['label' => 'Vault', 'scopes' => self::SCOPES] : [])]]]] + ['user_class' => User::class];
        }
        /** @var array{client_api: array{device_flow: array{scope_families: array<string, array<string, mixed>>}}} $config */
        $config = (new Processor())->processConfiguration(new Configuration(), $configs);
        $family = $config['client_api']['device_flow']['scope_families']['vault'];
        ksort($family);

        return $family;
    }

    /**
     * The family as the container's own provider builds it.
     *
     * @param array<string, mixed> $extra
     */
    private function provided(array $extra): DeviceScopeFamily
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.bundles', ['SecurityBundle' => SecurityBundle::class]);
        (new TimeTrackExtension())->load([['user_class' => User::class, 'client_api' => ['device_flow' => ['scope_families' => ['vault' => $extra + ['label' => 'Vault', 'scopes' => self::SCOPES]]]]]], $container);
        /** @var array<string, array{label: string, scopes: array<string, string>}> $families */
        $families = $container->getDefinition(ConfigDeviceScopeFamilyProvider::class)->getArgument('$families');

        return [...(new ConfigDeviceScopeFamilyProvider($families))->scopeFamilies()][0];
    }
}
