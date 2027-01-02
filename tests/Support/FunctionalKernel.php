<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Support;

use Doctrine\Bundle\DoctrineBundle\DependencyInjection\Configuration as DoctrineConfiguration;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Nowo\FormKitBundle\NowoFormKitBundle;
use Nowo\TimeTrackBundle\Calendar\CalendarOAuthClients;
use Nowo\TimeTrackBundle\Client\ClientEffectiveScopesInterface;
use Nowo\TimeTrackBundle\Client\ClientScopeVisibilityInterface;
use Nowo\TimeTrackBundle\DependencyInjection\Compiler\PrivateEntityManagerPass;
use Nowo\TimeTrackBundle\Integration\ServiceAccountPolicyInterface;
use Nowo\TimeTrackBundle\Integration\TimeEntryBillableDefaultProviderInterface;
use Nowo\TimeTrackBundle\Repository\MonitoringUploadIntentRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\TimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Subject\ActivityTypeProviderInterface;
use Nowo\TimeTrackBundle\Subject\ContextualActivityTypeProviderInterface;
use Nowo\TimeTrackBundle\Tests\Fixtures\DddHost\HostUser;
use Nowo\TimeTrackBundle\Tests\Fixtures\FunctionalEntity\AppUser;
use Nowo\TimeTrackBundle\Tests\Fixtures\HostTimer\HostTimerTestController;
use Nowo\TimeTrackBundle\Tests\Stub\ExchangeCredentialMinter;
use Nowo\TimeTrackBundle\Tests\Stub\FrozenMonitoringClock;
use Nowo\TimeTrackBundle\Tests\Stub\HostFlushListener;
use Nowo\TimeTrackBundle\Tests\Stub\LeaveDaysOffProfileProvider;
use Nowo\TimeTrackBundle\Tests\Stub\MutableCalendarOAuthAppProvider;
use Nowo\TimeTrackBundle\Tests\Stub\MutableProfileProvider;
use Nowo\TimeTrackBundle\Tests\Stub\PeriodScopePolicy;
use Nowo\TimeTrackBundle\Tests\Stub\PsrOnlyClock;
use Nowo\TimeTrackBundle\Tests\Stub\ReasonedClientCapabilitiesProvider;
use Nowo\TimeTrackBundle\Tests\Stub\RecordingFamilyCredentialMinter;
use Nowo\TimeTrackBundle\Tests\Stub\RecordingTaskAccessChecker;
use Nowo\TimeTrackBundle\Tests\Stub\StubBillableDefaultProvider;
use Nowo\TimeTrackBundle\Tests\Stub\StubCalendarCredentialProvider;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientBalanceSource;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientCapabilitiesProvider;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientContextPolicy;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientNotificationCapabilitiesProvider;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientSeasonSource;
use Nowo\TimeTrackBundle\Tests\Stub\StubCorrelationIdProvider;
use Nowo\TimeTrackBundle\Tests\Stub\StubLeaveProvider;
use Nowo\TimeTrackBundle\Tests\Stub\StubMeetingProvider;
use Nowo\TimeTrackBundle\Tests\Stub\StubMonitoringEvidenceStore;
use Nowo\TimeTrackBundle\Tests\Stub\StubMonitoringPolicySource;
use Nowo\TimeTrackBundle\Tests\Stub\StubServiceAccountPolicy;
use Nowo\TimeTrackBundle\Tests\Stub\StubTaskKeyResolver;
use Nowo\TimeTrackBundle\Tests\Stub\StubTimesheetApproverProvider;
use Nowo\TimeTrackBundle\Tests\Stub\StubWorkdayHistorySource;
use Nowo\TimeTrackBundle\Tests\Stub\StubWorkdayProvider;
use Nowo\TimeTrackBundle\Tests\Support\Ports\TwinClientPorts;
use Nowo\TimeTrackBundle\Tests\Support\Ports\TwinPortConfig;
use Nowo\TimeTrackBundle\TimeTrackBundle;
use Nowo\UiKitBundle\NowoUiKitBundle;
use Psr\Clock\ClockInterface;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\BaseNode;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Twig\Extra\TwigExtraBundle\TwigExtraBundle;

use function array_replace_recursive;
use function class_exists;
use function dirname;
use function getenv;
use function is_string;
use function md5;
use function serialize;
use function sort;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function sys_get_temp_dir;

use const PHP_VERSION_ID;

