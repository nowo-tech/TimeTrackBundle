<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Integration;

use InvalidArgumentException;
use Nowo\TimeTrackBundle\Client\ClientLoginRateLimiter;
use Nowo\TimeTrackBundle\Security\AllowAllTimeTrackAccessChecker;
use Nowo\TimeTrackBundle\Security\ConfigurableTimeTrackAccessChecker;
use Nowo\TimeTrackBundle\Security\TimeTrackAccessCheckerInterface;
use Nowo\TimeTrackBundle\Service\TeamAccessGuard;
use Nowo\TimeTrackBundle\Tests\Support\HostRoutingKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Exception\EnvNotFoundException;
use Symfony\Component\Filesystem\Filesystem;

use function assert;
use function sys_get_temp_dir;

/**
 * Options written as `%env(...)%` on a real kernel (compiled and dumped, debug off): the value counts at run time, or the
 * build says that the option takes a literal.
 */
final class EnvSwitchesTest extends TestCase
{
    private const SWITCH = '%env(bool:NOWO_TEST_SWITCH)%';

    private const NUMBER = '%env(int:NOWO_TEST_SWITCH)%';

    private const REFUSED = '"nowo_time_track.security.allow_unauthenticated" must be a literal true or false';

    protected function setUp(): void
    {
        (new Filesystem())->remove(self::dir());
    }

