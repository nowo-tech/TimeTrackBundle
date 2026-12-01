<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\DependencyInjection;

use App\Entity\User;
use Nowo\TimeTrackBundle\Client\ConfigClientApiSettingsProvider;
use Nowo\TimeTrackBundle\DependencyInjection\Configuration;
use Nowo\TimeTrackBundle\DependencyInjection\TimeTrackExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Since 2.7.0 (owner decision after audit ZFZ): sliding sessions are off by default; no combination of the session keys
 * fails the build (an idle window above the cap is used as the cap), both keys are bounded to 60 s .. 10 years, and the
 * switch reaches the settings port.
 */
final class SessionSlidingConfigurationTest extends TestCase
{
    public function testOffByDefaultAndAnyCombinationBuilds(): void
    {
        $defaults = $this->clients([]);
        self::assertFalse($defaults['session_sliding']);
        self::assertSame(2_592_000, $defaults['session_idle_ttl']);
        self::assertSame(7_776_000, $defaults['session_absolute_ttl']);

        // Only the cap below the default idle window (the 2.6 rollback recipe), on or off: no build error.
        foreach ([true, false] as $on) {
            $clients = $this->clients(['session_sliding' => $on, 'session_absolute_ttl' => 43_200]);
            self::assertSame(43_200, $clients['session_absolute_ttl']);
        }
    }

    public function testTheKeysAreBounded(): void
    {
        foreach (['session_idle_ttl', 'session_absolute_ttl'] as $key) {
            foreach ([59, 315_360_001] as $value) {
                try {
                    $this->clients([$key => $value]);
                    self::fail($key . ' ' . $value);
                } catch (InvalidConfigurationException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function testTheSwitchReachesTheSettingsPort(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.bundles', ['SecurityBundle' => SecurityBundle::class]);
        (new TimeTrackExtension())->load([['user_class' => User::class, 'clients' => ['session_sliding' => true, 'session_absolute_ttl' => 43_200]]], $container);
        $arguments = $container->getDefinition(ConfigClientApiSettingsProvider::class)->getArguments();

        self::assertTrue($arguments['$sessionSliding']);
        self::assertSame(43_200, $arguments['$sessionAbsoluteTtlSeconds']);
        self::assertSame(2_592_000, $arguments['$sessionIdleTtlSeconds']);
    }

    /**
     * @param array<string, mixed> $clients
     *
     * @return array<string, mixed>
     */
    private function clients(array $clients): array
    {
        /** @var array{clients: array<string, mixed>} $config */
        $config = (new Processor())->processConfiguration(new Configuration(), [['user_class' => User::class, 'clients' => $clients]]);

        return $config['clients'];
    }
}