/**
 * Host application of the functional tests (REQ-TEST-003): Doctrine on in-memory SQLite, SecurityBundle with an entity
 * user provider, the bundle routes imported through the route loader, the client API enabled, FormKit and UiKit.
 * `$timeTrackConfig` is merged into the `nowo_time_track` configuration (one cache directory per variant).
 *
 * Since 1.19.1, `$psrOnlyClock`: `Psr\Clock\ClockInterface` points to {@see PsrOnlyClock} (a host's own PSR-20 clock,
 * not a Symfony clock), and every bundle service whose constructor takes a clock is made public and listed in the
 * `time_track_test.clock_consumers` parameter so a test can build each one.
 */
final class FunctionalKernel extends Kernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $timeTrackConfig
     * @param array<string, mixed> $securityConfig merged into the `security` configuration (since 1.29)
     * @param string|null $serviceFixture since 2.0: a directory of tests/Fixtures/RemovedPorts whose classes the
     *                                    application autodiscovers (ConfiguredTaskProvider: registered and configured as
     *                                    `task_provider` instead)
     * @param bool $allocationProviders since 2.1.0: registers the test subject providers (`customer`, `internal`; tagged by
     *                                  autoconfiguration) and {@see FixedActivityTypeProvider} as the activity type provider
     */
    public function __construct(private readonly array $timeTrackConfig = [], private readonly bool $plainEntryStore = false, private readonly bool $xmlHostUser = false, bool $debug = true, private readonly bool $psrOnlyClock = false, private readonly bool $frozenClock = false, private readonly array $securityConfig = [], private readonly ?string $serviceFixture = null, private readonly bool $allocationProviders = false)
    {
        parent::__construct('test', $debug);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
        yield new TwigBundle();
        yield new TwigExtraBundle();
        yield new SecurityBundle();
        yield new NowoUiKitBundle();
        yield new NowoFormKitBundle();
        yield new TimeTrackBundle();
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 2);
    }

    public function getCacheDir(): string
    {
        return $this->varDir() . '/cache';
    }

    public function getLogDir(): string
    {
        return $this->varDir() . '/log';
    }

    private function varDir(): string
    {
        return sys_get_temp_dir() . '/nowo_time_track_functional/' . md5(serialize($this->timeTrackConfig) . serialize($this->securityConfig) . serialize(self::privateEntityManager()) . ($this->plainEntryStore ? 'plain' : '') . ($this->xmlHostUser ? 'xml-host-user' : '') . ($this->debug ? '' : 'no-debug') . ($this->psrOnlyClock ? 'psr-only-clock' : '') . ($this->frozenClock ? 'frozen-clock' : '') . ($this->serviceFixture ?? '') . ($this->allocationProviders ? 'allocation' : '') . PHP_VERSION_ID . self::databaseUrl());
    }

    /**
     * Since 1.13: the test database (`TIME_TRACK_TEST_DATABASE_URL`, e.g. a MySQL or PostgreSQL container for the
     * migration and lock tests), in-memory SQLite by default.
     */
    public static function databaseUrl(): string
    {
        $url = getenv('TIME_TRACK_TEST_DATABASE_URL');

        return is_string($url) && $url !== '' ? $url : 'sqlite:///:memory:';
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret'               => 'functional-test',
            'test'                 => true,
            'http_method_override' => false,
            'csrf_protection'      => true,
            'form'                 => ['csrf_protection' => true],
            'session'              => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'property_info'        => ['with_constructor_extractor' => true],
            'translator'           => ['default_path' => '%kernel.project_dir%/tests/Fixtures/translations', 'fallbacks' => ['en']],
            'default_locale'       => 'en',
            // Login throttle counters: a filesystem pool (an array pool is reset between requests), cleared per test.
            'cache' => ['pools' => ['cache.time_track_test' => ['adapter' => 'cache.adapter.filesystem', 'public' => true]]],
            // Since 1.14: the calendar adapters never reach the network in tests.
            'http_client' => ['mock_response_factory' => NoNetworkHttpResponses::class],
        ]);
        $container->services()->set(NoNetworkHttpResponses::class)->public();
        if ($this->plainEntryStore) {
            // Since 1.15: a host's replacement store with no optional capability.
            $container->services()->set(TimeEntryRepositoryInterface::class, InMemoryTimeEntryRepository::class)->public();
        }
        // Since 1.16: host Doctrine listeners a test switches on (off by default).
        $container->services()->set(HostFlushListener::class)->public()
            ->tag('doctrine.event_listener', ['event' => 'onFlush', 'priority' => 2000])
            ->tag('doctrine.event_listener', ['event' => 'postFlush', 'priority' => 100]);
        // Since 1.14: a recording logger (public) so tests can scan log records for personal data.
        $container->services()->set('logger', RecordingLogger::class)->public();
        // Since 1.13: approver provider of the timesheet variants (public: tests configure it per case).
        $container->services()->set(StubTimesheetApproverProvider::class)->public();
        $container->services()->set(FixedScopeProvider::class)->public();
        // Since 2.8.0: a scope policy with every optional extra (periods, activity, context map) and a host balance register.
        $container->services()->set(PeriodScopePolicy::class)->public();
        $container->services()->set(StubClientBalanceSource::class)->public();
        $container->services()->set(FixedWorkingCalendar::class)->args(['UTC'])->public();
        $container->services()->set(StubWorkdayProvider::class)->public();
        $container->services()->set(StubWorkdayHistorySource::class)->public();
        // Since 1.22 (spec 204): the host's leave adapter (used only where a test sets `client_api.leave_provider`).
        $container->services()->set(StubLeaveProvider::class)->public();
        $container->services()->set(LeaveDaysOffProfileProvider::class)->public();
        // Since 1.14: calendar fakes (no real calendar, token or event ever).
        $container->services()->set(StubTaskKeyResolver::class)->public();
        $container->services()->set(StubCalendarCredentialProvider::class)->public();
        $container->services()->set(MutableProfileProvider::class)->public();
        $container->services()->set(StubMeetingProvider::class)->public();
        // Since 2.2.0: the context policy and the family-aware credential minter of the scope family tests.
        $container->services()->set(StubClientContextPolicy::class)->public();
        $container->services()->set(StubClientCapabilitiesProvider::class)->public();
        $container->services()->set(StubClientNotificationCapabilitiesProvider::class)->public();
        // Since 2.17.0: the season source (used where a test sets client_api.season.provider).
        $container->services()->set(StubClientSeasonSource::class)->public();
        $container->services()->set(RecordingFamilyCredentialMinter::class)->public();
        // Since 2.9.0: the reasoned capabilities provider and the revoking minter of the device token exchange tests.
        $container->services()->set(ReasonedClientCapabilitiesProvider::class)->public();
        $container->services()->set(ExchangeCredentialMinter::class)->public();
        // Since 1.26: the host's monitoring policy and evidence store (used where a test sets client_api.monitoring).
        $container->services()->set(StubMonitoringPolicySource::class)->public();
        $container->services()->set(StubMonitoringEvidenceStore::class)->public();
        $container->services()->set(RacingMonitoringIntentRepository::class)->decorate(MonitoringUploadIntentRepositoryInterface::class)->args([service('.inner')])->public();
        // Since 1.20: a runtime OAuth app store (`calendar.oauth.app_provider` in the worker test) and the discovery
        // service, public so a test can reach them.
        $container->services()->set(MutableCalendarOAuthAppProvider::class)->public();
        $container->services()->alias('time_track_test.calendar_oauth_clients', CalendarOAuthClients::class)->public();
        $container->services()->set(RacingCachePool::class)->public();
        // Since 1.23.0 (REQ-ARCH-001 rule 3): the framework-free twins of the stub ports, sharing the stubs' state
        // (used where a test runs its scenarios through TwinPortConfig::twin()).
        $container->services()->set(TwinClientPorts::class)->public();
        foreach (TwinPortConfig::TWINS as $stub => $twin) {
            $container->services()->set($twin)->args([service($stub)])->public();
        }
        // Since 1.21: the host's billable default (answers null, the default behaviour, until a test sets an answer).
        $container->services()->set(StubBillableDefaultProvider::class)->args([null])->public();
        // Since 2.5.0: a correlation id provider a test may name in correlation_id_provider.
        $container->services()->set(StubCorrelationIdProvider::class)->public();
        $container->services()->alias(TimeEntryBillableDefaultProviderInterface::class, StubBillableDefaultProvider::class);
        // Since 1.25.0 (spec 234): the host's service-account policy (identifiers starting with `agent-`) and a host
        // controller over HostTimerApi for a token principal.
        $container->services()->set(StubServiceAccountPolicy::class)->public();
        // Audit PA-1: a host access checker stricter than the task provider (used where a test sets
        // `client_api.task_access_checker`): it refuses `task-2`, which StubTaskProvider happily resolves.
        $container->services()->set(RecordingTaskAccessChecker::class)->args([['task-2']])->public();
        $container->services()->alias(ServiceAccountPolicyInterface::class, StubServiceAccountPolicy::class);
        $container->services()->set(HostTimerTestController::class)->autowire()->public()->tag('controller.service_arguments');
        // Since 1.29: the main firewall user checker (client_api.user_checker resolves security.user_checker.main).
        $container->services()->set(SwitchableUserChecker::class)->public();
        if ($this->frozenClock) {
            // Since 1.26.0 (audit PM-L8): the monitoring tests' frozen clock.
            $container->services()->set(FrozenMonitoringClock::class)->public();
            $container->services()->alias(ClockInterface::class, FrozenMonitoringClock::class)->public();
        }
        if ($this->psrOnlyClock) {
            // Since 1.19.1: the host's own PSR clock wins over the framework's `clock` alias (as in Beacon).
            $container->services()->set(PsrOnlyClock::class)->public();
            $container->services()->alias(ClockInterface::class, PsrOnlyClock::class)->public();
        }
        if ($this->allocationProviders) {
            // Since 2.1.0 (Beacon spec 256): subject providers tagged by autoconfiguration, and the activity type port.
            $container->services()->set(CustomerTestSubjectProvider::class)->autoconfigure()->public();
            $container->services()->set(InternalTestSubjectProvider::class)->autoconfigure()->public();
            $container->services()->set(FixedActivityTypeProvider::class)->public();
            $container->services()->alias(ActivityTypeProviderInterface::class, FixedActivityTypeProvider::class);
        }
        if ($this->serviceFixture !== null) {
            // "Dir/Case" is a directory of tests/Fixtures; a bare "Case" one of tests/Fixtures/RemovedPorts.
            $path      = str_contains($this->serviceFixture, '/') ? $this->serviceFixture : 'RemovedPorts/' . $this->serviceFixture;
            $namespace = 'Nowo\\TimeTrackBundle\\Tests\\Fixtures\\' . str_replace('/', '\\', $path) . '\\';
            if ($this->serviceFixture === 'ConfiguredTaskProvider') {
                $container->services()->set($namespace . 'OldTasks');
            } else {
                $container->services()->defaults()->autowire()->autoconfigure()
                    ->load($namespace, __DIR__ . '/../Fixtures/' . $path . '/*');
                if ($this->serviceFixture === 'ActivityTypeContext/Contextual') {
                    // Since 2.18.0 (Beacon #810): the host aliases the contextual port to its service.
                    $container->services()->alias(ContextualActivityTypeProviderInterface::class, $namespace . 'PersonActivityTypeProvider');
                }
                if ($this->serviceFixture === 'ActivityTypeContext/SessionOnly') {
                    $container->services()->alias(ActivityTypeProviderInterface::class, $namespace . 'SessionActivityTypeProvider');
                }
                if ($this->serviceFixture === 'IdentityScope/Host') {
                    // Since 2.18.0 (Beacon #797): one host service behind both ports (the bundle's aliases lose).
                    $container->services()->alias(ClientScopeVisibilityInterface::class, $namespace . 'RoleDirectory');
                    $container->services()->alias(ClientEffectiveScopesInterface::class, $namespace . 'RoleDirectory');
                }
                if ($this->serviceFixture === 'DeviceExchange/ScopeVisibility') {
                    // Since 2.16.0: the host aliases the port to its service, as USAGE tells (the bundle's alias loses).
                    $container->services()->alias(ClientScopeVisibilityInterface::class, $namespace . 'HookScopeVisibility');
                }
            }
        }
        $container->extension('twig', [
            'paths' => [__DIR__ . '/../Fixtures/templates' => 'TimeTrackTest'],
        ]);
        $container->extension('doctrine', [
            // 1.27.0: DBAL 3 nests transactions with savepoints only when asked (DBAL 4 always does; CI "Load readiness").
            'dbal' => ['url' => self::databaseUrl()] + (PrivateEntityManagerPass::supportsRollbackMiddleware() ? [] : ['use_savepoints' => true]),
            'orm'  => [
                'auto_mapping' => true,
                'mappings'     => ['FunctionalFixtures' => [
                    'type'      => 'attribute',
                    'is_bundle' => false,
                    'dir'       => __DIR__ . '/../Fixtures/FunctionalEntity',
                    'prefix'    => 'Nowo\\TimeTrackBundle\\Tests\\Fixtures\\FunctionalEntity',
                ], 'ProbeFixtures' => [
                    // 1.33.0: a host entity that points at a TimeTrack row (host-flush probe tests).
                    'type'      => 'attribute',
                    'is_bundle' => false,
                    'dir'       => __DIR__ . '/../Fixtures/ProbeEntity',
                    'prefix'    => 'Nowo\\TimeTrackBundle\\Tests\\Fixtures\\ProbeEntity',
                ]] + ($this->xmlHostUser ? ['DddHost' => [
                    // Since 1.19 (REQ-ARCH-001): a DDD host's user_class, plain PHP mapped in XML.
                    'type'      => 'xml',
                    'is_bundle' => false,
                    'dir'       => __DIR__ . '/../Fixtures/DddHost/doctrine',
                    'prefix'    => 'Nowo\\TimeTrackBundle\\Tests\\Fixtures\\DddHost',
                ]] : []),
            ] + $this->nativeLazyObjects(),
        ]);
        // Since 1.29: `$securityConfig` replaces parts of the host security configuration (audit SO probes: a firewall
        // pattern that misses v1, access_control, Symfony's default user checker on `main`).
        $container->extension('security', array_replace_recursive([
            'password_hashers' => [AppUser::class => 'plaintext'],
            'providers'        => ['app_users' => ['entity' => ['class' => AppUser::class, 'property' => 'email']]],
            'firewalls'        => [
                'time_track_api' => ['pattern' => '^/api/time-track', 'security' => false],
                'main'           => ['lazy' => true, 'provider' => 'app_users', 'user_checker' => SwitchableUserChecker::class],
            ],
        ], $this->securityConfig));
        $container->extension('nowo_time_track', array_replace_recursive([
            'user_class' => $this->xmlHostUser ? HostUser::class : AppUser::class,
            'clients'    => [
                'enabled'              => true,
                'user_provider'        => 'security.user.provider.concrete.app_users',
                'cors_allowed_origins' => ['chrome-extension://functional'],
                'login_rate_limit'     => ['max_attempts' => 2, 'cache_pool' => 'cache.time_track_test'],
            ],
            'client_api' => ['rate_limit' => ['cache_pool' => 'cache.time_track_test']],
        ], self::privateEntityManager(), $this->timeTrackConfig));
    }

    /**
     * Since 1.23.0: `TIME_TRACK_TEST_MAPPING_TYPE=xml` runs the suite on the shipped XML mapping (REQ-ARCH-001 rule 2); a
     * test's own configuration still wins. (Since 2.0 the private entity manager is the only mode.).
     *
     * @return array<string, mixed>
     */
    public static function privateEntityManager(): array
    {
        return getenv('TIME_TRACK_TEST_MAPPING_TYPE') === 'xml' ? ['database' => ['mapping_type' => 'xml']] : [];
    }

    /**
     * Since 1.19.1 (`$psrOnlyClock` only): makes every bundle service whose constructor takes a clock public, so it is
     * neither inlined nor removed and a test can build it, and lists their ids in `time_track_test.clock_consumers`.
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$this->psrOnlyClock) {
            return;
        }
        $consumers = [];
        foreach ($container->getDefinitions() as $id => $definition) {
            $class = $definition->getClass() ?? $id;
            if ($definition->isAbstract() || $definition->isSynthetic() || !str_starts_with($class, 'Nowo\\TimeTrackBundle\\') || !class_exists($class)) {
                continue;
            }
            $constructor = (new ReflectionClass($class))->getConstructor();
            foreach ($constructor?->getParameters() ?? [] as $parameter) {
                if ($this->namesAClock($parameter->getType())) {
                    $definition->setPublic(true);
                    $consumers[] = $id;

                    break;
                }
            }
        }
        sort($consumers);
        $container->setParameter('time_track_test.clock_consumers', $consumers);
    }

    private function namesAClock(?ReflectionType $type): bool
    {
        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                if ($this->namesAClock($member)) {
                    return true;
                }
            }

            return false;
        }

        return $type instanceof ReflectionNamedType && str_ends_with($type->getName(), '\\ClockInterface');
    }

    /**
     * ORM 3 on PHP 8.4+ needs native lazy objects (see HostRoutingKernel).
     *
     * @return array<string, bool>
     */
    private function nativeLazyObjects(): array
    {
        if (PHP_VERSION_ID < 80400) {
            return [];
        }

        $root = (new DoctrineConfiguration(false))->getConfigTreeBuilder()->buildTree();
        $orm  = $root instanceof ArrayNode ? ($root->getChildren()['orm'] ?? null) : null;
        $node = $orm instanceof ArrayNode ? ($orm->getChildren()['enable_native_lazy_objects'] ?? null) : null;

        return $node instanceof BaseNode && !$node->isDeprecated() ? ['enable_native_lazy_objects' => true] : [];
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('.', 'nowo_time_track');
        $routes->add('host_timer_test', '/host-timer/{action}')->controller(HostTimerTestController::class)->methods(['POST']);
    }
}