    protected function tearDown(): void
    {
        self::setVariable(null);
        (new Filesystem())->remove(self::dir());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string|null, string}>
     */
    public static function refusals(): iterable
    {
        yield 'variable' => [['security' => ['allow_unauthenticated' => self::SWITCH]], null, 'test'];
        yield 'variable and access_checker' => [['security' => ['allow_unauthenticated' => self::SWITCH, 'access_checker' => 'app.checker']], null, 'test'];
        yield 'variable left by when@<env>' => [[], 'literal_overrides_variable', 'other'];
        yield 'variable set by when@<env>' => [[], 'variable_overrides_literal', 'variable'];
        yield 'parameter that holds a variable' => [[], 'parameter_variable', 'test'];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('refusals')]
    public function testAllowUnauthenticatedRefusesAVariable(array $config, ?string $file, string $environment): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage(self::REFUSED);
        $this->container($config, $file, $environment);
    }

    /**
     * @return iterable<string, array{string, string, class-string}>
     */
    public static function literals(): iterable
    {
        yield 'true replaces the variable' => ['literal_overrides_variable', 'on', AllowAllTimeTrackAccessChecker::class];
        yield 'false replaces the variable' => ['literal_overrides_variable', 'off', ConfigurableTimeTrackAccessChecker::class];
        yield 'other environment' => ['variable_overrides_literal', 'other', ConfigurableTimeTrackAccessChecker::class];
        yield 'parameter that holds false' => ['parameter_literal', 'test', ConfigurableTimeTrackAccessChecker::class];
        yield 'parameter that holds true' => ['parameter_literal', 'on', AllowAllTimeTrackAccessChecker::class];
    }

    /**
     * @param class-string $checker
     */
    #[DataProvider('literals')]
    public function testALiteralChoosesTheAccessChecker(string $file, string $environment, string $checker): void
    {
        self::assertInstanceOf($checker, $this->container([], $file, $environment)->get(TimeTrackAccessCheckerInterface::class));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function literalSwitches(): iterable
    {
        yield 'clients.enabled' => [['clients' => ['enabled' => self::SWITCH]], 'clients.enabled'];
        yield 'client_api.device_flow.enabled' => [['clients' => ['enabled' => true], 'client_api' => ['device_flow' => ['enabled' => self::SWITCH]]], 'client_api.device_flow.enabled'];
        yield 'timesheets.enabled' => [['timesheets' => ['enabled' => self::SWITCH, 'scope_mode' => 'single', 'approver_provider' => 'app.approver']], 'timesheets.enabled'];
        yield 'timesheets.audit_blocked_edits' => [['timesheets' => ['audit_blocked_edits' => self::SWITCH]], 'timesheets.audit_blocked_edits'];
        yield 'working_time.enabled' => [['working_time' => ['enabled' => self::SWITCH]], 'working_time.enabled'];
        yield 'imports.voidable' => [['imports' => ['voidable' => self::SWITCH]], 'imports.voidable'];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('literalSwitches')]
    public function testASwitchReadByTheBuildRefusesAVariable(array $config, string $path): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"nowo_time_track.' . $path . '" must be a literal true or false');
        $this->container($config);
    }

    public function testManagerCanViewEntriesFollowsTheVariable(): void
    {
        $config = ['security' => ['manager_can_view_entries' => self::SWITCH]];

        self::setVariable('0');
        self::assertFalse($this->property($config, TeamAccessGuard::class, 'managerCanViewEntries'));
        self::setVariable('1');
        self::assertTrue($this->property($config, TeamAccessGuard::class, 'managerCanViewEntries'), 'same container');
        self::setVariable('yess');
        self::assertFalse($this->property($config, TeamAccessGuard::class, 'managerCanViewEntries'), 'text that is not a boolean');
        self::setVariable(null);
        $this->expectException(EnvNotFoundException::class);
        $this->property($config, TeamAccessGuard::class, 'managerCanViewEntries');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function limits(): iterable
    {
        yield 'max_attempts' => ['max_attempts', 'maxAttempts'];
        yield 'interval_seconds' => ['interval_seconds', 'intervalSeconds'];
        yield 'max_attempts_per_ip' => ['max_attempts_per_ip', 'maxAttemptsPerIp'];
        yield 'max_attempts_per_username' => ['max_attempts_per_username', 'maxAttemptsPerUsername'];
    }

    #[DataProvider('limits')]
    public function testLoginLimitsFollowTheVariable(string $key, string $property): void
    {
        $config = ['clients' => ['enabled' => true, 'login_rate_limit' => [$key => self::NUMBER]]];

        self::setVariable('70');
        self::assertSame(70, $this->property($config, ClientLoginRateLimiter::class, $property));
        self::setVariable('80');
        self::assertSame(80, $this->property($config, ClientLoginRateLimiter::class, $property), 'same container');
    }

    #[TestWith(['max_attempts', 'maxAttempts'])]
    #[TestWith(['max_attempts_per_ip', 'maxAttemptsPerIp'])]
    #[TestWith(['max_attempts_per_username', 'maxAttemptsPerUsername'])]
    public function testALoginLimitBelowTheMinimumIsRefused(string $key, string $property): void
    {
        $config = ['clients' => ['enabled' => true, 'login_rate_limit' => [$key => self::NUMBER]]];
        self::setVariable('0');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nowo_time_track.clients.login_rate_limit.' . $key);
        $this->property($config, ClientLoginRateLimiter::class, $property);
    }

    /**
     * @param array<string, mixed> $config
     * @param class-string $service
     */
    private function property(array $config, string $service, string $property): mixed
    {
        return (new ReflectionProperty($service, $property))->getValue($this->container($config)->get($service));
    }

    /**
     * Services of a fresh kernel. The container is built once per test and configuration, then read from its dump.
     *
     * @param array<string, mixed> $config
     */
    private function container(array $config, ?string $file = null, string $environment = 'test'): ContainerInterface
    {
        $kernel = new HostRoutingKernel(self::dir(), false, $config, 'nowo_time_track', $file, $environment);
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        assert($container instanceof ContainerInterface);

        return $container;
    }

    private static function dir(): string
    {
        return sys_get_temp_dir() . '/time-track-switches';
    }

    private static function setVariable(?string $value): void
    {
        $_ENV['NOWO_TEST_SWITCH'] = $value; // @phpstan-ignore frankenphp.worker.noEnvMutation
    }
}
