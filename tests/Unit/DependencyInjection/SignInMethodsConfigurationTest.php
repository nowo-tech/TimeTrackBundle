<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\DependencyInjection;

use App\Entity\User;
use Nowo\TimeTrackBundle\Client\SignInMethods;
use Nowo\TimeTrackBundle\DependencyInjection\Configuration;
use Nowo\TimeTrackBundle\DependencyInjection\TimeTrackExtension;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Service\DeviceAuthorizationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

use function str_repeat;

/**
 * Since 2.19.0 (Beacon #160): `client_api.sign_in_methods` defaults to the four values, accepts a host value, refuses a
 * list that drops a value the bundle records itself, reuses `unknown` or holds a malformed value, and reaches the
 * services.
 */
final class SignInMethodsConfigurationTest extends TestCase
{
    public function testTheDefaultAndAHostList(): void
    {
        self::assertSame(SignInMethods::DEFAULTS, $this->process(null));
        self::assertSame(['app_password', 'device_code', 'sso'], $this->process(['app_password', 'device_code', 'sso']));
    }

    /**
     * @param list<mixed> $methods
     */
    #[DataProvider('invalidLists')]
    public function testAnInvalidListFailsTheBuild(array $methods, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);
        $this->process($methods);
    }

    /**
     * @return iterable<string, array{list<mixed>, string}>
     */
    public static function invalidLists(): iterable
    {
        yield 'no app_password' => [['device_code', 'browser'], 'must list "app_password"'];
        yield 'no device_code' => [['app_password', 'browser'], 'must list "device_code"'];
        yield 'unknown reused' => [['app_password', 'device_code', 'unknown'], '"unknown" is reserved'];
        yield 'upper case' => [['app_password', 'device_code', 'Browser'], 'lowercase letters'];
        yield 'too long' => [['app_password', 'device_code', 'a' . str_repeat('b', 32)], 'lowercase letters'];
        yield 'not a string' => [['app_password', 'device_code', 5], 'lowercase letters'];
    }

    public function testTheListReachesTheServices(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.bundles', ['SecurityBundle' => SecurityBundle::class]);
        (new TimeTrackExtension())->load([['user_class' => User::class, 'client_api' => ['sign_in_methods' => ['app_password', 'device_code', 'sso', 'sso']]]], $container);

        self::assertSame(['app_password', 'device_code', 'sso'], $container->getDefinition(SignInMethods::class)->getArgument('$allowed'));
        foreach ([ClientAuthService::class, DeviceAuthorizationService::class] as $service) {
            $argument = $container->getDefinition($service)->getArgument('$signInMethods');
            self::assertInstanceOf(Reference::class, $argument);
            self::assertSame(SignInMethods::class, (string) $argument);
        }
    }

    /**
     * @param list<mixed>|null $methods
     *
     * @return list<string>
     */
    private function process(?array $methods): array
    {
        $config = ['user_class' => User::class] + ($methods === null ? [] : ['client_api' => ['sign_in_methods' => $methods]]);
        /** @var array{client_api: array{sign_in_methods: list<string>}} $processed */
        $processed = (new Processor())->processConfiguration(new Configuration(), [$config]);

        return $processed['client_api']['sign_in_methods'];
    }
}
