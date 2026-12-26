<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\DependencyInjection;

use App\Entity\User;
use LogicException;
use Nowo\TimeTrackBundle\Client\ClientSeasonPresenter;
use Nowo\TimeTrackBundle\Controller\TimeTrackClientApiController;
use Nowo\TimeTrackBundle\DependencyInjection\Compiler\ClientSeasonSourcePass;
use Nowo\TimeTrackBundle\DependencyInjection\Configuration;
use Nowo\TimeTrackBundle\DependencyInjection\TimeTrackExtension;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientSeasonSource;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Since 2.17.0 (Beacon spec 324): `client_api.season.provider` (null by default) and `client_api.season.allowed_origins`
 * (exact https origins, none by default), their wiring into the season presenter and the `GET me` controller, and the
 * build error of a provider service that does not implement `ClientUserSeasonSourceInterface`.
 */
final class ClientSeasonConfigurationTest extends TestCase
{
    public function testDefaults(): void
    {
        self::assertSame(['provider' => null, 'allowed_origins' => []], $this->season([]));
    }

    public function testAllowedOriginsTakeExactHttpsOrigins(): void
    {
        $origins = ['https://cdn.example.com', 'https://Assets.Example.com:8443'];
        self::assertSame($origins, $this->season(['allowed_origins' => $origins])['allowed_origins']);

        foreach (['http://cdn.example.com', 'https://cdn.example.com/', 'https://cdn.example.com/path', 'https://user@cdn.example.com', 'https://cdn.example.com?x=1', 'cdn.example.com', '*', 'https://*.example.com', 'https://cdn.example.com:0', ''] as $origin) {
            try {
                $this->season(['allowed_origins' => [$origin]]);
                self::fail($origin);
            } catch (InvalidConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testABlankProviderIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->season(['provider' => '  ']);
    }

    public function testOffByDefault(): void
    {
        $container = $this->load([]);
        $presenter = $container->getDefinition(ClientSeasonPresenter::class);

        self::assertNull($presenter->getArgument('$source'));
        self::assertSame([], $presenter->getArgument('$allowedOrigins'));
        self::assertNull($container->getParameter(ClientSeasonSourcePass::PROVIDER_PARAMETER));
        $controller = $container->getDefinition(TimeTrackClientApiController::class);
        self::assertEquals(new Reference(ClientSeasonPresenter::class), $controller->getArgument('$season'));
        self::assertSame('%kernel.default_locale%', $controller->getArgument('$defaultLocale'));
    }

    public function testTheProviderAndTheOriginsReachThePresenter(): void
    {
        $container = $this->load(['season' => ['provider' => 'app.season', 'allowed_origins' => ['https://cdn.example.com', 'https://cdn.example.com']], 'task_url' => ['origin' => 'https://beacon.example.com']]);
        $presenter = $container->getDefinition(ClientSeasonPresenter::class);

        self::assertEquals(new Reference('app.season'), $presenter->getArgument('$source'));
        self::assertSame(['https://cdn.example.com'], $presenter->getArgument('$allowedOrigins'));
        self::assertSame('https://beacon.example.com', $presenter->getArgument('$taskUrlOrigin'));
        self::assertSame('app.season', $container->getParameter(ClientSeasonSourcePass::PROVIDER_PARAMETER));
    }

    public function testTheBuildFailsOnAServiceOfTheWrongType(): void
    {
        $container = $this->passContainer('app.season');
        $container->setDefinition('app.season', new Definition(stdClass::class));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('must implement "Nowo\TimeTrackBundle\Client\ClientUserSeasonSourceInterface"');
        (new ClientSeasonSourcePass())->process($container);
    }

    public function testTheBuildFailsOnAMissingService(): void
    {
        $this->expectException(LogicException::class);
        (new ClientSeasonSourcePass())->process($this->passContainer('app.missing'));
    }

    public function testAnImplementationAnAliasOrAFactoryPasses(): void
    {
        $container = $this->passContainer('app.season');
        $container->setDefinition(StubClientSeasonSource::class, new Definition(StubClientSeasonSource::class));
        $container->setAlias('app.season', StubClientSeasonSource::class);
        (new ClientSeasonSourcePass())->process($container);

        $factory = $this->passContainer('app.factory');
        $factory->setDefinition('app.factory', (new Definition(stdClass::class))->setFactory([StubClientSeasonSource::class, 'create']));
        (new ClientSeasonSourcePass())->process($factory);

        (new ClientSeasonSourcePass())->process($this->passContainer(null));
        (new ClientSeasonSourcePass())->process(new ContainerBuilder());
        $this->addToAssertionCount(4);
    }

    private function passContainer(?string $provider): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter(ClientSeasonSourcePass::PROVIDER_PARAMETER, $provider);

        return $container;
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
     * @param array<string, mixed> $season
     *
     * @return array<string, mixed>
     */
    private function season(array $season): array
    {
        /** @var array{client_api: array{season: array<string, mixed>}} $config */
        $config = (new Processor())->processConfiguration(new Configuration(), [['user_class' => User::class, 'client_api' => ['season' => $season]]]);

        return $config['client_api']['season'];
    }
}
