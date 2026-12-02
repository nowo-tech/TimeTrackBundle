<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\DependencyInjection;

use App\Entity\User;
use Nowo\TimeTrackBundle\Client\ClientTokenRevoker;
use Nowo\TimeTrackBundle\Client\DeviceSessionCascade;
use Nowo\TimeTrackBundle\Controller\TimeTrackClientApiController;
use Nowo\TimeTrackBundle\Controller\TimeTrackClientDeviceController;
use Nowo\TimeTrackBundle\DependencyInjection\Configuration;
use Nowo\TimeTrackBundle\DependencyInjection\TimeTrackExtension;
use Nowo\TimeTrackBundle\Service\DeviceFamilyExchangeService;
use Nowo\TimeTrackBundle\Service\ImportedTimeEntryVoidService;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Since 2.9.0: the device token exchange is off by default, its keys are bounded, and only with the device flow and the
 * exchange on are the exchange service and the device cascade defined and wired into the controllers and the revoker;
 * `imports.voidable` reaches the void services and the import writer.
 */
final class DeviceExchangeConfigurationTest extends TestCase
{
    public function testOffByDefaultAndBounded(): void
    {
        $exchange = $this->exchange([]);
        self::assertSame(['enabled' => false, 'client_types' => ['desktop'], 'rate_limit' => 10, 'rate_limit_window_seconds' => 3600, 'replay_window_seconds' => 5], $exchange);

        foreach ([['client_types' => ['web']], ['client_types' => []], ['rate_limit' => 0], ['rate_limit_window_seconds' => 59], ['replay_window_seconds' => 301]] as $bad) {
            try {
                $this->exchange($bad);
                self::fail((string) json_encode($bad));
            } catch (InvalidConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testDefinedAndWiredOnlyWhenOn(): void
    {
        $off = $this->load(['device_flow' => ['enabled' => true]]);
        self::assertFalse($this->defined($off, DeviceFamilyExchangeService::class));
        self::assertFalse($this->defined($off, DeviceSessionCascade::class), 'excluded from the scan');
        self::assertFalse($this->defined($this->load(['device_flow' => ['exchange' => ['enabled' => true]]]), DeviceFamilyExchangeService::class), 'the device flow must be on too');

        $on   = $this->load(['device_flow' => ['enabled' => true, 'exchange' => ['enabled' => true, 'client_types' => ['desktop', 'extension', 'desktop'], 'rate_limit' => 3]]]);
        $args = $on->getDefinition(DeviceFamilyExchangeService::class)->getArguments();
        self::assertSame(['desktop', 'extension'], $args['$clientTypes']);
        self::assertSame(3, $args['$rateLimit']);
        self::assertSame(5, $args['$replayWindowSeconds']);
        $cascade = new Reference(DeviceSessionCascade::class);
        self::assertEquals($cascade, $on->getDefinition(TimeTrackClientApiController::class)->getArgument('$deviceCascade'));
        self::assertEquals($cascade, $on->getDefinition(ClientTokenRevoker::class)->getArgument('$deviceCascade'));
        self::assertEquals(new Reference(DeviceFamilyExchangeService::class), $on->getDefinition(TimeTrackClientDeviceController::class)->getArgument('$exchange'));
    }

    public function testVoidableReachesTheVoidServices(): void
    {
        self::assertFalse($this->load([])->getDefinition(ImportedTimeEntryVoidService::class)->getArgument('$enabled'));
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.bundles', ['SecurityBundle' => SecurityBundle::class]);
        (new TimeTrackExtension())->load([['user_class' => User::class, 'imports' => ['voidable' => true]]], $container);
        self::assertTrue($container->getDefinition(ImportedTimeEntryVoidService::class)->getArgument('$enabled'));
        self::assertTrue($container->getParameter('nowo_time_track.imports.voidable'));
    }

    /**
     * A service definition the container builds (an excluded class is kept as an abstract `container.excluded` one).
     */
    private function defined(ContainerBuilder $container, string $id): bool
    {
        return $container->hasDefinition($id) && !$container->getDefinition($id)->hasTag('container.excluded');
    }

    /**
     * @param array<string, mixed> $clientApi
     */
    private function load(array $clientApi): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.bundles', ['SecurityBundle' => SecurityBundle::class]);
        (new TimeTrackExtension())->load([['user_class' => User::class, 'client_api' => $clientApi]], $container);

        return $container;
    }

    /**
     * @param array<string, mixed> $exchange
     *
     * @return array<string, mixed>
     */
    private function exchange(array $exchange): array
    {
        /** @var array{client_api: array{device_flow: array{exchange: array<string, mixed>}}} $config */
        $config = (new Processor())->processConfiguration(new Configuration(), [['user_class' => User::class, 'client_api' => ['device_flow' => ['exchange' => $exchange]]]]);

        return $config['client_api']['device_flow']['exchange'];
    }
}
