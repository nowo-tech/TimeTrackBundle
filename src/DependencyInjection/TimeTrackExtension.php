<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\DependencyInjection;

use LogicException;
use Nowo\CorrelationContract\CorrelationIdProviderInterface;
use Nowo\TimeTrackBundle\Access\TimeEntryAccess;
use Nowo\TimeTrackBundle\Access\TimeEntryAccessInterface;
use Nowo\TimeTrackBundle\Bridge\NullTeamContextProvider;
use Nowo\TimeTrackBundle\Bridge\StubTaskProvider;
use Nowo\TimeTrackBundle\Calendar\CalendarConnectionService;
use Nowo\TimeTrackBundle\Calendar\CalendarEventMatcher;
use Nowo\TimeTrackBundle\Calendar\CalendarHttpClient;
use Nowo\TimeTrackBundle\Calendar\CalendarOAuthClientInterface;
use Nowo\TimeTrackBundle\Calendar\CalendarOAuthClients;
use Nowo\TimeTrackBundle\Calendar\CalendarPersonalDataExporter;
use Nowo\TimeTrackBundle\Calendar\CalendarReaderInterface;
use Nowo\TimeTrackBundle\Calendar\CalendarRefHasher;
use Nowo\TimeTrackBundle\Calendar\CalendarRuleService;
use Nowo\TimeTrackBundle\Calendar\CalendarSettings;
use Nowo\TimeTrackBundle\Calendar\CalendarSuggestionService;
use Nowo\TimeTrackBundle\Calendar\CalendarSyncService;
use Nowo\TimeTrackBundle\Calendar\CalendarTokenEndpoint;
use Nowo\TimeTrackBundle\Calendar\CalendarWorkingHours;
use Nowo\TimeTrackBundle\Calendar\GoogleCalendarEventSource;
use Nowo\TimeTrackBundle\Calendar\GoogleCalendarOAuthClient;
use Nowo\TimeTrackBundle\Calendar\MicrosoftCalendarEventSource;
use Nowo\TimeTrackBundle\Calendar\MicrosoftCalendarOAuthClient;
use Nowo\TimeTrackBundle\Client\AllowAllClientEffectiveScopes;
use Nowo\TimeTrackBundle\Client\AllowAllClientScopeVisibility;
use Nowo\TimeTrackBundle\Client\AllowAllUpdateCredentialState;
use Nowo\TimeTrackBundle\Client\AlwaysActiveClientCredentialState;
use Nowo\TimeTrackBundle\Client\ClientAccountChecker;
use Nowo\TimeTrackBundle\Client\ClientApiAuditor;
use Nowo\TimeTrackBundle\Client\ClientApiGuard;
use Nowo\TimeTrackBundle\Client\ClientApiRateLimiter;
use Nowo\TimeTrackBundle\Client\ClientApiSettingsProviderInterface;
use Nowo\TimeTrackBundle\Client\ClientAuthenticatorInterface;
use Nowo\TimeTrackBundle\Client\ClientCapabilitiesResolver;
use Nowo\TimeTrackBundle\Client\ClientContextResolver;
use Nowo\TimeTrackBundle\Client\ClientCredentialStateInterface;
use Nowo\TimeTrackBundle\Client\ClientDistributionProviderInterface;
use Nowo\TimeTrackBundle\Client\ClientEffectiveScopesInterface;
use Nowo\TimeTrackBundle\Client\ClientFamilyTokenAuthenticator;
use Nowo\TimeTrackBundle\Client\ClientIdempotencyStore;
use Nowo\TimeTrackBundle\Client\ClientLoginRateLimiter;
use Nowo\TimeTrackBundle\Client\ClientMinSupportedVersionProviderInterface;
use Nowo\TimeTrackBundle\Client\ClientResponseFactory;
use Nowo\TimeTrackBundle\Client\ClientScopeVisibilityInterface;
use Nowo\TimeTrackBundle\Client\ClientSeasonPresenter;
use Nowo\TimeTrackBundle\Client\ClientTaskPresenter;
use Nowo\TimeTrackBundle\Client\ClientTokenRevoker;
use Nowo\TimeTrackBundle\Client\ClientWorkingTimeContext;
use Nowo\TimeTrackBundle\Client\ConfigClientApiSettingsProvider;
use Nowo\TimeTrackBundle\Client\ConfigClientDistributionProvider;
use Nowo\TimeTrackBundle\Client\ConfigClientMinSupportedVersionProvider;
use Nowo\TimeTrackBundle\Client\ConfigDeviceScopeFamilyProvider;
use Nowo\TimeTrackBundle\Client\CurrentClientContext;
use Nowo\TimeTrackBundle\Client\DefaultClientAuthenticator;
use Nowo\TimeTrackBundle\Client\DesktopUpdateCredentialIssuerInterface;
use Nowo\TimeTrackBundle\Client\DesktopUpdateCredentials;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamilyProviderInterface;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamilyRegistry;
use Nowo\TimeTrackBundle\Client\DeviceSessionCascade;
use Nowo\TimeTrackBundle\Client\IdentityScopePolicy;
use Nowo\TimeTrackBundle\Client\IdleCheckSettingsResolver;
use Nowo\TimeTrackBundle\Client\NullClientUserProfileProvider;
use Nowo\TimeTrackBundle\Client\OpaqueClientCredentialIssuer;
use Nowo\TimeTrackBundle\Client\SignInMethods;
use Nowo\TimeTrackBundle\Client\UpdateCredentialStateInterface;
use Nowo\TimeTrackBundle\Command\BackfillEntryScopeCommand;
use Nowo\TimeTrackBundle\Command\CalendarSyncCommand;
use Nowo\TimeTrackBundle\Command\CheckAllocationCommand;
use Nowo\TimeTrackBundle\Command\PurgeExpiredClientTokensCommand;
use Nowo\TimeTrackBundle\Command\TimesheetsAutoLockCommand;
use Nowo\TimeTrackBundle\Command\TimesheetsPurgeCommand;
use Nowo\TimeTrackBundle\Controller\TimeTrackCalendarApiController;
use Nowo\TimeTrackBundle\Controller\TimeTrackClientApiController;
use Nowo\TimeTrackBundle\Controller\TimeTrackClientDeviceController;
use Nowo\TimeTrackBundle\Controller\TimeTrackDeviceVerificationController;
use Nowo\TimeTrackBundle\Controller\TimeTrackManageController;
use Nowo\TimeTrackBundle\Controller\TimeTrackMeetingsApiController;
use Nowo\TimeTrackBundle\Controller\TimeTrackMonitoringApiController;
use Nowo\TimeTrackBundle\Controller\TimeTrackWorkingTimeApiController;
use Nowo\TimeTrackBundle\DependencyInjection\Compiler\ClientSeasonSourcePass;
use Nowo\TimeTrackBundle\DependencyInjection\Compiler\ClientUserCheckerPass;
use Nowo\TimeTrackBundle\DependencyInjection\Compiler\PrivateEntityManagerPass;
use Nowo\TimeTrackBundle\DependencyInjection\Compiler\ScopeFamilyMinterPass;
use Nowo\TimeTrackBundle\DependencyInjection\Compiler\TimeSubjectProvidersPass;
use Nowo\TimeTrackBundle\DependencyInjection\Compiler\TimeTrackPortsPass;
use Nowo\TimeTrackBundle\Doctrine\DoctrineUserReferenceResolver;
use Nowo\TimeTrackBundle\Doctrine\FormerPersonSnapshotListener;
use Nowo\TimeTrackBundle\Doctrine\PrivateEntityManagerMiddleware;
use Nowo\TimeTrackBundle\Doctrine\PrivateEntityManagerSubscriber;
use Nowo\TimeTrackBundle\Doctrine\TimeTrackEntityManager;
use Nowo\TimeTrackBundle\Doctrine\TimeTrackExactKeyColumns;
use Nowo\TimeTrackBundle\Doctrine\TimeTrackManagerRegistry;
use Nowo\TimeTrackBundle\Doctrine\TimeTrackMetadataListener;
use Nowo\TimeTrackBundle\Doctrine\UnitOfWorkBoundaries;
use Nowo\TimeTrackBundle\Entry\TimeEntryOperations;
use Nowo\TimeTrackBundle\Entry\TimeEntryOperationsInterface;
use Nowo\TimeTrackBundle\Enum\TimesheetPeriodKind;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\EventSubscriber\StorageFailureConflictFormatter;
use Nowo\TimeTrackBundle\EventSubscriber\StorageFailureSubscriber;
use Nowo\TimeTrackBundle\Form\TimerActionType;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryWriter;
use Nowo\TimeTrackBundle\Integration\NoServiceAccountPolicy;
use Nowo\TimeTrackBundle\Integration\NullTimeEntryBillableDefaultProvider;
use Nowo\TimeTrackBundle\Integration\ServiceAccountPolicyInterface;
use Nowo\TimeTrackBundle\Integration\TimeEntryBillableDefaultProviderInterface;
use Nowo\TimeTrackBundle\Meeting\MeetingContext;
use Nowo\TimeTrackBundle\Meeting\MeetingLinkDetector;
use Nowo\TimeTrackBundle\Meeting\MeetingQueryParser;
use Nowo\TimeTrackBundle\Meeting\MeetingResponder;
use Nowo\TimeTrackBundle\Meeting\MeetingSettings;
use Nowo\TimeTrackBundle\Monitoring\HmacMonitoringUploadSigner;
use Nowo\TimeTrackBundle\Monitoring\MonitoringAcknowledgementStoreInterface;
use Nowo\TimeTrackBundle\Monitoring\MonitoringActivityBudget;
use Nowo\TimeTrackBundle\Monitoring\MonitoringContext;
use Nowo\TimeTrackBundle\Monitoring\MonitoringGate;
use Nowo\TimeTrackBundle\Monitoring\MonitoringSettings;
use Nowo\TimeTrackBundle\Monitoring\MonitoringSpanDiscardListener;
use Nowo\TimeTrackBundle\Monitoring\MonitoringTeamViewGuard;
use Nowo\TimeTrackBundle\Monitoring\MonitoringUploadSignerInterface;
use Nowo\TimeTrackBundle\PersonalData\DoctrineTimeTrackPersonalData;
use Nowo\TimeTrackBundle\PersonalData\TimeTrackPersonalDataInterface;
use Nowo\TimeTrackBundle\Port\Internal\ClientCredentialIssuerInterface;
use Nowo\TimeTrackBundle\Port\Internal\ClientUserProfileProviderInterface;
use Nowo\TimeTrackBundle\Port\Internal\TaskAccessCheckerInterface;
use Nowo\TimeTrackBundle\Port\Internal\TaskKeyResolverInterface;
use Nowo\TimeTrackBundle\Port\Internal\TaskProviderInterface;
use Nowo\TimeTrackBundle\Port\Internal\TeamContextProviderInterface;
use Nowo\TimeTrackBundle\Port\Internal\TimesheetScopeProviderInterface;
use Nowo\TimeTrackBundle\Port\Internal\UserReferenceResolverInterface;
use Nowo\TimeTrackBundle\Port\Internal\WorkedTimeSourceInterface;
use Nowo\TimeTrackBundle\Port\Internal\WorkingCalendarProviderInterface;
use Nowo\TimeTrackBundle\Query\ClientAccessQueryInterface;
use Nowo\TimeTrackBundle\Query\ConnectedClientDevicesQueryInterface;
use Nowo\TimeTrackBundle\Query\DoctrineTimeTrackQuery;
use Nowo\TimeTrackBundle\Query\RunningTimerQueryInterface;
use Nowo\TimeTrackBundle\Query\TimeEntryQueryInterface;
use Nowo\TimeTrackBundle\Query\TimeEntryTotalsQueryInterface;
use Nowo\TimeTrackBundle\Repository\ActiveTimerRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\BalanceLedgerRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\CalendarConnectionRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\CalendarRuleRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\CalendarSuggestionRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\ClientSessionRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\ClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\CredentialClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\DeviceAuthorizationRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmActiveTimerRepository;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmBalanceLedgerRepository;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmCalendarRepository;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmClientTokenRepository;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmDeviceAuthorizationRepository;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmMonitoringAcknowledgementStore;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmMonitoringUploadIntentRepository;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmTimeEntryRepository;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmTimeEntryRevisionRepository;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmTimesheetEventRepository;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmTimesheetRepository;
use Nowo\TimeTrackBundle\Repository\ImportedTimeEntryRepositoryResolver;
use Nowo\TimeTrackBundle\Repository\ImportedTimeEntryStoreInterface;
use Nowo\TimeTrackBundle\Repository\MonitoringUploadIntentRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\TimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\TimeEntryRevisionRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\TimesheetEventRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\TimesheetRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\TimesheetRetentionRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\UserClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Retention\DoctrineTimeEntryRevisionTextsEraser;
use Nowo\TimeTrackBundle\Retention\FormerPersonTimeEntries;
use Nowo\TimeTrackBundle\Retention\TimeEntryRetentionPolicy;
use Nowo\TimeTrackBundle\Retention\TimeEntryRevisionTextsEraserInterface;
use Nowo\TimeTrackBundle\Routing\TimeTrackRouteLoader;
use Nowo\TimeTrackBundle\Security\AllowAllTimeTrackAccessChecker;
use Nowo\TimeTrackBundle\Security\ConfigurableTimeTrackAccessChecker;
use Nowo\TimeTrackBundle\Security\TaskProviderTaskAccessChecker;
use Nowo\TimeTrackBundle\Security\TimeTrackAccessCheckerInterface;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Service\DeviceAuthorizationService;
use Nowo\TimeTrackBundle\Service\DeviceFamilyExchangeService;
use Nowo\TimeTrackBundle\Service\ImportedTimeEntryVoidService;
use Nowo\TimeTrackBundle\Service\ManualEntryService;
use Nowo\TimeTrackBundle\Service\TeamAccessGuard;
use Nowo\TimeTrackBundle\Service\TimeEntryBillableService;
use Nowo\TimeTrackBundle\Service\TimeEntryHistory;
use Nowo\TimeTrackBundle\Service\TimeEntryVoidService;
use Nowo\TimeTrackBundle\Service\TimerService;
use Nowo\TimeTrackBundle\Subject\ActivityTypeCatalog;
use Nowo\TimeTrackBundle\Subject\AllocationGuard;
use Nowo\TimeTrackBundle\Subject\AllocationLabeler;
use Nowo\TimeTrackBundle\Subject\EmptySubjectProviders;
use Nowo\TimeTrackBundle\Subject\ScopeTimeSubjectProvider;
use Nowo\TimeTrackBundle\Subject\TimeSubjectLabelResolver;
use Nowo\TimeTrackBundle\Subject\TimeSubjectProviderInterface;
use Nowo\TimeTrackBundle\Subject\TimeSubjectRegistry;
use Nowo\TimeTrackBundle\TaskMove\TaskTimeMover;
use Nowo\TimeTrackBundle\Timer\HostTimerApi;
use Nowo\TimeTrackBundle\Timesheet\AuditChainVerifier;
use Nowo\TimeTrackBundle\Timesheet\PeriodLockGuard;
use Nowo\TimeTrackBundle\Timesheet\SingleScopeProvider;
use Nowo\TimeTrackBundle\Timesheet\TimesheetAccessGuard;
use Nowo\TimeTrackBundle\Timesheet\TimesheetAuditTrail;
use Nowo\TimeTrackBundle\Timesheet\TimesheetFormHandler;
use Nowo\TimeTrackBundle\Timesheet\TimesheetPersonalDataExporter;
use Nowo\TimeTrackBundle\Timesheet\TimesheetService;
use Nowo\TimeTrackBundle\Timesheet\TimesheetSnapshotBuilder;
use Nowo\TimeTrackBundle\Timesheet\TimesheetTimezoneResolver;
use Nowo\TimeTrackBundle\TimeTrackBundle;
use Nowo\TimeTrackBundle\Transaction\TimeTrackTransactionRunner;
use Nowo\TimeTrackBundle\Twig\TimeTrackTwigExtension;
use Nowo\TimeTrackBundle\Ui\TimesheetDialogResponder;
use Nowo\TimeTrackBundle\Ui\TimesheetViewBuilder;
use Nowo\TimeTrackBundle\UserRef\HostUserRows;
use Nowo\TimeTrackBundle\UserRef\UserMapping;
use Nowo\TimeTrackBundle\WorkingTime\BalanceLedger;
use Nowo\TimeTrackBundle\WorkingTime\ConfigOvertimePolicy;
use Nowo\TimeTrackBundle\WorkingTime\DerivedWorkingCalendar;
use Nowo\TimeTrackBundle\WorkingTime\OvertimePolicyInterface;
use Nowo\TimeTrackBundle\WorkingTime\TaskTimeWorkedTimeSource;
use Nowo\TimeTrackBundle\WorkingTime\WorkingTimeBalanceService;
use Nowo\TransactionDoctrine\Symfony\Conflict\ConflictResponseFormatterInterface;
use Nowo\UiKitBundle\Dialog\RemoteDialogResponder;
use Psr\Clock\ClockInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Security\Core\User\UserCheckerInterface;

use function array_diff;
use function array_diff_key;
use function array_key_exists;
use function array_unique;
use function array_values;
use function implode;
use function in_array;
use function interface_exists;
use function is_array;
use function is_bool;
use function is_string;
use function rtrim;
use function sprintf;

/**
 * Loads the bundle services and parameters and prepends the Doctrine mapping, UiKit and FormKit defaults.
 */
final class TimeTrackExtension extends Extension implements PrependExtensionInterface
{
    /** Since 2.2.0: the tag of the {@see DeviceScopeFamilyProviderInterface} services (autoconfigured). */
    public const SCOPE_FAMILY_PROVIDER_TAG = 'nowo_time_track.device_scope_family_provider';

    /** Since 1.23.0: the source manager of the private entity manager. */
    public const PRIVATE_ENTITY_MANAGER_SOURCE_PARAMETER = 'nowo_time_track.private_entity_manager.source';

    /** 2.0 (REQ-ARCH-001 rule 6): `database.private_entity_manager: false` fails the container build. */
    public const PRIVATE_ENTITY_MANAGER_REMOVED = 'nowo_time_track.database.private_entity_manager: false is no longer supported: since 2.0 TimeTrack reads and writes its rows only through its private entity manager and never flushes, clears or closes yours. Remove the option (true has no effect either), flush your own pending changes yourself and change TimeTrack rows through its services; see UPGRADING "To 2.0.0".';

    /** 2.0: `"*"` in `clients.cors_allowed_origins` (deprecated since 1.9) fails the container build. */
    public const CORS_WILDCARD_REMOVED = 'nowo_time_track.clients.cors_allowed_origins contains "*": since 2.0 the client API allows exact origins only. List each extension origin instead, e.g. "nowo_time_track: { client_api: { allowed_origins: [\'chrome-extension://<extension-id>\'] } }"; see UPGRADING "To 2.0.0".';

    /** 2.0: `clients.cors_allow_any_extension_origin: true` (deprecated since 1.9) fails the container build. */
    public const CORS_ANY_EXTENSION_REMOVED = 'nowo_time_track.clients.cors_allow_any_extension_origin: true is no longer supported: since 2.0 the client API allows exact origins only. Remove the option and list each extension origin in "nowo_time_track.client_api.allowed_origins"; see UPGRADING "To 2.0.0".';

    /** 2.0: `client_api.allow_tauri_webview_origins: true` (the 1.x default, deprecated) fails the container build. */
    public const TAURI_WEBVIEW_ORIGINS_REMOVED = 'nowo_time_track.client_api.allow_tauri_webview_origins: true is no longer supported: since 2.0 the client API no longer accepts the Tauri webview origins of the 1.x desktop agent (the 1.9+ desktop app sends no Origin). Remove the option; see UPGRADING "To 2.0.0".';

    /**
     * Registers the parameters, repositories, access checker, client services and Twig globals from the configuration.
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        $config        = $this->processConfiguration($configuration, $configs);

        $prefix            = rtrim((string) $config['table_prefix'], '_');
        $entriesTable      = $prefix . '_entries';
        $activeTimersTable = $prefix . '_active_timers';
        $clientTokensTable = $prefix . '_client_tokens';
        $deviceCodesTable  = $prefix . '_device_codes';
        $timesheetsTable   = $prefix . '_timesheets';
        $emName            = (string) $config['database']['entity_manager'];
        $clients           = $config['clients'];
        $security          = $config['security'];

        self::assertLiteralBooleans([
            'security.allow_unauthenticated' => $security['allow_unauthenticated'],
            'clients.enabled'                => $clients['enabled'],
            'client_api.device_flow.enabled' => $config['client_api']['device_flow']['enabled'],
            'timesheets.enabled'             => $config['timesheets']['enabled'],
            'timesheets.audit_blocked_edits' => $config['timesheets']['audit_blocked_edits'],
            'working_time.enabled'           => $config['working_time']['enabled'],
            'imports.voidable'               => $config['imports']['voidable'],
        ]);

        $container->setParameter('nowo_time_track.user_class', $config['user_class']);
        $container->setParameter('nowo_time_track.user_mapping', $config['user_mapping']);
        $container->setParameter('nowo_time_track.entries_table', $entriesTable);
        $container->setParameter('nowo_time_track.active_timers_table', $activeTimersTable);
        $container->setParameter('nowo_time_track.client_tokens_table', $clientTokensTable);
        $container->setParameter('nowo_time_track.device_codes_table', $deviceCodesTable);
        $container->setParameter('nowo_time_track.clients.enabled', $clients['enabled']);
        $container->setParameter('nowo_time_track.clients.token_ttl', (int) $clients['token_ttl']);
        $container->setParameter('nowo_time_track.clients.idle_threshold_seconds', (int) $clients['idle_threshold_seconds']);
        $container->setParameter('nowo_time_track.clients.routes', $clients['routes']);
        $container->setParameter('nowo_time_track.clients.cors_allowed_origins', $clients['cors_allowed_origins']);
        $container->setParameter('nowo_time_track.routes', $config['routes']);
        // Since 2.5.0: the history page's route name (the reports and the week grid link to it).
        $container->setParameter('nowo_time_track.routes.entry_history.name', $config['routes']['entry_history']['name']);
        $container->setParameter('nowo_time_track.web_ui.layout_template', $config['web_ui']['layout_template']);
        $container->setParameter('nowo_time_track.web_ui.templates', $config['web_ui']['templates']);
        $container->setParameter('nowo_time_track.reports.page_size', (int) $config['reports']['page_size']);
        $container->setParameter('nowo_time_track.route_prefix', $config['route_prefix']);
        $container->setParameter('nowo_time_track.security.admin_roles', $security['admin_roles']);
        $container->setParameter('nowo_time_track.security.access_roles', $security['access_roles']);
        $container->setParameter('nowo_time_track.security.access_checker', $security['access_checker']);
        $container->setParameter('nowo_time_track.security.allow_unauthenticated', $security['allow_unauthenticated']);

        if (
            !$security['allow_unauthenticated']
            && !$this->isSecurityBundleAvailable($container)
        ) {
            throw new LogicException('TimeTrackBundle manage UI requires symfony/security-bundle when security.allow_unauthenticated is false.');
        }

        if ($security['manager_can_edit_entries'] === false) {
            throw new InvalidConfigurationException(Configuration::MANAGER_CAN_EDIT_ENTRIES_REMOVED);
        }
        $this->registerAccessChecker($container, $security);

        $taskProviderId = $config['task_provider'] ?? StubTaskProvider::class;
        if (!is_string($taskProviderId) || $taskProviderId === '') {
            $taskProviderId = StubTaskProvider::class;
        }
        if ($taskProviderId === StubTaskProvider::class && !$container->hasDefinition(StubTaskProvider::class)) {
            $container->setDefinition(StubTaskProvider::class, new Definition(StubTaskProvider::class));
        }
        $container->setAlias(TaskProviderInterface::class, $taskProviderId);

        $teamProviderId = $config['team_context_provider'] ?? NullTeamContextProvider::class;
        if (!is_string($teamProviderId) || $teamProviderId === '') {
            $teamProviderId = NullTeamContextProvider::class;
        }
        if ($teamProviderId === NullTeamContextProvider::class && !$container->hasDefinition(NullTeamContextProvider::class)) {
            $container->setDefinition(NullTeamContextProvider::class, new Definition(NullTeamContextProvider::class));
        }
        $container->setAlias(TeamContextProviderInterface::class, $teamProviderId);

        // REQ-ARCH-001 rule 6: since 2.0 the private entity manager is the only mode (opt-in since 1.23.0).
        if ($config['database']['private_entity_manager'] === false) {
            throw new InvalidConfigurationException(self::PRIVATE_ENTITY_MANAGER_REMOVED);
        }
        $this->registerPrivateEntityManager($container, $emName);
        $emRef       = new Reference(TimeTrackEntityManager::class);
        $registryRef = new Reference(TimeTrackManagerRegistry::class);
        $this->registerTransactions($container, $emRef, $registryRef, $emName);
        $this->refuseRemovedClientOrigins($config);

        foreach ([
            DoctrineOrmTimeEntryRepository::class           => TimeEntryRepositoryInterface::class,
            DoctrineOrmActiveTimerRepository::class         => ActiveTimerRepositoryInterface::class,
            DoctrineOrmClientTokenRepository::class         => ClientTokenRepositoryInterface::class,
            DoctrineOrmDeviceAuthorizationRepository::class => DeviceAuthorizationRepositoryInterface::class,
        ] as $repoClass => $interface) {
            $repoDefinition = (new Definition($repoClass))
                ->setAutowired(false)
                ->setArgument('$entityManager', $emRef)
                ->setArgument('$managerRegistry', $registryRef);
            // Since 1.27.0 (Beacon spec 239): the bundle's own transaction runner, by its concrete class (the client token
            // store since 1.34.0: its revocation by id).
            // @igor-ignore - Container build time: a service Definition of this extension, not a runtime service.
            $repoDefinition->setArgument('$runner', new Reference(TimeTrackTransactionRunner::class));
            if ($repoClass === DoctrineOrmTimeEntryRepository::class) {
                // Since the delta GG-D-2 fix: warns when a user row cannot be locked.
                // @igor-ignore - Container build time: a service Definition of this extension, not a runtime service.
                $repoDefinition->setArgument('$logger', new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE));
                // @igor-ignore - Container build time: a service Definition of this extension, not a runtime service.
                $repoDefinition->addTag('monolog.logger', ['channel' => 'time_track']);
            }
            if (in_array($repoClass, [DoctrineOrmClientTokenRepository::class, DoctrineOrmDeviceAuthorizationRepository::class], true)) {
                // @igor-ignore - Container build time: a service Definition of this extension, not a runtime service.
                $repoDefinition->setArgument('$clock', new Reference(ClockInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE));
            }
            $container->setDefinition($repoClass, $repoDefinition);
            $container->setAlias($interface, $repoClass);
        }
        // Bulk revocation by credential: a separate alias so host decorators of ClientTokenRepositoryInterface keep working.
        $container->setAlias(CredentialClientTokenRepositoryInterface::class, DoctrineOrmClientTokenRepository::class);
        // 1.34.0: one session by its id (ClientTokenRevoker::revokeById()), a separate alias for the same reason.
        $container->setAlias(ClientSessionRepositoryInterface::class, DoctrineOrmClientTokenRepository::class);
        // 1.35.0: every session of a user (ClientTokenRevoker::revokeAllForUser()), a separate alias for the same reason.
        $container->setAlias(UserClientTokenRepositoryInterface::class, DoctrineOrmClientTokenRepository::class);
        // 1.35.0 (DDD-host checklist B7): the read ports (views by owner / tenant ids) and the personal-data port (export and
        // erasure by user id), on the bundle's entity manager; public so hosts stop writing DQL over the bundle's entities.
        $container->setDefinition(DoctrineTimeTrackQuery::class, (new Definition(DoctrineTimeTrackQuery::class))
            ->setArguments([
                '$entityManager' => $emRef,
                '$clock'         => new Reference(ClockInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]));
        // Since 2.1.0 (Beacon spec 256): the read-only allocation check on the bundle's entity manager.
        $container->setDefinition(CheckAllocationCommand::class, (new Definition(CheckAllocationCommand::class))
            ->setArguments([
                '$entityManager' => $emRef,
                '$subjects'      => new Reference(TimeSubjectRegistry::class),
                '$activityTypes' => new Reference(ActivityTypeCatalog::class),
                '$lockGuard'     => new Reference(PeriodLockGuard::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$userClass'     => '%nowo_time_track.user_class%',
            ])
            ->addTag('console.command'));
        // Since 2.1.0: the bounded totals port (Beacon spec 256) on the same service; since 2.2.0 the connected devices port.
        foreach ([TimeEntryQueryInterface::class, TimeEntryTotalsQueryInterface::class, RunningTimerQueryInterface::class, ClientAccessQueryInterface::class, ConnectedClientDevicesQueryInterface::class] as $port) {
            $container->setAlias($port, DoctrineTimeTrackQuery::class)->setPublic(true);
        }
        $container->setDefinition(DoctrineTimeTrackPersonalData::class, (new Definition(DoctrineTimeTrackPersonalData::class))
            ->setArguments([
                '$entityManager' => $emRef,
                '$runner'        => new Reference(TimeTrackTransactionRunner::class),
                '$entries'       => new Reference(TimeEntryQueryInterface::class),
                '$timers'        => new Reference(RunningTimerQueryInterface::class),
                '$clientAccess'  => new Reference(ClientAccessQueryInterface::class),
                '$entryStore'    => new Reference(TimeEntryRepositoryInterface::class),
                '$formerPeople'  => new Reference(FormerPersonTimeEntries::class),
                '$calendars'     => new Reference(CalendarPersonalDataExporter::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$clock'         => new Reference(ClockInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$logger'        => new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
                '$allocations'   => new Reference(AllocationLabeler::class),
                '$userClass'     => '%nowo_time_track.user_class%',
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        $container->setAlias(TimeTrackPersonalDataInterface::class, DoctrineTimeTrackPersonalData::class)->setPublic(true);
        // Since 2.6.0: the public port that erases what entry revisions copied, for hosts with their own retention.
        $container->setDefinition(DoctrineTimeEntryRevisionTextsEraser::class, (new Definition(DoctrineTimeEntryRevisionTextsEraser::class))
            ->setArguments([
                '$entityManager' => $emRef,
                '$runner'        => new Reference(TimeTrackTransactionRunner::class),
            ]));
        $container->setAlias(TimeEntryRevisionTextsEraserInterface::class, DoctrineTimeEntryRevisionTextsEraser::class)->setPublic(true);

        // REQ-SEC-006: the bundle's own declaration of its identity / access-key columns, built from the same
        // configuration the schema is. Autoconfigured, so MigrationsKit tags it
        // (nowo:migrations:check-key-collations) with no registration by the host; the person reference columns are
        // declared inactive with the relation mapping instead of being omitted.
        $container->setDefinition(TimeTrackExactKeyColumns::class, (new Definition(TimeTrackExactKeyColumns::class))
            ->setAutowired(false)
            ->setArgument('$tablePrefix', $prefix)
            ->setArgument('$userMapping', $config['user_mapping'])
            ->setAutoconfigured(true));

        $container->setDefinition(TimeTrackMetadataListener::class, (new Definition(TimeTrackMetadataListener::class))
            ->setArgument('$entriesTableName', $entriesTable)
            ->setArgument('$activeTimersTableName', $activeTimersTable)
            ->setArgument('$clientTokensTableName', $clientTokensTable)
            ->setArgument('$userClass', $config['user_class'])
            ->setArgument('$deviceCodesTableName', $deviceCodesTable)
            ->setArgument('$timesheetsTableName', $timesheetsTable)
            ->setArgument('$timesheetEventsTableName', $prefix . '_timesheet_events')
            ->setArgument('$balanceLedgerTableName', $prefix . '_balance_ledger')
            ->setArgument('$calendarConnectionsTableName', $prefix . '_calendar_connections')
            ->setArgument('$calendarSuggestionsTableName', $prefix . '_calendar_suggestions')
            ->setArgument('$calendarRulesTableName', $prefix . '_calendar_rules')
            ->setArgument('$userMapping', $config['user_mapping'])
            ->setArgument('$hostUsersTableName', $prefix . '_host_users')
            ->setArgument('$logger', new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE))
            ->setArgument('$monitoringAcknowledgementsTableName', $prefix . '_monitoring_acknowledgements')
            ->setArgument('$monitoringUploadIntentsTableName', $prefix . '_monitoring_upload_intents')
            ->setArgument('$entryRevisionsTableName', $prefix . '_entry_revisions')
            ->addTag('monolog.logger', ['channel' => 'time_track'])
            ->addTag('doctrine.event_listener', ['event' => 'loadClassMetadata']));

        $loginRateLimit = $clients['login_rate_limit'];
        $container->setDefinition(ClientLoginRateLimiter::class, (new Definition(ClientLoginRateLimiter::class))
            ->setAutowired(false)
            ->setArgument('$cache', new Reference((string) $loginRateLimit['cache_pool']))
            ->setArgument('$maxAttempts', $loginRateLimit['max_attempts'])
            ->setArgument('$intervalSeconds', $loginRateLimit['interval_seconds'])
            ->setArgument('$enabled', (bool) $loginRateLimit['enabled'])
            ->setArgument('$maxAttemptsPerIp', $loginRateLimit['max_attempts_per_ip'])
            ->setArgument('$maxAttemptsPerUsername', $loginRateLimit['max_attempts_per_username']));

        $authenticatorId = $clients['authenticator'] ?? null;
        if (!is_string($authenticatorId) || $authenticatorId === '') {
            $authenticatorId  = DefaultClientAuthenticator::class;
            $authenticatorDef = (new Definition(DefaultClientAuthenticator::class))
                ->setAutowired(false)
                ->setArgument('$passwordHasher', new Reference('security.user_password_hasher'));
            $userProviderId = $clients['user_provider'] ?? null;
            if (is_string($userProviderId) && $userProviderId !== '') {
                $authenticatorDef->setArgument('$userProvider', new Reference($userProviderId));
            } else {
                $authenticatorDef->setAutowired(true);
            }
            $container->setDefinition(DefaultClientAuthenticator::class, $authenticatorDef);
        }
        $container->setAlias(ClientAuthenticatorInterface::class, $authenticatorId);

        $container->setDefinition(ClientResponseFactory::class, (new Definition(ClientResponseFactory::class))
            ->setAutowired(false)
            ->setArgument('$allowedOrigins', $clients['cors_allowed_origins'])
            ->setArgument('$settingsProvider', new Reference(ClientApiSettingsProviderInterface::class)));

        $container->setDefinition(TeamAccessGuard::class, (new Definition(TeamAccessGuard::class))
            ->setAutowired(false)
            ->setArgument('$teamContext', new Reference(TeamContextProviderInterface::class))
            ->setArgument('$eventDispatcher', new Reference('event_dispatcher'))
            ->setArgument('$adminRoles', $security['admin_roles'])
            ->setArgument('$managerCanViewEntries', $security['manager_can_view_entries'])
            ->setArgument('$managerCanEditEntries', true)
            ->setArgument('$managerRegistry', new Reference('doctrine', ContainerInterface::NULL_ON_INVALID_REFERENCE)));

        $loader = new YamlFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config'));
        $loader->load('services.yaml');

        $this->registerClientApi($container, $config);
        $this->registerImports($container, $config);
        $this->registerTimesheets($container, $config, $emRef, $registryRef);
        /** @var list<class-string> $acceptedUserClasses */
        $acceptedUserClasses = $config['accepted_user_classes'];
        $this->registerUserReferences($container, (string) $config['user_class'], $emRef, $acceptedUserClasses, (string) $config['user_mapping']);
        $this->registerMonitoring($container, $config, $emRef, $registryRef);
        $this->registerBillable($container);
        $this->registerServiceAccounts($container, $config['service_account_policy'] ?? null);
        $this->registerEntriesWithoutTask($container, $config);
        $this->registerEntryOperations($container, $emRef, $acceptedUserClasses, $config['correlation_id_provider'] ?? null);

        if ($container->hasDefinition(TimeTrackTwigExtension::class)) {
            $container->getDefinition(TimeTrackTwigExtension::class)
                ->setArgument('$distributionProvider', new Reference(ClientDistributionProviderInterface::class));
        }
    }

    /**
     * 2.0 (announced in 1.9, notices since 1.33.0): the client API allows exact origins only. `"*"` in
     * `clients.cors_allowed_origins`, `client_api.allow_tauri_webview_origins: true` and
     * `clients.cors_allow_any_extension_origin: true` fail the container build.
     *
     * @param array<string, mixed> $config the processed configuration
     *
     * @throws InvalidConfigurationException when one of them is set
     */
    private function refuseRemovedClientOrigins(array $config): void
    {
        /** @var array{cors_allowed_origins: list<string>, cors_allow_any_extension_origin: bool|null} $clients */
        $clients = $config['clients'];
        if (in_array('*', $clients['cors_allowed_origins'], true)) {
            throw new InvalidConfigurationException(self::CORS_WILDCARD_REMOVED);
        }
        if ($clients['cors_allow_any_extension_origin'] === true) {
            throw new InvalidConfigurationException(self::CORS_ANY_EXTENSION_REMOVED);
        }
        /** @var array{allow_tauri_webview_origins: bool|null} $api */
        $api = $config['client_api'];
        if ($api['allow_tauri_webview_origins'] === true) {
            throw new InvalidConfigurationException(self::TAURI_WEBVIEW_ORIGINS_REMOVED);
        }
    }

    /**
     * Since 1.26.0 (contract §24, spec 199): activity monitoring — the intent store and the default acknowledgement store
     * (always registered: their tables are always mapped), the default signer, the host ports, the context, the gate
     * and the controller; `GET me` gets the context. Off (every route 404, no `GET me` block) without
     * `client_api.monitoring.policy_source`.
     *
     * @param array<string, mixed> $config Processed configuration
     */
    private function registerMonitoring(ContainerBuilder $container, array $config, Reference $emRef, Reference $registryRef): void
    {
        /** @var array{monitoring: array{policy_source: string|null, evidence_store: string|null, acknowledgement_store: string|null, signer: string|null, signing_key: string|null, upload_base_url: string|null, rate_limit: array{intents_per_10_min: int, uploads_per_10_min: int, activity_per_10_min: int}}, rate_limit: array{cache_pool: string}} $api */
        $api        = $config['client_api'];
        $monitoring = $api['monitoring'];
        /** @var string|null $workdayProvider */
        $workdayProvider = $config['client_api']['workday_provider'] ?? null;
        /** @var array{routes: array<string, array{path: string, name: string}>} $clients */
        $clients   = $config['clients'];
        $loggerRef = new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $clockRef  = new Reference(ClockInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $policy    = $monitoring['policy_source'];
        $evidence  = $monitoring['evidence_store'];
        $enabled   = is_string($policy) && $policy !== '' && is_string($evidence) && $evidence !== '';
        $container->setParameter('nowo_time_track.client_api.monitoring.enabled', $enabled);

        $container->setDefinition(DoctrineOrmMonitoringUploadIntentRepository::class, (new Definition(DoctrineOrmMonitoringUploadIntentRepository::class))
            ->setArguments(['$entityManager' => $emRef, '$managerRegistry' => $registryRef]));
        $container->setAlias(MonitoringUploadIntentRepositoryInterface::class, DoctrineOrmMonitoringUploadIntentRepository::class);
        $container->setDefinition(DoctrineOrmMonitoringAcknowledgementStore::class, (new Definition(DoctrineOrmMonitoringAcknowledgementStore::class))
            ->setArguments([
                '$entityManager'   => $emRef,
                '$userReferences'  => new Reference(UserReferenceResolverInterface::class),
                '$managerRegistry' => $registryRef,
            ]));
        $container->setDefinition(HmacMonitoringUploadSigner::class, (new Definition(HmacMonitoringUploadSigner::class))
            ->setArguments(['$secret' => is_string($monitoring['signing_key']) && $monitoring['signing_key'] !== '' ? $monitoring['signing_key'] : '%kernel.secret%']));
        foreach ([
            MonitoringAcknowledgementStoreInterface::class => [$monitoring['acknowledgement_store'], DoctrineOrmMonitoringAcknowledgementStore::class],
            MonitoringUploadSignerInterface::class         => [$monitoring['signer'], HmacMonitoringUploadSigner::class],
        ] as $interface => [$serviceId, $default]) {
            $container->setAlias($interface, is_string($serviceId) && $serviceId !== '' ? $serviceId : $default);
        }

        $container->setDefinition(MonitoringSettings::class, (new Definition(MonitoringSettings::class))
            ->setArguments([
                '$uploadRoute'      => $clients['routes']['monitoring_upload']['name'],
                '$intentsPer10Min'  => $monitoring['rate_limit']['intents_per_10_min'],
                '$uploadsPer10Min'  => $monitoring['rate_limit']['uploads_per_10_min'],
                '$activityPer10Min' => $monitoring['rate_limit']['activity_per_10_min'],
                '$uploadBaseUrl'    => $monitoring['upload_base_url'],
            ]));
        $container->setDefinition(MonitoringActivityBudget::class, (new Definition(MonitoringActivityBudget::class))
            ->setArguments(['$cache' => new Reference($api['rate_limit']['cache_pool'])]));
        if ($enabled) {
            // Since 1.26.0 (Beacon Q3): discarded spans of tracked time → MonitoringSpanDiscardedEvent.
            $container->setDefinition(MonitoringSpanDiscardListener::class, (new Definition(MonitoringSpanDiscardListener::class))
                ->setArguments(['$eventDispatcher' => new Reference('event_dispatcher'), '$clock' => $clockRef, '$logger' => $loggerRef, '$userClass' => '%nowo_time_track.user_class%'])
                ->addTag('kernel.event_listener', ['event' => TimeTrackEvents::IDLE_RESOLVED, 'method' => 'onIdleResolved'])
                ->addTag('kernel.event_listener', ['event' => TimeTrackEvents::TIMER_STOP, 'method' => 'onTimerStop'])
                // Since 2.5.0: a voided entry gives up its span too.
                ->addTag('kernel.event_listener', ['event' => TimeTrackEvents::TIME_ENTRY_VOIDED, 'method' => 'onTimeEntryVoided'])
                ->addTag('monolog.logger', ['channel' => 'time_track']));
        }
        $container->setDefinition(MonitoringContext::class, (new Definition(MonitoringContext::class))
            ->setArguments([
                '$policySource'     => $enabled ? new Reference((string) $policy) : null,
                '$acknowledgements' => $enabled ? new Reference(MonitoringAcknowledgementStoreInterface::class) : null,
                '$evidence'         => $enabled ? new Reference((string) $evidence) : null,
                '$logger'           => $loggerRef,
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        // Since 1.41.0 (D9): public guard of the host's team views (project aggregates unless billing evidence).
        $container->setDefinition(MonitoringTeamViewGuard::class, (new Definition(MonitoringTeamViewGuard::class))
            ->setArguments([
                '$policySource'    => $enabled ? new Reference((string) $policy) : null,
                '$eventDispatcher' => new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$clock'           => $clockRef,
                '$logger'          => $loggerRef,
                // Audit ZBB-M2: the worker's acknowledgement bounds what a third party may see.
                '$acknowledgements' => $enabled ? new Reference(MonitoringAcknowledgementStoreInterface::class) : null,
            ])
            ->setPublic(true)
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        $container->setDefinition(MonitoringGate::class, (new Definition(MonitoringGate::class))
            ->setArguments([
                '$timers'           => new Reference(ActiveTimerRepositoryInterface::class),
                '$entries'          => new Reference(TimeEntryRepositoryInterface::class),
                '$calendar'         => new Reference(WorkingCalendarProviderInterface::class),
                '$timezoneResolver' => new Reference(TimesheetTimezoneResolver::class),
                '$profileProvider'  => new Reference(ClientUserProfileProviderInterface::class),
                '$scopeProvider'    => new Reference(TimesheetScopeProviderInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                // Since 1.41.0 (D11): the spec 198 register, for the `on_break` refusal.
                '$workday' => is_string($workdayProvider) && $workdayProvider !== '' ? $this->portSlot($container, 'workday_provider', $workdayProvider) : null,
            ]));
        $container->getDefinition(TimeTrackMonitoringApiController::class)
            ->setArguments([
                '$guard'           => new Reference(ClientApiGuard::class),
                '$responseFactory' => new Reference(ClientResponseFactory::class),
                '$rateLimiter'     => new Reference(ClientApiRateLimiter::class),
                '$idempotency'     => new Reference(ClientIdempotencyStore::class),
                '$auditor'         => new Reference(ClientApiAuditor::class),
                '$context'         => new Reference(MonitoringContext::class),
                '$gate'            => new Reference(MonitoringGate::class),
                '$settings'        => new Reference(MonitoringSettings::class),
                '$budget'          => new Reference(MonitoringActivityBudget::class),
                '$signer'          => $enabled ? new Reference(MonitoringUploadSignerInterface::class) : null,
                '$intents'         => $enabled ? new Reference(MonitoringUploadIntentRepositoryInterface::class) : null,
                '$urlGenerator'    => $enabled ? new Reference('router', ContainerInterface::NULL_ON_INVALID_REFERENCE) : null,
                '$clock'           => $clockRef,
                '$logger'          => $loggerRef,
                '$userReferences'  => $enabled ? new Reference(UserReferenceResolverInterface::class) : null,
                '$entries'         => $enabled ? new Reference(TimeEntryRepositoryInterface::class) : null,
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']);
        $container->getDefinition(TimeTrackClientApiController::class)
            ->setArgument('$monitoring', new Reference(MonitoringContext::class));
        $container->getDefinition(PurgeExpiredClientTokensCommand::class)
            ->setArgument('$monitoringIntents', new Reference(MonitoringUploadIntentRepositoryInterface::class))
            ->setArgument('$clock', $clockRef)
            // Since 2.7.0 (audit ZFZ-L4): revoke the credentials of device tokens never fetched before the purge.
            ->setArgument('$deviceService', new Reference(DeviceAuthorizationService::class));
    }

    /**
     * Since 1.21 (Beacon D-20261111-12): the {@see TimeEntryBillableDefaultProviderInterface} port (default
     * {@see NullTimeEntryBillableDefaultProvider}; hosts override the alias), injected into the services that store new
     * live entries, and the audited {@see TimeEntryBillableService} (public, for host controllers).
     */
    private function registerBillable(ContainerBuilder $container): void
    {
        $container->setDefinition(NullTimeEntryBillableDefaultProvider::class, new Definition(NullTimeEntryBillableDefaultProvider::class));
        $container->setAlias(TimeEntryBillableDefaultProviderInterface::class, NullTimeEntryBillableDefaultProvider::class);
        $defaults = new Reference(TimeEntryBillableDefaultProviderInterface::class);
        foreach ([TimerService::class, ManualEntryService::class] as $serviceId) {
            if ($container->hasDefinition($serviceId)) {
                $container->getDefinition($serviceId)->setArgument('$billableDefaults', $defaults);
            }
        }
        if ($container->hasDefinition(ManualEntryService::class)) {
            $container->getDefinition(ManualEntryService::class)->setArgument('$accessGuard', new Reference(TeamAccessGuard::class));
        }
        // 1.37.0 (DDD-host checklist B1/B8): may this user see / change entry id X, by ids (public port).
        $container->setDefinition(TimeEntryAccess::class, (new Definition(TimeEntryAccess::class))
            ->setArguments([
                '$entries'   => new Reference(TimeEntryRepositoryInterface::class),
                '$guard'     => new Reference(TeamAccessGuard::class),
                '$userClass' => '%nowo_time_track.user_class%',
                '$logger'    => new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        $container->setAlias(TimeEntryAccessInterface::class, TimeEntryAccess::class)->setPublic(true);
        $container->setDefinition(TimeEntryBillableService::class, (new Definition(TimeEntryBillableService::class))
            ->setPublic(true)
            ->setArguments([
                '$entries'         => new Reference(TimeEntryRepositoryInterface::class),
                '$accessGuard'     => new Reference(TeamAccessGuard::class),
                '$periodLockGuard' => new Reference(PeriodLockGuard::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$eventDispatcher' => new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$clock'           => new Reference(ClockInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$logger'          => new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$entryAccess'     => new Reference(TimeEntryAccessInterface::class),
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
    }

    /**
     * Since 1.40.0 (Beacon): the id-based entry writes (public port {@see TimeEntryOperationsInterface}) on the bundle's
     * stores and entity manager. Since 1.40.1 the corrections' default allowed age (`manual_entries.max_age_days`) and the
     * accepted user classes of `ClientTokenRevoker::revokeSession()` (audit ZAN-2, ZAN-5).
     *
     * @param list<class-string> $acceptedUserClasses `accepted_user_classes`
     */
    private function registerEntryOperations(ContainerBuilder $container, Reference $emRef, array $acceptedUserClasses, mixed $correlationProvider = null): void
    {
        // Since 2.5.0: the correlation id of every entry revision (a configured service, else the host's binding of the
        // contract interface, else none).
        $correlationRef = is_string($correlationProvider) && $correlationProvider !== ''
            ? new Reference($correlationProvider)
            : new Reference(CorrelationIdProviderInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE);
        /** @var array{enabled: bool, max_age_days: int} $manual */
        $manual   = $container->getParameter('nowo_time_track.manual_entries');
        $voidable = (bool) $container->getParameter('nowo_time_track.imports.voidable');
        $container->setDefinition(TimeEntryOperations::class, (new Definition(TimeEntryOperations::class))
            ->setArguments([
                '$entries'         => new Reference(TimeEntryRepositoryInterface::class),
                '$timers'          => new Reference(ActiveTimerRepositoryInterface::class),
                '$manualEntries'   => new Reference(ManualEntryService::class),
                '$entityManager'   => $emRef,
                '$userClass'       => '%nowo_time_track.user_class%',
                '$userReferences'  => new Reference(UserReferenceResolverInterface::class),
                '$periodLockGuard' => new Reference(PeriodLockGuard::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$serviceAccounts' => new Reference(ServiceAccountPolicyInterface::class),
                '$eventDispatcher' => new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$clock'           => new Reference(ClockInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$logger'          => new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
                '$maxAgeDays'      => $manual['max_age_days'],
                '$revisions'       => new Reference(TimeEntryRevisionRepositoryInterface::class),
                '$correlation'     => $correlationRef,
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        $container->setAlias(TimeEntryOperationsInterface::class, TimeEntryOperations::class)->setPublic(true);
        // Since 2.5.0 (UXA-20): void / unvoid of live entries (public, for host controllers; the client API routes).
        $container->setDefinition(TimeEntryVoidService::class, (new Definition(TimeEntryVoidService::class))
            ->setPublic(true)
            ->setArguments([
                '$entries'         => new Reference(TimeEntryRepositoryInterface::class),
                '$timers'          => new Reference(ActiveTimerRepositoryInterface::class),
                '$revisions'       => new Reference(TimeEntryRevisionRepositoryInterface::class),
                '$accessGuard'     => new Reference(TeamAccessGuard::class),
                '$periodLockGuard' => new Reference(PeriodLockGuard::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$eventDispatcher' => new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$correlation'     => $correlationRef,
                '$serviceAccounts' => new Reference(ServiceAccountPolicyInterface::class),
                '$clock'           => new Reference(ClockInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$logger'          => new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
                '$importsVoidable' => $voidable,
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        // Since 2.9.0 (TT-VOID-IMPORTED): bulk void / unvoid of imported entries (public, for host controllers; the host
        // authorises the scope). Refuses every call while imports.voidable is off.
        $container->setDefinition(ImportedTimeEntryVoidService::class, (new Definition(ImportedTimeEntryVoidService::class))
            ->setPublic(true)
            ->setArguments([
                '$entries'         => new Reference(TimeEntryRepositoryInterface::class),
                '$revisions'       => new Reference(TimeEntryRevisionRepositoryInterface::class),
                '$secret'          => '%kernel.secret%',
                '$enabled'         => $voidable,
                '$periodLockGuard' => new Reference(PeriodLockGuard::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$eventDispatcher' => new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$correlation'     => $correlationRef,
                '$clock'           => new Reference(ClockInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$logger'          => new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        // Since 2.5.0: the history of an entry for whoever may see it (client API, web UI).
        $container->setDefinition(TimeEntryHistory::class, (new Definition(TimeEntryHistory::class))
            ->setPublic(true)
            ->setArguments([
                '$entries'         => new Reference(TimeEntryRepositoryInterface::class),
                '$revisions'       => new Reference(TimeEntryRevisionRepositoryInterface::class),
                '$accessGuard'     => new Reference(TeamAccessGuard::class),
                '$timesheetAccess' => new Reference(TimesheetAccessGuard::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]));
        $container->getDefinition(ClientTokenRevoker::class)->setArgument('$acceptedUserClasses', $acceptedUserClasses);
    }

    /**
     * Since 1.36.0 (Beacon spec 250): `entries.allow_without_task` (default false) on the services that write time.
     * Since 2.1.0 (Beacon spec 256): the subject providers (tagged for autoconfiguration, wired by
     * {@see TimeSubjectProvidersPass}), the activity type slot, the allocation checks and requirements, the public label
     * resolver and the optional built-in "tenant itself" provider.
     *
     * @param array<string, mixed> $config
     */
    private function registerEntriesWithoutTask(ContainerBuilder $container, array $config): void
    {
        /** @var array{allow_without_task: bool, require_allocation: bool, require_activity_type: bool, subjects: array{scope_subject: array{enabled: bool, type: string}, search: array{max_per_minute: int}}} $entries */
        $entries = $config['entries'];
        $container->setParameter('nowo_time_track.entries.allow_without_task', $entries['allow_without_task']);
        $container->setParameter('nowo_time_track.entries.require_allocation', $entries['require_allocation']);
        $container->setParameter('nowo_time_track.entries.require_activity_type', $entries['require_activity_type']);
        $container->setParameter('nowo_time_track.entries.subjects.search.max_per_minute', $entries['subjects']['search']['max_per_minute']);

        $container->registerForAutoconfiguration(TimeSubjectProviderInterface::class)->addTag(TimeSubjectProvidersPass::TAG);
        $loggerRef = new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE);
        $container->setDefinition(TimeSubjectRegistry::class, (new Definition(TimeSubjectRegistry::class))->setArguments([
            '$providers'  => new Definition(EmptySubjectProviders::class),
            '$allowsTask' => [],
            '$logger'     => $loggerRef,
        ])->addTag('monolog.logger', ['channel' => 'time_track']));
        $container->setDefinition(ActivityTypeCatalog::class, (new Definition(ActivityTypeCatalog::class))->setArguments([
            '$provider' => new Reference(TimeSubjectProvidersPass::ACTIVITY_TYPES_SLOT, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            '$logger'   => $loggerRef,
        ])->addTag('monolog.logger', ['channel' => 'time_track']));
        $container->setDefinition(AllocationGuard::class, (new Definition(AllocationGuard::class))->setArguments([
            '$subjects'            => new Reference(TimeSubjectRegistry::class),
            '$activityTypes'       => new Reference(ActivityTypeCatalog::class),
            '$requireAllocation'   => $entries['require_allocation'],
            '$requireActivityType' => $entries['require_activity_type'],
            '$allowWithoutTask'    => $entries['allow_without_task'],
        ]));
        $container->setDefinition(TimeSubjectLabelResolver::class, (new Definition(TimeSubjectLabelResolver::class, [new Reference(TimeSubjectRegistry::class)]))->setPublic(true));
        $container->setDefinition(AllocationLabeler::class, (new Definition(AllocationLabeler::class))->setArguments([
            '$labels'        => new Reference(TimeSubjectLabelResolver::class),
            '$activityTypes' => new Reference(ActivityTypeCatalog::class),
            '$translator'    => new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]));
        if ($entries['subjects']['scope_subject']['enabled']) {
            $container->setDefinition(ScopeTimeSubjectProvider::class, (new Definition(ScopeTimeSubjectProvider::class))->setArguments([
                '$scopes' => new Reference(TimesheetScopeProviderInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$type'   => $entries['subjects']['scope_subject']['type'],
                '$logger' => $loggerRef,
            ])->addTag(TimeSubjectProvidersPass::TAG, ['type' => $entries['subjects']['scope_subject']['type']]));
        }

        $container->getDefinition(TimerService::class)
            ->setArgument('$allowWithoutTask', $entries['allow_without_task'])
            ->setArgument('$allocationGuard', new Reference(AllocationGuard::class));
    }

    /**
     * Since 1.25.0 (Beacon spec 234): the {@see ServiceAccountPolicyInterface} port (default {@see NoServiceAccountPolicy};
     * `service_account_policy` or an alias override of the host), injected into the services that write live entries, and
     * the public {@see HostTimerApi} for the host's own controllers.
     */
    private function registerServiceAccounts(ContainerBuilder $container, mixed $policyId): void
    {
        $container->setDefinition(NoServiceAccountPolicy::class, new Definition(NoServiceAccountPolicy::class));
        $container->setAlias(ServiceAccountPolicyInterface::class, is_string($policyId) && $policyId !== '' ? $policyId : NoServiceAccountPolicy::class);
        $policy = new Reference(ServiceAccountPolicyInterface::class);
        foreach ([TimerService::class, ManualEntryService::class] as $serviceId) {
            if ($container->hasDefinition($serviceId)) {
                $container->getDefinition($serviceId)->setArgument('$serviceAccounts', $policy);
            }
        }
        $container->setDefinition(HostTimerApi::class, (new Definition(HostTimerApi::class))
            ->setPublic(true)
            ->setArgument('$timers', new Reference(TimerService::class))
            // Audit PA-1: the same access checker the client API asks (`client_api.task_access_checker`, or the 1.23 twin).
            ->setArgument('$taskAccess', new Reference(TaskAccessCheckerInterface::class)));
    }

    /**
     * Since 1.18: the {@see UserReferenceResolverInterface} port (default {@see DoctrineUserReferenceResolver}), injected
     * into every service that stores the security user in a `user` association. Hosts override the alias.
     *
     * @param list<class-string> $acceptedUserClasses Since 1.19: `accepted_user_classes` (JV-T3)
     */
    private function registerUserReferences(ContainerBuilder $container, string $userClass, Reference $emRef, array $acceptedUserClasses, string $userMapping = UserMapping::RELATION): void
    {
        $container->setDefinition(DoctrineUserReferenceResolver::class, (new Definition(DoctrineUserReferenceResolver::class))
            ->setAutowired(false)
            ->setArgument('$entityManager', $emRef)
            ->setArgument('$userClass', $userClass)
            ->setArgument('$acceptedUserClasses', $acceptedUserClasses)
            ->setArgument('$userMapping', $userMapping));
        $container->setAlias(UserReferenceResolverInterface::class, DoctrineUserReferenceResolver::class);

        $reference = new Reference(UserReferenceResolverInterface::class);
        foreach ([
            TimerService::class,
            ManualEntryService::class,
            ImportedTimeEntryWriter::class,
            TimesheetService::class,
            BalanceLedger::class,
            ClientAuthService::class,
            DeviceAuthorizationService::class,
            CalendarConnectionService::class,
            CalendarRuleService::class,
        ] as $serviceId) {
            if ($container->hasDefinition($serviceId)) {
                $container->getDefinition($serviceId)->setArgument('$userReferences', $reference);
            }
        }
    }

    /**
     * Since 1.11: the imported-entry writer, its repository alias and the retention policy (after the resource scan, so
     * these explicit definitions win).
     *
     * @param array<string, mixed> $config Processed configuration
     */
    private function registerImports(ContainerBuilder $container, array $config): void
    {
        /** @var array{max_entry_seconds: int, voidable: bool} $imports */
        $imports = $config['imports'];
        /** @var array{include_imported: bool, anonymise_on_user_delete: bool, former_person_listener: bool} $retention */
        $retention = $config['retention'];

        $container->setParameter('nowo_time_track.imports.max_entry_seconds', $imports['max_entry_seconds']);
        // Since 2.9.0 (TT-VOID-IMPORTED): imported entries may be voided (single and bulk) and removals keep voided ones.
        $container->setParameter('nowo_time_track.imports.voidable', $imports['voidable']);
        $container->setParameter('nowo_time_track.retention.include_imported', $retention['include_imported']);
        // Since 1.12 (FJ-L3) / 1.23.0: the framework-free store (REQ-ARCH-001 rule 3) follows TimeEntryRepositoryInterface
        // (host replacement or decorator), never the raw store.
        $container->setDefinition(ImportedTimeEntryStoreInterface::class, (new Definition(ImportedTimeEntryStoreInterface::class))
            ->setFactory([ImportedTimeEntryRepositoryResolver::class, 'resolveStore'])
            ->setArguments([new Reference(TimeEntryRepositoryInterface::class)]));
        $container->setDefinition(ImportedTimeEntryWriter::class, (new Definition(ImportedTimeEntryWriter::class))
            ->setArguments([
                '$repository'      => new Reference(TimeEntryRepositoryInterface::class),
                '$eventDispatcher' => new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$maxEntrySeconds' => $imports['max_entry_seconds'],
                '$logger'          => new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
                '$clock'           => new Reference(ClockInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$keepVoided'      => $imports['voidable'],
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        $container->setDefinition(TimeEntryRetentionPolicy::class, (new Definition(TimeEntryRetentionPolicy::class))
            ->setArgument('$includeImported', $retention['include_imported']));
        // Since 1.17 (Beacon spec 217 FR-008): the time of tasks moved to another board follows them; public, no route.
        $container->setDefinition(TaskTimeMover::class, (new Definition(TaskTimeMover::class))
            ->setPublic(true)
            ->setArguments([
                '$entries'         => new Reference(TimeEntryRepositoryInterface::class),
                '$timers'          => new Reference(ActiveTimerRepositoryInterface::class),
                '$periodLockGuard' => new Reference(PeriodLockGuard::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$eventDispatcher' => new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$logger'          => new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        if ($config['user_mapping'] === UserMapping::ID) {
            // Since 1.23.0: the bundle's host user rows (id mapping), through the bundle's entity manager.
            $container->setDefinition(HostUserRows::class, new Definition(HostUserRows::class, [$container->getDefinition(DoctrineOrmTimeEntryRepository::class)->getArgument('$entityManager')]));
        }
        // Since 1.15: release, anonymise and export of a person's entries; public for host erasers and offboarding.
        $container->setDefinition(FormerPersonTimeEntries::class, (new Definition(FormerPersonTimeEntries::class))
            ->setPublic(true)
            ->setArguments([
                '$repository'            => new Reference(TimeEntryRepositoryInterface::class),
                '$profiles'              => new Reference(ClientUserProfileProviderInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$clock'                 => new Reference(ClockInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$logger'                => new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
                '$timers'                => new Reference(TimerService::class),
                '$anonymiseOnUserDelete' => $retention['anonymise_on_user_delete'],
                '$hostUsers'             => $config['user_mapping'] === UserMapping::ID ? new Reference(HostUserRows::class) : null,
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        if (!$retention['former_person_listener']) {
            // Since 1.19 (REQ-ARCH-001): no listener on the host entity manager; the host calls FormerPersonTimeEntries.
            return;
        }
        $container->setDefinition(FormerPersonSnapshotListener::class, (new Definition(FormerPersonSnapshotListener::class))
            ->setArgument('$entries', new Reference(FormerPersonTimeEntries::class))
            ->setArgument('$userClass', $config['user_class'])
            ->setArgument('$timers', new Reference(TimerService::class))
            ->setArgument('$privateEntityManager', new Reference(TimeTrackEntityManager::class))
            ->addTag('doctrine.event_listener', ['event' => 'preRemove'])
            ->addTag('doctrine.event_listener', ['event' => 'onFlush'])
            // Since 1.16 (HA-L18): first, so a host's postFlush listener that flushes cannot cancel the settling.
            ->addTag('doctrine.event_listener', ['event' => 'postFlush', 'priority' => 1000])
            ->addTag('kernel.reset', ['method' => 'reset'])
            // Since 1.19 (REQ-RUNTIME-002): cleared by the bundle itself at each boundary, never by kernel.reset alone.
            ->addTag('kernel.event_listener', ['event' => 'kernel.terminate', 'method' => 'onBoundary', 'priority' => -1024])
            ->addTag('kernel.event_listener', ['event' => 'console.terminate', 'method' => 'onBoundary', 'priority' => -1024])
            ->addTag('kernel.event_listener', ['event' => 'Symfony\\Component\\Messenger\\Event\\WorkerMessageHandledEvent', 'method' => 'onBoundary', 'priority' => -1024])
            ->addTag('kernel.event_listener', ['event' => 'Symfony\\Component\\Messenger\\Event\\WorkerMessageFailedEvent', 'method' => 'onBoundary', 'priority' => -1024]));
    }

    /**
     * Since 1.13: timesheet stores (always mapped), the tenant scope provider, the period lock guard and its wiring
     * into every bundle write path (timer service, import writer, team access guard), the scope back-fill command.
     *
     * @param array<string, mixed> $config Processed configuration
     */
    private function registerTimesheets(ContainerBuilder $container, array $config, Reference $emRef, ?Reference $registryRef = null): void
    {
        /** @var array{enabled: bool, scope_mode: string, scope_provider: string|null, approver_provider: string|null, period: string, withdraw_reason: string, default_timezone: string, submit_requires_period_end: bool, auto_lock_after_days: int|null, allow_self_approval: bool, admin_roles_view: bool, reopen_roles: list<string>, approver_sees_notes: bool, audit_blocked_edits: bool, retention_years: int} $timesheets */
        $timesheets = $config['timesheets'];
        $enabled    = $timesheets['enabled'];
        $registryRef ??= new Reference('doctrine', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $container->setParameter('nowo_time_track.timesheets', $timesheets);
        $container->setParameter('nowo_time_track.timesheets.enabled', $enabled);
        // Since 2.5.0 (audit ZEL-TT-L1): the history page masks texts like the week grid.
        $container->getDefinition(TimeTrackManageController::class)->setArgument('$approverSeesNotes', $timesheets['approver_sees_notes']);

        $container->setDefinition(DoctrineOrmTimesheetRepository::class, (new Definition(DoctrineOrmTimesheetRepository::class))
            ->setArguments(['$entityManager' => $emRef, '$managerRegistry' => $registryRef, '$runner' => new Reference(TimeTrackTransactionRunner::class)]));
        $container->setAlias(TimesheetRepositoryInterface::class, DoctrineOrmTimesheetRepository::class);
        $container->setAlias(TimesheetRetentionRepositoryInterface::class, DoctrineOrmTimesheetRepository::class);
        $container->setDefinition(DoctrineOrmTimesheetEventRepository::class, (new Definition(DoctrineOrmTimesheetEventRepository::class))
            ->setArguments(['$entityManager' => $emRef]));
        $container->setAlias(TimesheetEventRepositoryInterface::class, DoctrineOrmTimesheetEventRepository::class);
        // Since 2.5.0: the append-only revisions of entries (corrections, voids, unvoids).
        $container->setDefinition(DoctrineOrmTimeEntryRevisionRepository::class, (new Definition(DoctrineOrmTimeEntryRevisionRepository::class))
            ->setArguments(['$entityManager' => $emRef]));
        $container->setAlias(TimeEntryRevisionRepositoryInterface::class, DoctrineOrmTimeEntryRevisionRepository::class);
        $container->setDefinition(DoctrineOrmBalanceLedgerRepository::class, (new Definition(DoctrineOrmBalanceLedgerRepository::class))
            ->setArguments(['$entityManager' => $emRef, '$managerRegistry' => $registryRef]));
        $container->setAlias(BalanceLedgerRepositoryInterface::class, DoctrineOrmBalanceLedgerRepository::class);

        /** @var array{enabled: bool} $workingTime */
        $workingTime = $config['working_time'];
        /** @var array{enabled: bool} $calendar */
        $calendar = $config['calendar'];
        // Since 1.14: calendar connections live in a tenant scope too ('' without a scope provider).
        if ($enabled || $workingTime['enabled'] || $calendar['enabled']) {
            // Working time without timesheets and without a scope provider: one scope '' (like scope_mode single).
            $providerId = $timesheets['scope_provider'];
            if ($timesheets['scope_mode'] === 'single' || !is_string($providerId) || $providerId === '') {
                $container->setDefinition(SingleScopeProvider::class, new Definition(SingleScopeProvider::class));
                $container->setAlias(TimesheetScopeProviderInterface::class, SingleScopeProvider::class);
            } else {
                $container->setAlias(TimesheetScopeProviderInterface::class, $providerId);
                // Since 2.11.0 (TT-CLAIM-RESCOPE): a claim re-scopes a person's entry from the claim's (host import)
                // scope to the provider's key for the claimant. Never in scope_mode single nor without a provider.
                /** @var array{claim_rescope: bool} $imports */
                $imports = $config['imports'];
                $container->getDefinition(ImportedTimeEntryWriter::class)->setArgument('$rescopeClaimedPeople', $imports['claim_rescope']);
            }
        }
        $scopeRef = new Reference(TimesheetScopeProviderInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE);

        $container->setDefinition(PeriodLockGuard::class, (new Definition(PeriodLockGuard::class))
            ->setPublic(true)
            ->setArguments([
                '$timesheets'      => new Reference(TimesheetRepositoryInterface::class),
                '$enabled'         => $enabled,
                '$eventDispatcher' => new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                // Since 2.8.0 (TT-6): the scope policy's TimesheetScopeActivityInterface, for ownerless entries.
                '$scopeProvider' => $scopeRef,
            ]));
        $guardRef = new Reference(PeriodLockGuard::class);

        $container->getDefinition(TimerService::class)
            ->setArgument('$periodLockGuard', $guardRef)
            ->setArgument('$scopeProvider', $scopeRef);
        $container->getDefinition(ImportedTimeEntryWriter::class)
            ->setArgument('$periodLockGuard', $guardRef)
            ->setArgument('$scopeProvider', $scopeRef);
        $container->getDefinition(TeamAccessGuard::class)
            ->setArgument('$periodLockGuard', $guardRef)
            // Since 1.36.0: the actor's tenant scopes for entries without a task.
            ->setArgument('$scopeProvider', $scopeRef);
        $container->getDefinition(BackfillEntryScopeCommand::class)
            ->setArgument('$scopeProvider', $scopeRef)
            ->setArgument('$lockGuard', $guardRef);

        $this->registerWorkingTime($container, $config, $scopeRef, $guardRef);
        $this->registerTimesheetWorkflow($container, $config, $scopeRef);
        $this->registerCalendar($container, $config, $emRef, $scopeRef, $registryRef);
    }

    /**
     * Since 1.14: calendar suggestions (contract §6) — the store (always mapped), the settings, the host resolver and
     * credential provider, the Google / Microsoft adapters (only with an HTTP client), the matcher, the sync, connection
     * and rule services and the sync command.
     *
     * @param array<string, mixed> $config Processed configuration
     */
    private function registerCalendar(ContainerBuilder $container, array $config, Reference $emRef, Reference $scopeRef, ?Reference $registryRef = null): void
    {
        /** @var array{enabled: bool, credential_provider: string|null, task_key_resolver: string|null, providers: list<string>, modes: list<string>, lookback_days: int, suggestion_ttl_days: int, sync_interval_minutes: int, max_event_seconds: int, max_rules_per_user: int, max_pages: int} $calendar */
        $calendar    = $config['calendar'];
        $enabled     = $calendar['enabled'];
        $clockRef    = new Reference(ClockInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $loggerRef   = new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $dispatchRef = new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        // Since 1.19: the OAuth apps (secrets) stay out of the parameter bag.
        $container->setParameter('nowo_time_track.calendar', array_diff_key($calendar, ['oauth' => true]));
        $container->setParameter('nowo_time_track.calendar.enabled', $enabled);

        $container->setDefinition(DoctrineOrmCalendarRepository::class, (new Definition(DoctrineOrmCalendarRepository::class))
            ->setArguments(['$entityManager' => $emRef, '$managerRegistry' => $registryRef ?? new Reference('doctrine', ContainerInterface::NULL_ON_INVALID_REFERENCE), '$runner' => new Reference(TimeTrackTransactionRunner::class)]));
        foreach ([CalendarConnectionRepositoryInterface::class, CalendarSuggestionRepositoryInterface::class, CalendarRuleRepositoryInterface::class] as $interface) {
            $container->setAlias($interface, DoctrineOrmCalendarRepository::class);
        }
        $container->setDefinition(CalendarSettings::class, (new Definition(CalendarSettings::class))
            ->setArguments([
                '$enabled'             => $enabled,
                '$providers'           => $calendar['providers'],
                '$modes'               => $calendar['modes'],
                '$lookbackDays'        => $calendar['lookback_days'],
                '$suggestionTtlDays'   => $calendar['suggestion_ttl_days'],
                '$syncIntervalMinutes' => $calendar['sync_interval_minutes'],
                '$maxEventSeconds'     => $calendar['max_event_seconds'],
                '$maxRulesPerUser'     => $calendar['max_rules_per_user'],
            ]));
        $resolverId   = $calendar['task_key_resolver'];
        $credentialId = $calendar['credential_provider'];
        $resolverRef  = null;
        $credentials  = $enabled && is_string($credentialId) && $credentialId !== '' ? $this->portSlot($container, 'credential_provider', $credentialId) : null;
        if ($enabled && is_string($resolverId) && $resolverId !== '') {
            // Since 1.23.0 the services reference the alias (the slot TimeTrackPortsPass points at a twin's gate).
            $container->setAlias(TaskKeyResolverInterface::class, $resolverId);
            $resolverRef = new Reference(TaskKeyResolverInterface::class);
        }
        $container->setDefinition(CalendarRefHasher::class, (new Definition(CalendarRefHasher::class))
            ->setArguments(['$secret' => '%kernel.secret%']));
        $container->setDefinition(CalendarWorkingHours::class, (new Definition(CalendarWorkingHours::class))
            ->setArguments(['$profileProvider' => new Reference(ClientUserProfileProviderInterface::class), '$logger' => $loggerRef])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        $matcher = null;
        if ($resolverRef instanceof Reference) {
            $container->setDefinition(CalendarEventMatcher::class, (new Definition(CalendarEventMatcher::class))
                ->setArguments([
                    '$resolver'   => $resolverRef,
                    '$taskAccess' => new Reference(TaskAccessCheckerInterface::class),
                    '$hasher'     => new Reference(CalendarRefHasher::class),
                    '$settings'   => new Reference(CalendarSettings::class),
                ]));
            $matcher = new Reference(CalendarEventMatcher::class);
        }
        $this->registerCalendarReaders($container, $calendar, $clockRef, $loggerRef);
        $sources = [];
        // The adapters need symfony/http-client (a `suggest`): without the framework `http_client` a sync fails with
        // the code `no_http_client`.
        if ($enabled && $credentials instanceof Reference) {
            $sources = [new Reference(GoogleCalendarEventSource::class), new Reference(MicrosoftCalendarEventSource::class)];
        }
        $container->setDefinition(CalendarConnectionService::class, (new Definition(CalendarConnectionService::class))
            ->setPublic(true)
            ->setArguments([
                '$connections'     => new Reference(CalendarConnectionRepositoryInterface::class),
                '$settings'        => new Reference(CalendarSettings::class),
                '$scopeProvider'   => $resolverRef instanceof Reference ? $scopeRef : null,
                '$credentials'     => $credentials,
                '$eventDispatcher' => $dispatchRef,
                '$clock'           => $clockRef,
                '$logger'          => new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        $container->setDefinition(CalendarRuleService::class, (new Definition(CalendarRuleService::class))
            ->setPublic(true)
            ->setArguments([
                '$rules'       => new Reference(CalendarRuleRepositoryInterface::class),
                '$connections' => new Reference(CalendarConnectionService::class),
                '$taskAccess'  => new Reference(TaskAccessCheckerInterface::class),
                '$settings'    => new Reference(CalendarSettings::class),
                '$clock'       => $clockRef,
            ]));
        $container->setDefinition(CalendarSyncService::class, (new Definition(CalendarSyncService::class))
            ->setPublic(true)
            ->setArguments([
                '$connections'     => new Reference(CalendarConnectionRepositoryInterface::class),
                '$suggestions'     => new Reference(CalendarSuggestionRepositoryInterface::class),
                '$rules'           => new Reference(CalendarRuleRepositoryInterface::class),
                '$settings'        => new Reference(CalendarSettings::class),
                '$workingHours'    => new Reference(CalendarWorkingHours::class),
                '$matcher'         => $matcher,
                '$sources'         => new IteratorArgument($sources),
                '$credentials'     => $credentials,
                '$eventDispatcher' => $dispatchRef,
                '$clock'           => $clockRef,
                '$logger'          => $loggerRef,
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        // Since 1.14 (contract §12.4): personal-data export of the calendar tables.
        $container->setDefinition(CalendarPersonalDataExporter::class, (new Definition(CalendarPersonalDataExporter::class))
            ->setPublic(true)
            ->setArguments([
                '$connections' => new Reference(CalendarConnectionRepositoryInterface::class),
                '$rules'       => new Reference(CalendarRuleRepositoryInterface::class),
                '$suggestions' => new Reference(CalendarSuggestionRepositoryInterface::class),
            ]));
        $container->setDefinition(CalendarSyncCommand::class, (new Definition(CalendarSyncCommand::class))
            ->setArguments(['$sync' => new Reference(CalendarSyncService::class)])
            ->addTag('console.command'));

        // Since 1.14: entries without a timer (POST entries, accepted suggestions) and the calendar client API.
        /** @var array{enabled: bool, max_age_days: int} $manual */
        $manual = $config['manual_entries'];
        $container->setParameter('nowo_time_track.manual_entries', $manual);
        $container->setDefinition(ManualEntryService::class, (new Definition(ManualEntryService::class))
            ->setPublic(true)
            ->setArguments([
                '$timerService'    => new Reference(TimerService::class),
                '$entries'         => new Reference(TimeEntryRepositoryInterface::class),
                '$timers'          => new Reference(ActiveTimerRepositoryInterface::class),
                '$taskAccess'      => new Reference(TaskAccessCheckerInterface::class),
                '$eventDispatcher' => $dispatchRef,
                '$enabled'         => $manual['enabled'],
                '$maxAgeDays'      => $manual['max_age_days'],
                '$periodLockGuard' => new Reference(PeriodLockGuard::class),
                '$scopeProvider'   => $scopeRef,
                '$clock'           => $clockRef,
                '$logger'          => $loggerRef,
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        $container->setDefinition(CalendarSuggestionService::class, (new Definition(CalendarSuggestionService::class))
            ->setPublic(true)
            ->setArguments([
                '$suggestions'     => new Reference(CalendarSuggestionRepositoryInterface::class),
                '$entries'         => new Reference(ManualEntryService::class),
                '$taskAccess'      => new Reference(TaskAccessCheckerInterface::class),
                '$settings'        => new Reference(CalendarSettings::class),
                '$resolver'        => $resolverRef,
                '$eventDispatcher' => $dispatchRef,
                '$logger'          => $loggerRef,
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        $container->getDefinition(TimeTrackCalendarApiController::class)
            ->setArgument('$clock', $clockRef);
        $container->getDefinition(TimeTrackClientApiController::class)
            ->setArgument('$calendar', new Reference(CalendarConnectionService::class))
            ->setArgument('$manualEntries', new Reference(ManualEntryService::class));

        $this->registerMeetings($container, $config, $clockRef, $loggerRef);
    }

    /**
     * Since 1.19 (Beacon request 2026-11-09): the calendar readers ({@see CalendarReaderInterface}) and the OAuth helpers
     * ({@see CalendarOAuthClientInterface}), registered whether or not calendar suggestions are on, so a host meeting
     * sync can inject them. Since 1.20 also {@see CalendarOAuthClients} (provider discovery) and the runtime app provider
     * (`calendar.oauth.app_provider`). They need symfony/http-client (a `suggest`); without it they fail with `no_http_client`.
     *
     * @param array<string, mixed> $calendar Processed `calendar` configuration
     */
    private function registerCalendarReaders(ContainerBuilder $container, array $calendar, Reference $clockRef, Reference $loggerRef): void
    {
        /** @var array{max_pages: int, microsoft_scope: string, microsoft_extra_scopes: list<string>, http_client: string, oauth: array{app_provider: string|null, google: array{client_id: string, client_secret: string}, microsoft: array{client_id: string, client_secret: string, tenant: string}}} $calendar */
        // Since 1.20 (audit ML-L1): `calendar.http_client`; the framework client is optional (null without
        // symfony/http-client), a host's own client id must exist.
        $httpRef = $calendar['http_client'] === 'http_client'
            ? new Reference('http_client', ContainerInterface::NULL_ON_INVALID_REFERENCE)
            : new Reference($calendar['http_client']);
        $container->setDefinition(CalendarHttpClient::class, (new Definition(CalendarHttpClient::class))
            ->setArguments(['$httpClient' => $httpRef, '$clock' => $clockRef]));
        $container->setDefinition(GoogleCalendarEventSource::class, (new Definition(GoogleCalendarEventSource::class))
            ->setArguments(['$http' => new Reference(CalendarHttpClient::class), '$maxPages' => $calendar['max_pages']]));
        $container->setDefinition(MicrosoftCalendarEventSource::class, (new Definition(MicrosoftCalendarEventSource::class))
            ->setArguments(['$http' => new Reference(CalendarHttpClient::class), '$maxPages' => $calendar['max_pages'], '$scope' => $calendar['microsoft_scope']]));
        $container->setDefinition(CalendarTokenEndpoint::class, (new Definition(CalendarTokenEndpoint::class))
            ->setArguments(['$httpClient' => $httpRef, '$clock' => $clockRef]));
        // Since 1.20: with an app provider the apps are read at runtime on every call; the static secrets are then not
        // compiled into the container at all.
        $appProvider = $calendar['oauth']['app_provider'];
        $appRef      = is_string($appProvider) ? new Reference($appProvider) : null;
        $google      = $calendar['oauth']['google'];
        $container->setDefinition(GoogleCalendarOAuthClient::class, (new Definition(GoogleCalendarOAuthClient::class))
            ->setArguments([
                '$endpoint'     => new Reference(CalendarTokenEndpoint::class),
                '$clientId'     => $appRef instanceof Reference ? '' : $google['client_id'],
                '$clientSecret' => $appRef instanceof Reference ? '' : $google['client_secret'],
                '$appProvider'  => $appRef,
                '$logger'       => $loggerRef,
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        $microsoft = $calendar['oauth']['microsoft'];
        $container->setDefinition(MicrosoftCalendarOAuthClient::class, (new Definition(MicrosoftCalendarOAuthClient::class))
            ->setArguments([
                '$endpoint'     => new Reference(CalendarTokenEndpoint::class),
                '$clientId'     => $appRef instanceof Reference ? '' : $microsoft['client_id'],
                '$clientSecret' => $appRef instanceof Reference ? '' : $microsoft['client_secret'],
                '$tenant'       => $microsoft['tenant'],
                '$scope'        => $calendar['microsoft_scope'],
                '$appProvider'  => $appRef,
                '$extraScopes'  => $calendar['microsoft_extra_scopes'],
                '$logger'       => $loggerRef,
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        $container->setDefinition(CalendarOAuthClients::class, (new Definition(CalendarOAuthClients::class))
            ->setArguments([
                '$google'    => new Reference(GoogleCalendarOAuthClient::class),
                '$microsoft' => new Reference(MicrosoftCalendarOAuthClient::class),
            ]));
    }

    /**
     * Since 1.14 (contract §22): the meetings API — settings, link detector, query parser, responder, the `GET me`
     * context and the controller. The host provider is required when enabled (checked by the configuration).
     *
     * @param array<string, mixed> $config Processed configuration
     */
    private function registerMeetings(ContainerBuilder $container, array $config, Reference $clockRef, Reference $loggerRef): void
    {
        /** @var array{enabled: bool, provider: string|null, max_range_days: int, max_past_days: int, default_limit: int, refresh_after_seconds: int, rate_limit: array{per_hour: int, per_minute: int}, jitsi_hosts: list<string>, links_calendars_route: string|null} $meetings */
        $meetings = $config['meetings'];
        $provider = $meetings['provider'];
        $container->setParameter('nowo_time_track.meetings', $meetings);
        $container->setDefinition(MeetingSettings::class, (new Definition(MeetingSettings::class))
            ->setArguments([
                '$enabled'             => $meetings['enabled'],
                '$maxRangeDays'        => $meetings['max_range_days'],
                '$maxPastDays'         => $meetings['max_past_days'],
                '$defaultLimit'        => $meetings['default_limit'],
                '$refreshAfterSeconds' => $meetings['refresh_after_seconds'],
                '$perHour'             => $meetings['rate_limit']['per_hour'],
                '$perMinute'           => $meetings['rate_limit']['per_minute'],
                '$calendarsRoute'      => $meetings['links_calendars_route'],
            ]));
        $container->setDefinition(MeetingLinkDetector::class, (new Definition(MeetingLinkDetector::class))
            ->setArguments(['$jitsiHosts' => $meetings['jitsi_hosts']]));
        $container->setDefinition(MeetingQueryParser::class, (new Definition(MeetingQueryParser::class))
            ->setArguments(['$settings' => new Reference(MeetingSettings::class)]));
        $container->setDefinition(MeetingResponder::class, (new Definition(MeetingResponder::class))
            ->setArguments(['$links' => new Reference(MeetingLinkDetector::class), '$taskAccess' => new Reference(TaskAccessCheckerInterface::class)]));
        $container->setDefinition(MeetingContext::class, (new Definition(MeetingContext::class))
            ->setArguments([
                '$settings'     => new Reference(MeetingSettings::class),
                '$provider'     => $meetings['enabled'] && is_string($provider) && $provider !== '' ? $this->portSlot($container, 'meeting_provider', $provider) : null,
                '$urlGenerator' => new Reference('router', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$logger'       => $loggerRef,
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        $container->getDefinition(TimeTrackMeetingsApiController::class)
            ->setArguments([
                '$guard'           => new Reference(ClientApiGuard::class),
                '$responseFactory' => new Reference(ClientResponseFactory::class),
                '$rateLimiter'     => new Reference(ClientApiRateLimiter::class),
                '$profileProvider' => new Reference(ClientUserProfileProviderInterface::class),
                '$context'         => new Reference(MeetingContext::class),
                '$parser'          => new Reference(MeetingQueryParser::class),
                '$responder'       => new Reference(MeetingResponder::class),
                '$settings'        => new Reference(MeetingSettings::class),
                '$clock'           => $clockRef,
                '$logger'          => $loggerRef,
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']);
        $container->getDefinition(TimeTrackClientApiController::class)
            ->setArgument('$meetings', new Reference(MeetingContext::class));
    }

    /**
     * Since 1.13: audit trail, snapshot builder, the timesheet state machine, the chain verifier and the commands.
     *
     * @param array<string, mixed> $config Processed configuration
     */
    private function registerTimesheetWorkflow(ContainerBuilder $container, array $config, Reference $scopeRef): void
    {
        /** @var array{enabled: bool, period: string, withdraw_reason: string, submit_requires_period_end: bool, auto_lock_after_days: int|null, audit_blocked_edits: bool, retention_years: int, approver_sees_notes: bool} $timesheets */
        $timesheets = $config['timesheets'];
        /** @var array{enabled: bool, overtime: array{ratify_on_approval: bool}} $workingTime */
        $workingTime = $config['working_time'];
        $clockRef    = new Reference(ClockInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $loggerRef   = new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE);

        $container->setDefinition(TimesheetAuditTrail::class, (new Definition(TimesheetAuditTrail::class))
            ->setArguments([
                '$events'     => new Reference(TimesheetEventRepositoryInterface::class),
                '$timesheets' => new Reference(TimesheetRepositoryInterface::class),
                '$clock'      => $clockRef,
            ]));
        if ($timesheets['audit_blocked_edits']) {
            $container->getDefinition(PeriodLockGuard::class)->setArgument('$blockedEditRecorder', new Reference(TimesheetAuditTrail::class));
        }
        $container->setDefinition(TimesheetSnapshotBuilder::class, (new Definition(TimesheetSnapshotBuilder::class))
            ->setArguments([
                '$entries' => new Reference(TimeEntryRepositoryInterface::class),
                '$balance' => new Reference(WorkingTimeBalanceService::class),
            ]));
        $container->setDefinition(TimesheetService::class, (new Definition(TimesheetService::class))
            ->setPublic(true)
            ->setArguments([
                '$timesheets'              => new Reference(TimesheetRepositoryInterface::class),
                '$events'                  => new Reference(TimesheetEventRepositoryInterface::class),
                '$auditTrail'              => new Reference(TimesheetAuditTrail::class),
                '$accessGuard'             => new Reference(TimesheetAccessGuard::class),
                '$snapshots'               => new Reference(TimesheetSnapshotBuilder::class),
                '$timezoneResolver'        => new Reference(TimesheetTimezoneResolver::class),
                '$activeTimers'            => new Reference(ActiveTimerRepositoryInterface::class),
                '$ledger'                  => $workingTime['enabled'] ? new Reference(BalanceLedger::class) : null,
                '$eventDispatcher'         => new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$clock'                   => $clockRef,
                '$enabled'                 => $timesheets['enabled'],
                '$periodKind'              => TimesheetPeriodKind::from($timesheets['period']),
                '$submitRequiresPeriodEnd' => $timesheets['submit_requires_period_end'],
                '$ratifyOnApproval'        => $workingTime['overtime']['ratify_on_approval'],
                '$logger'                  => $loggerRef,
                '$scopeProvider'           => $scopeRef,
                '$entries'                 => new Reference(TimeEntryRepositoryInterface::class),
                // Since 2.8.0 (TT-2).
                '$withdrawReason' => $timesheets['withdraw_reason'],
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        $container->setDefinition(AuditChainVerifier::class, (new Definition(AuditChainVerifier::class))
            ->setArguments([
                '$timesheets' => new Reference(TimesheetRepositoryInterface::class),
                '$retention'  => new Reference(TimesheetRetentionRepositoryInterface::class),
                '$events'     => new Reference(TimesheetEventRepositoryInterface::class),
                '$ledger'     => new Reference(BalanceLedgerRepositoryInterface::class),
            ]));
        // Since the GB fixes: personal-data export of the working-time tables (contract §12.4).
        $container->setDefinition(TimesheetPersonalDataExporter::class, (new Definition(TimesheetPersonalDataExporter::class))
            ->setPublic(true)
            ->setArguments([
                '$timesheets' => new Reference(TimesheetRepositoryInterface::class),
                '$retention'  => new Reference(TimesheetRetentionRepositoryInterface::class),
                '$events'     => new Reference(TimesheetEventRepositoryInterface::class),
                '$ledger'     => new Reference(BalanceLedgerRepositoryInterface::class),
            ]));
        $container->getDefinition(TimesheetsAutoLockCommand::class)
            ->setArgument('$afterDays', $timesheets['auto_lock_after_days'])
            ->setArgument('$clock', $clockRef)
            ->setArgument('$logger', $loggerRef);
        // Since 1.13: client API working-time routes.
        /** @var array{workday_provider: string|null, links_working_time_route: string|null, leave_provider: string|null, links_leave_route: string|null, balance_provider: string|null, rate_limit: array{cache_pool: string}} $api */
        $api     = $config['client_api'];
        $workday = $api['workday_provider'];
        $leave   = $api['leave_provider'];
        $balance = $api['balance_provider'];
        $container->setDefinition(ClientIdempotencyStore::class, (new Definition(ClientIdempotencyStore::class))
            ->setArguments(['$cache' => new Reference($api['rate_limit']['cache_pool'])]));
        $container->setDefinition(ClientWorkingTimeContext::class, (new Definition(ClientWorkingTimeContext::class))
            ->setArguments([
                '$timesheets'       => new Reference(TimesheetService::class),
                '$balance'          => new Reference(WorkingTimeBalanceService::class),
                '$accessGuard'      => new Reference(TimesheetAccessGuard::class),
                '$lockGuard'        => new Reference(PeriodLockGuard::class),
                '$workdayProvider'  => is_string($workday) && $workday !== '' ? $this->portSlot($container, 'workday_provider', $workday) : null,
                '$timerService'     => new Reference(TimerService::class),
                '$translator'       => new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$profileProvider'  => new Reference(ClientUserProfileProviderInterface::class),
                '$urlGenerator'     => new Reference('router', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$workingTimeRoute' => $api['links_working_time_route'],
                // Since 1.22 (spec 204 FR-029).
                '$leaveProvider' => is_string($leave) && $leave !== '' ? new Reference($leave) : null,
                '$leaveRoute'    => $api['links_leave_route'],
                '$logger'        => $loggerRef,
                // Since 2.8.0 (TT-3, TT-4): the request's context, the scope policy's context map, the host balance.
                '$contexts'      => new Reference(ClientContextResolver::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$scopeProvider' => $scopeRef,
                '$balanceSource' => is_string($balance) && $balance !== '' ? new Reference($balance) : null,
            ]));
        $container->getDefinition(TimeTrackWorkingTimeApiController::class)
            ->setArgument('$clock', $clockRef);
        $container->getDefinition(TimeTrackClientApiController::class)
            ->setArgument('$workingTime', new Reference(ClientWorkingTimeContext::class));
        $container->getDefinition(ClientTaskPresenter::class)
            ->setArgument('$effort', new Reference(TimeEntryRepositoryInterface::class))
            ->setArgument('$effortAccess', new Reference(TeamAccessGuard::class));

        // Since 1.13: the web side of the components (contract §16a).
        $container->setDefinition(TimesheetFormHandler::class, (new Definition(TimesheetFormHandler::class))
            ->setPublic(true)
            ->setArguments([
                '$forms'      => new Reference('form.factory'),
                '$timesheets' => new Reference(TimesheetService::class),
                '$ledger'     => $workingTime['enabled'] ? new Reference(BalanceLedger::class) : null,
                // GB-L2: the handler checks the CSRF token itself (fails closed without a token manager).
                '$csrfTokens' => new Reference('security.csrf.token_manager', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]));
        $container->setDefinition(TimesheetViewBuilder::class, (new Definition(TimesheetViewBuilder::class))
            ->setPublic(true)
            ->setArguments([
                '$timesheets'        => new Reference(TimesheetService::class),
                '$forms'             => new Reference(TimesheetFormHandler::class),
                '$taskAccess'        => new Reference(TaskAccessCheckerInterface::class),
                '$approverSeesNotes' => $timesheets['approver_sees_notes'],
                '$timerService'      => new Reference(TimerService::class),
            ]));
        // Since 1.39.0: the host pages behind the components' dialog URLs (dialogs load their form on demand).
        $container->setDefinition(TimesheetDialogResponder::class, (new Definition(TimesheetDialogResponder::class))
            ->setPublic(true)
            ->setArguments([
                '$forms'      => new Reference(TimesheetFormHandler::class),
                '$twig'       => new Reference('twig', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$translator' => new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$dialogs'    => new Reference(RemoteDialogResponder::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]));

        $container->getDefinition(TimesheetsPurgeCommand::class)
            ->setArgument('$retentionYears', $timesheets['retention_years'])
            ->setArgument('$clock', $clockRef)
            ->setArgument('$logger', $loggerRef);
    }

    /**
     * Since 1.13: working calendar, worked-time source, overtime policy (host services or the defaults), the zone
     * resolver, the balance service, the timesheet access guard and the balance ledger.
     *
     * @param array<string, mixed> $config Processed configuration
     */
    private function registerWorkingTime(ContainerBuilder $container, array $config, Reference $scopeRef, Reference $guardRef): void
    {
        /** @var array{enabled: bool, calendar_provider: string|null, worked_time_source: string|null, overtime_policy: string|null, balance: array{start_date: string|null}, overtime: array{daily_mode: string, ordinary_max_seconds: int, weekly_mode: string, weekly_max_seconds: int, annual_cap_seconds: int, ratify_on_approval: bool}} $workingTime */
        $workingTime = $config['working_time'];
        /** @var array{approver_provider: string|null, default_timezone: string, admin_roles_view: bool, reopen_roles: list<string>} $timesheets */
        $timesheets = $config['timesheets'];
        /** @var array{admin_roles: list<string>} $security */
        $security  = $config['security'];
        $loggerRef = new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $container->setParameter('nowo_time_track.working_time', $workingTime);
        $container->setParameter('nowo_time_track.working_time.enabled', $workingTime['enabled']);

        $container->setDefinition(TimesheetTimezoneResolver::class, (new Definition(TimesheetTimezoneResolver::class))
            ->setArguments([
                '$scopeProvider'   => $scopeRef,
                '$profileProvider' => new Reference(ClientUserProfileProviderInterface::class),
                '$defaultTimezone' => $timesheets['default_timezone'],
            ]));
        $container->setDefinition(DerivedWorkingCalendar::class, (new Definition(DerivedWorkingCalendar::class))
            ->setArguments(['$profileProvider' => new Reference(ClientUserProfileProviderInterface::class), '$logger' => $loggerRef])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        $container->setDefinition(TaskTimeWorkedTimeSource::class, (new Definition(TaskTimeWorkedTimeSource::class))
            ->setArguments(['$entries' => new Reference(TimeEntryRepositoryInterface::class), '$timezoneResolver' => new Reference(TimesheetTimezoneResolver::class)]));
        $overtime = $workingTime['overtime'];
        $container->setDefinition(ConfigOvertimePolicy::class, (new Definition(ConfigOvertimePolicy::class))
            ->setArguments([
                '$dailyMode'          => $overtime['daily_mode'],
                '$ordinaryMaxSeconds' => $overtime['ordinary_max_seconds'],
                '$weeklyMode'         => $overtime['weekly_mode'],
                '$weeklyMaxSeconds'   => $overtime['weekly_max_seconds'],
                '$annualCapSeconds'   => $overtime['annual_cap_seconds'],
            ]));
        foreach ([
            WorkingCalendarProviderInterface::class => [$workingTime['calendar_provider'], DerivedWorkingCalendar::class],
            WorkedTimeSourceInterface::class        => [$workingTime['worked_time_source'], TaskTimeWorkedTimeSource::class],
            OvertimePolicyInterface::class          => [$workingTime['overtime_policy'], ConfigOvertimePolicy::class],
        ] as $interface => [$serviceId, $default]) {
            $container->setAlias($interface, is_string($serviceId) && $serviceId !== '' ? $serviceId : $default);
        }

        $clockRef = new Reference(ClockInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $container->setDefinition(WorkingTimeBalanceService::class, (new Definition(WorkingTimeBalanceService::class))
            ->setPublic(true)
            ->setArguments([
                '$calendar'         => new Reference(WorkingCalendarProviderInterface::class),
                '$workedSource'     => new Reference(WorkedTimeSourceInterface::class),
                '$policy'           => new Reference(OvertimePolicyInterface::class),
                '$ledger'           => new Reference(BalanceLedgerRepositoryInterface::class),
                '$timesheets'       => new Reference(TimesheetRepositoryInterface::class),
                '$timezoneResolver' => new Reference(TimesheetTimezoneResolver::class),
                '$clock'            => $clockRef,
                '$balanceStartDate' => $workingTime['balance']['start_date'],
                '$enabled'          => $workingTime['enabled'],
                '$logger'           => $loggerRef,
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));

        $approverId = $timesheets['approver_provider'];
        $container->setDefinition(TimesheetAccessGuard::class, (new Definition(TimesheetAccessGuard::class))
            ->setPublic(true)
            ->setArguments([
                '$scopeProvider'    => new Reference(TimesheetScopeProviderInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$approverProvider' => is_string($approverId) && $approverId !== '' ? $this->portSlot($container, 'approver_provider', $approverId) : null,
                '$eventDispatcher'  => new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$adminRoles'       => $security['admin_roles'],
                '$adminRolesView'   => $timesheets['admin_roles_view'],
                '$reopenRoles'      => $timesheets['reopen_roles'],
                '$managerRegistry'  => new Reference('doctrine', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$logger'           => new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        $container->setDefinition(BalanceLedger::class, (new Definition(BalanceLedger::class))
            ->setPublic(true)
            ->setArguments([
                '$lines'           => new Reference(BalanceLedgerRepositoryInterface::class),
                '$accessGuard'     => new Reference(TimesheetAccessGuard::class),
                '$lockGuard'       => $guardRef,
                '$eventDispatcher' => new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$clock'           => $clockRef,
                '$logger'          => new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
                '$entries'         => new Reference(TimeEntryRepositoryInterface::class),
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
    }

    /**
     * Client API 1.9 services (contract v0.2): host interfaces with config defaults, settings / distribution providers,
     * rate limiter, auditor, device flow. Registered after the resource scan so these definitions win.
     *
     * @param array<string, mixed> $config Processed configuration
     */
    private function registerClientApi(ContainerBuilder $container, array $config): void
    {
        /** @var array{routes: array{include: list<string>}, allowed_origins: list<string>, allow_tauri_webview_origins: bool|null, allow_metadata: bool, settings_provider: string|null, credential_state: string|null, credential_issuer: string|null, task_access_checker: string|null, profile_provider: string|null, backdate: array{max_seconds: int, clock_skew_seconds: int}, idle: array{allow_reassign: bool}, idle_check: array{enabled: bool, threshold_minutes: int, answer_timeout_minutes: int, user_can_disable: bool, provider: string|null}, task_url: array{origin: string|null}, rate_limit: array{cache_pool: string, per_token: int, per_ip: int, device_per_ip: int, window_seconds: int}, audit: array{denial_interval_seconds: int}, device_flow: array{enabled: bool, default_page: bool, verification_uri: string|null, code_ttl: int, interval: int, lookup_limit: int, lookup_window_seconds: int, max_pending_per_prefix: int, max_pending: int, exchange: array{enabled: bool, client_types: list<string>, rate_limit: int, rate_limit_window_seconds: int, replay_window_seconds: int}, scope_families: array<string, array{label: string, scopes: array<string, string>, exchange?: string, exchange_scopes?: list<string>}>}, prefix: string, user_checker: array{enabled: bool, service: string|null, firewall: string|null, revoke_tokens: bool, required: bool}, context: array{policy: string|null, header: string, required: bool}, identity_scope: array{enabled: bool}, sign_in_methods: list<string>, capabilities: array{provider: string|null, notifications_provider: string|null}, corrections: array{enabled: bool}, update_credential: array{enabled: bool, state: string|null, max_per_user: int, ttl: int, rate_limit: array{per_credential: int, per_ip: int, window_seconds: int}}, season: array{provider: string|null, allowed_origins: list<string>}} $api */
        $api = $config['client_api'];
        /** @var array{provider: string|null, extension: array<string, string|null>, desktop: array<string, string|null>, min_supported_version: array{provider: string|null, extension: string|null, desktop: string|null, web: string|null}} $distribution */
        $distribution = $config['client_distribution'];
        /** @var array{cors_allowed_origins: list<string>, session_sliding: bool, session_idle_ttl: int, session_absolute_ttl: int} $clients */
        $clients = $config['clients'];
        /** @var array{allow_unauthenticated: bool} $security */
        $security = $config['security'];
        /** @var array{device_verify: array{path: string, name: string}} $routes */
        $routes    = $config['routes'];
        $device    = $api['device_flow'];
        $rateLimit = $api['rate_limit'];
        $clockRef  = new Reference(ClockInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $loggerRef = new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE);

        $container->setParameter('nowo_time_track.client_api.allow_metadata', $api['allow_metadata']);
        // Since 2.5.0 (audit ZEL-TT-L2): client corrections of own entries.
        $container->getDefinition(TimeTrackCalendarApiController::class)->setArgument('$correctionsEnabled', $api['corrections']['enabled']);
        // Since 1.29 (REQ-API-001): the host API prefix and the full path prefix of the versioned client routes.
        $container->setParameter('nowo_time_track.client_api.prefix', $api['prefix']);
        $container->setParameter('nowo_time_track.client_api.v1_path_prefix', $config['route_prefix'] . $api['prefix'] . TimeTrackRouteLoader::API_SEGMENT . '/' . TimeTrackRouteLoader::API_VERSION);
        // Since 1.30: the client routes the import publishes (empty = all); unknown keys fail the build.
        /** @var list<string> $includeRoutes */
        $includeRoutes = array_values(array_unique($api['routes']['include']));
        if (in_array('heartbeat', $includeRoutes, true)) {
            throw new InvalidConfigurationException(Configuration::HEARTBEAT_REMOVED);
        }
        $unknownRoutes = array_diff($includeRoutes, array_keys(TimeTrackRouteLoader::clientRouteMap()));
        if ($unknownRoutes !== []) {
            throw new LogicException(sprintf('Unknown client route key(s) in nowo_time_track.client_api.routes.include: %s. Valid keys: %s.', implode(', ', $unknownRoutes), implode(', ', array_keys(TimeTrackRouteLoader::clientRouteMap()))));
        }
        TimeTrackRouteLoader::assertIncludeDependencies($includeRoutes);
        $container->setParameter('nowo_time_track.client_api.routes.include', $includeRoutes);
        $this->registerClientAccountChecker($container, $api['user_checker']);
        /** @var array{enabled: bool, routes: array<string, array{path: string, name: string}>} $clientRouting */
        $clientRouting = $config['clients'];
        if ($clientRouting['enabled']) {
            // Since 1.29 (audit SO-I3): an unversioned route must not take a v1 route's name or path.
            TimeTrackRouteLoader::assertNoVersionedCollision($clientRouting['routes'], $api['prefix'], $device['enabled']);
        }
        $container->setParameter('nowo_time_track.client_api.device_flow.enabled', $device['enabled']);
        $container->setParameter('nowo_time_track.client_api.device_flow.default_page', $device['enabled'] && $device['default_page']);

        $container->setDefinition(ConfigClientApiSettingsProvider::class, (new Definition(ConfigClientApiSettingsProvider::class))
            ->setArguments([
                '$allowedOrigins'                => array_values(array_unique([...$clients['cors_allowed_origins'], ...$api['allowed_origins']])),
                '$perTokenLimit'                 => $rateLimit['per_token'],
                '$perIpLimit'                    => $rateLimit['per_ip'],
                '$deviceIpLimit'                 => $rateLimit['device_per_ip'],
                '$windowSeconds'                 => $rateLimit['window_seconds'],
                '$backdateMaxSeconds'            => $api['backdate']['max_seconds'],
                '$clockSkewSeconds'              => $api['backdate']['clock_skew_seconds'],
                '$allowIdleReassign'             => $api['idle']['allow_reassign'],
                '$idleCheckEnabled'              => $api['idle_check']['enabled'],
                '$idleCheckThresholdMinutes'     => $api['idle_check']['threshold_minutes'],
                '$idleCheckAnswerTimeoutMinutes' => $api['idle_check']['answer_timeout_minutes'],
                '$idleCheckUserCanDisable'       => $api['idle_check']['user_can_disable'],
                '$sessionIdleTtlSeconds'         => $clients['session_idle_ttl'],
                '$sessionAbsoluteTtlSeconds'     => $clients['session_absolute_ttl'],
                '$sessionSliding'                => $clients['session_sliding'],
            ]));
        // Since 2.7.0: the sliding client-token expiry reads its windows through the settings port on every touch.
        $container->getDefinition(ClientAuthService::class)->setArgument('$settingsProvider', new Reference(ClientApiSettingsProviderInterface::class));
        $container->setDefinition(ConfigClientDistributionProvider::class, (new Definition(ConfigClientDistributionProvider::class))
            ->setArguments(['$extension' => $distribution['extension'], '$desktop' => $distribution['desktop']]));
        $minVersion = $distribution['min_supported_version'];
        $container->setDefinition(ConfigClientMinSupportedVersionProvider::class, (new Definition(ConfigClientMinSupportedVersionProvider::class))
            ->setArguments(['$versions' => ['extension' => $minVersion['extension'], 'desktop' => $minVersion['desktop'], 'web' => $minVersion['web']]]));

        foreach ([
            ClientApiSettingsProviderInterface::class         => [$api['settings_provider'], ConfigClientApiSettingsProvider::class],
            ClientDistributionProviderInterface::class        => [$distribution['provider'], ConfigClientDistributionProvider::class],
            ClientMinSupportedVersionProviderInterface::class => [$minVersion['provider'], ConfigClientMinSupportedVersionProvider::class],
            ClientCredentialStateInterface::class             => [$api['credential_state'], AlwaysActiveClientCredentialState::class],
            UpdateCredentialStateInterface::class             => [$api['update_credential']['state'], AllowAllUpdateCredentialState::class],
            ClientCredentialIssuerInterface::class            => [$api['credential_issuer'], OpaqueClientCredentialIssuer::class],
            TaskAccessCheckerInterface::class                 => [$api['task_access_checker'], TaskProviderTaskAccessChecker::class],
            ClientUserProfileProviderInterface::class         => [$api['profile_provider'], NullClientUserProfileProvider::class],
        ] as $interface => [$serviceId, $default]) {
            $container->setAlias($interface, is_string($serviceId) && $serviceId !== '' ? $serviceId : $default);
        }

        $container->setDefinition(ClientApiRateLimiter::class, (new Definition(ClientApiRateLimiter::class))
            ->setArguments(['$cache' => new Reference($rateLimit['cache_pool']), '$clock' => $clockRef]));

        $container->setDefinition(ClientApiAuditor::class, (new Definition(ClientApiAuditor::class))
            ->setArguments([
                '$eventDispatcher'       => new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$rateLimiter'           => new Reference(ClientApiRateLimiter::class),
                '$denialIntervalSeconds' => $api['audit']['denial_interval_seconds'],
                '$clock'                 => $clockRef,
                '$logger'                => $loggerRef,
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));

        // Since 2.12.0: desktop update credentials (always defined; issued and accepted only when enabled).
        $update = $api['update_credential'];
        $container->setDefinition(DesktopUpdateCredentials::class, (new Definition(DesktopUpdateCredentials::class))
            ->setArguments([
                '$tokens'             => new Reference(ClientTokenRepositoryInterface::class),
                '$auditor'            => new Reference(ClientApiAuditor::class),
                '$enabled'            => $update['enabled'],
                '$ttlSeconds'         => $update['ttl'],
                '$perCredentialLimit' => $update['rate_limit']['per_credential'],
                '$perIpLimit'         => $update['rate_limit']['per_ip'],
                '$windowSeconds'      => $update['rate_limit']['window_seconds'],
                '$clock'              => $clockRef,
                '$logger'             => $loggerRef,
                '$maxPerUser'         => $update['max_per_user'],
                '$accountChecker'     => new Reference(ClientAccountChecker::class),
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        // Public: host-owned desktop sign-in routes issue the credential through it.
        $container->setAlias(DesktopUpdateCredentialIssuerInterface::class, DesktopUpdateCredentials::class)->setPublic(true);
        $container->getDefinition(ClientApiGuard::class)
            ->setArgument('$updateCredentials', new Reference(DesktopUpdateCredentials::class))
            ->setArgument('$updateCredentialState', new Reference(UpdateCredentialStateInterface::class));
        $container->getDefinition(ClientTokenRevoker::class)->setArgument('$updateCredentials', new Reference(DesktopUpdateCredentials::class));
        $container->getDefinition(TimeTrackClientApiController::class)->setArgument('$updateCredentials', new Reference(DesktopUpdateCredentials::class));
        $container->getDefinition(TimeTrackClientDeviceController::class)->setArgument('$updateCredentials', new Reference(DesktopUpdateCredentials::class));

        $container->setParameter(ScopeFamilyMinterPass::ISSUER_PARAMETER, $api['credential_issuer']);
        $this->registerScopeFamilies($container, $api['device_flow']['scope_families'], $api['context'], $loggerRef, $api['capabilities']['provider'], $api['capabilities']['notifications_provider']);

        // Since 2.16.0 (Beacon 2026-12-23): the scopes a person may hold (default: all of them); hosts override the alias.
        $container->setDefinition(AllowAllClientScopeVisibility::class, new Definition(AllowAllClientScopeVisibility::class));
        $container->setAlias(ClientScopeVisibilityInterface::class, AllowAllClientScopeVisibility::class);

        // Since 2.18.0 (Beacon #797): the identity:read scope and the effective scopes of time tokens (off by default);
        // hosts override the ClientEffectiveScopesInterface alias.
        $identityScope = $api['identity_scope']['enabled'];
        $container->setDefinition(AllowAllClientEffectiveScopes::class, new Definition(AllowAllClientEffectiveScopes::class));
        $container->setAlias(ClientEffectiveScopesInterface::class, AllowAllClientEffectiveScopes::class);
        $container->setDefinition(IdentityScopePolicy::class, (new Definition(IdentityScopePolicy::class))
            ->setArguments([
                '$enabled'         => $identityScope,
                '$visibility'      => new Reference(ClientScopeVisibilityInterface::class),
                '$effectiveScopes' => new Reference(ClientEffectiveScopesInterface::class),
                '$logger'          => $loggerRef,
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        $container->getDefinition(DeviceScopeFamilyRegistry::class)->setArgument('$identityScope', $identityScope);
        $container->getDefinition(ClientApiGuard::class)->setArgument('$identityScopes', new Reference(IdentityScopePolicy::class));

        // Since 2.19.0 (Beacon #160): the allowed sign-in methods recorded on client sessions.
        $container->setDefinition(SignInMethods::class, (new Definition(SignInMethods::class))
            ->setArguments(['$allowed' => array_values(array_unique($api['sign_in_methods']))]));
        $container->getDefinition(ClientAuthService::class)->setArgument('$signInMethods', new Reference(SignInMethods::class));

        $container->setDefinition(DeviceAuthorizationService::class, (new Definition(DeviceAuthorizationService::class))
            ->setAutowired(true)
            ->setPublic(true)
            ->setArguments([
                '$codeTtlSeconds'      => $device['code_ttl'],
                '$intervalSeconds'     => $device['interval'],
                '$lookupLimit'         => $device['lookup_limit'],
                '$lookupWindowSeconds' => $device['lookup_window_seconds'],
                '$maxPendingPerPrefix' => $device['max_pending_per_prefix'],
                '$maxPending'          => $device['max_pending'],
                '$clock'               => $clockRef,
                '$accountChecker'      => new Reference(ClientAccountChecker::class),
                '$families'            => new Reference(DeviceScopeFamilyRegistry::class),
                '$logger'              => $loggerRef,
                '$capabilities'        => new Reference(ClientCapabilitiesResolver::class),
                '$tokens'              => new Reference(ClientTokenRepositoryInterface::class),
                '$scopeVisibility'     => new Reference(ClientScopeVisibilityInterface::class),
                '$identityScopes'      => new Reference(IdentityScopePolicy::class),
                '$signInMethods'       => new Reference(SignInMethods::class),
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));

        // Since 2.9.0 (Beacon Desktop): the device token exchange and the device cascade of sign-out / revocation (opt-in).
        $exchange = $device['exchange'];
        if ($device['enabled'] && $exchange['enabled']) {
            $container->setDefinition(DeviceSessionCascade::class, (new Definition(DeviceSessionCascade::class))
                ->setArguments([
                    '$tokens'           => new Reference(ClientTokenRepositoryInterface::class),
                    '$auditor'          => new Reference(ClientApiAuditor::class),
                    '$credentialIssuer' => new Reference(ClientCredentialIssuerInterface::class),
                    '$logger'           => $loggerRef,
                ])
                ->addTag('monolog.logger', ['channel' => 'time_track']));
            $container->setDefinition(DeviceFamilyExchangeService::class, (new Definition(DeviceFamilyExchangeService::class))
                ->setArguments([
                    '$devices'                => new Reference(DeviceAuthorizationService::class),
                    '$credentialIssuer'       => new Reference(ClientCredentialIssuerInterface::class),
                    '$authService'            => new Reference(ClientAuthService::class),
                    '$cascade'                => new Reference(DeviceSessionCascade::class),
                    '$auditor'                => new Reference(ClientApiAuditor::class),
                    '$rateLimiter'            => new Reference(ClientApiRateLimiter::class),
                    '$families'               => new Reference(DeviceScopeFamilyRegistry::class),
                    '$capabilities'           => new Reference(ClientCapabilitiesResolver::class),
                    '$clientTypes'            => array_values(array_unique($exchange['client_types'])),
                    '$rateLimit'              => $exchange['rate_limit'],
                    '$rateLimitWindowSeconds' => $exchange['rate_limit_window_seconds'],
                    '$replayWindowSeconds'    => $exchange['replay_window_seconds'],
                    '$logger'                 => $loggerRef,
                ])
                ->addTag('monolog.logger', ['channel' => 'time_track']));
            $container->getDefinition(TimeTrackClientDeviceController::class)->setArgument('$exchange', new Reference(DeviceFamilyExchangeService::class));
            $container->getDefinition(TimeTrackClientApiController::class)->setArgument('$deviceCascade', new Reference(DeviceSessionCascade::class));
            $container->getDefinition(ClientTokenRevoker::class)->setArgument('$deviceCascade', new Reference(DeviceSessionCascade::class));
        }

        $container->setDefinition(ClientTaskPresenter::class, (new Definition(ClientTaskPresenter::class))
            ->setArguments([
                '$timerService'  => new Reference(TimerService::class),
                '$taskUrlOrigin' => $api['task_url']['origin'],
                '$logger'        => $loggerRef,
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        // Since 2.17.0 (Beacon spec 324): GET me.season from a host source (off without one); its type is checked by
        // ClientSeasonSourcePass.
        $seasonProvider = $api['season']['provider'];
        $seasonProvider = is_string($seasonProvider) && $seasonProvider !== '' ? $seasonProvider : null;
        $container->setParameter(ClientSeasonSourcePass::PROVIDER_PARAMETER, $seasonProvider);
        $container->setDefinition(ClientSeasonPresenter::class, (new Definition(ClientSeasonPresenter::class))
            ->setArguments([
                '$source'         => $seasonProvider !== null ? new Reference($seasonProvider) : null,
                '$taskUrlOrigin'  => $api['task_url']['origin'],
                '$allowedOrigins' => array_values(array_unique($api['season']['allowed_origins'])),
                '$clock'          => $clockRef,
                '$logger'         => $loggerRef,
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        $idleProvider = $api['idle_check']['provider'];
        $container->setDefinition(IdleCheckSettingsResolver::class, (new Definition(IdleCheckSettingsResolver::class))
            ->setArguments([
                '$settingsProvider' => new Reference(ClientApiSettingsProviderInterface::class),
                '$provider'         => is_string($idleProvider) && $idleProvider !== '' ? $this->portSlot($container, 'idle_check_provider', $idleProvider) : null,
                '$logger'           => $loggerRef,
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));

        $container->getDefinition(TimeTrackClientApiController::class)
            ->setArgument('$allowMetadata', $api['allow_metadata'])
            ->setArgument('$enabledLocales', '%kernel.enabled_locales%')
            ->setArgument('$minSupportedVersionProvider', new Reference(ClientMinSupportedVersionProviderInterface::class))
            ->setArgument('$taskPresenter', new Reference(ClientTaskPresenter::class))
            ->setArgument('$settingsProvider', new Reference(ClientApiSettingsProviderInterface::class))
            ->setArgument('$idleCheckResolver', new Reference(IdleCheckSettingsResolver::class))
            ->setArgument('$translator', new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->setArgument('$contexts', new Reference(ClientContextResolver::class))
            ->setArgument('$capabilities', new Reference(ClientCapabilitiesResolver::class))
            ->setArgument('$season', new Reference(ClientSeasonPresenter::class))
            ->setArgument('$defaultLocale', '%kernel.default_locale%')
            ->setArgument('$identityScopes', new Reference(IdentityScopePolicy::class));
        $container->getDefinition(TimeTrackClientDeviceController::class)
            ->setArgument('$verificationUri', $device['verification_uri'])
            ->setArgument('$verificationRoute', $device['default_page'] ? $routes['device_verify']['name'] : null)
            ->setArgument('$families', new Reference(DeviceScopeFamilyRegistry::class));
        $container->getDefinition(TimeTrackDeviceVerificationController::class)
            ->setArgument('$allowUnauthenticated', $security['allow_unauthenticated']);
    }

    /**
     * Since 2.2.0 (Beacon Desktop BD-2): the device-flow scope families (registry over every tagged
     * {@see DeviceScopeFamilyProviderInterface}, plus the configured families), the tenant context check of
     * `client_api.context` and the public authenticator other bundles' client APIs use with family tokens.
     *
     * @param array<string, array{label: string, scopes: array<string, string>, exchange?: string, exchange_scopes?: list<string>}> $families
     * @param array{policy: string|null, header: string, required: bool} $context
     * @param string|null $capabilitiesProvider Since 2.4.0: `client_api.capabilities.provider` (null = off)
     * @param string|null $notificationsProvider Since 2.5.1: `client_api.capabilities.notifications_provider` (null = off)
     */
    private function registerScopeFamilies(ContainerBuilder $container, array $families, array $context, Reference $loggerRef, ?string $capabilitiesProvider = null, ?string $notificationsProvider = null): void
    {
        $container->registerForAutoconfiguration(DeviceScopeFamilyProviderInterface::class)->addTag(self::SCOPE_FAMILY_PROVIDER_TAG);
        $container->setDefinition(ConfigDeviceScopeFamilyProvider::class, (new Definition(ConfigDeviceScopeFamilyProvider::class))
            ->setAutowired(false)
            ->setAutoconfigured(false)
            ->setArgument('$families', $families)
            ->addTag(self::SCOPE_FAMILY_PROVIDER_TAG));
        $container->setDefinition(DeviceScopeFamilyRegistry::class, (new Definition(DeviceScopeFamilyRegistry::class))
            ->setAutowired(false)
            ->setPublic(true)
            ->setArgument('$providers', new TaggedIteratorArgument(self::SCOPE_FAMILY_PROVIDER_TAG)));

        $policy = $context['policy'];
        $container->setDefinition(ClientContextResolver::class, (new Definition(ClientContextResolver::class))
            ->setAutowired(false)
            ->setArguments([
                '$policy'   => is_string($policy) && $policy !== '' ? new Reference($policy) : null,
                '$header'   => $context['header'],
                '$required' => $context['required'],
                '$logger'   => $loggerRef,
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        $container->setParameter('nowo_time_track.client_api.context.header', $context['header']);
        // Since 2.2.0 (audit ZBV-I1): read by ScopeFamilyMinterPass.
        $container->setParameter('nowo_time_track.client_api.device_flow.scope_families', $families);
        $container->getDefinition(ClientResponseFactory::class)->setArgument('$contextHeader', is_string($policy) && $policy !== '' ? $context['header'] : null);
        $container->getDefinition(ClientApiGuard::class)->setArgument('$contexts', new Reference(ClientContextResolver::class));
        // Since 2.4.0 (Beacon spec 262 block B): the client modules a person may use.
        $container->setDefinition(ClientCapabilitiesResolver::class, (new Definition(ClientCapabilitiesResolver::class))
            ->setAutowired(false)
            ->setArguments([
                '$provider'      => is_string($capabilitiesProvider) && $capabilitiesProvider !== '' ? new Reference($capabilitiesProvider) : null,
                '$families'      => new Reference(DeviceScopeFamilyRegistry::class),
                '$logger'        => $loggerRef,
                '$contexts'      => new Reference(ClientContextResolver::class),
                '$notifications' => is_string($notificationsProvider) && $notificationsProvider !== '' ? new Reference($notificationsProvider) : null,
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track']));
        $container->getDefinition(ClientApiGuard::class)->setArgument('$capabilities', new Reference(ClientCapabilitiesResolver::class));
        $container->getDefinition(ClientAuthService::class)->setArgument('$capabilities', new Reference(ClientCapabilitiesResolver::class));
        // Since 2.15.0 (K2): a family's own session windows (scope_families.*.session_idle_ttl / session_absolute_ttl).
        $container->getDefinition(ClientAuthService::class)->setArgument('$families', new Reference(DeviceScopeFamilyRegistry::class));
        // Since 2.16.0: POST login grants only the time scopes the person may hold.
        $container->getDefinition(ClientAuthService::class)->setArgument('$scopeVisibility', new Reference(ClientScopeVisibilityInterface::class));
        $container->setDefinition(CurrentClientContext::class, (new Definition(CurrentClientContext::class))
            ->setAutowired(false)
            ->setPublic(true)
            ->setArgument('$requestStack', new Reference('request_stack')));
        $container->setDefinition(ClientFamilyTokenAuthenticator::class, (new Definition(ClientFamilyTokenAuthenticator::class))
            ->setAutowired(false)
            ->setPublic(true)
            ->setArguments([
                '$guard'       => new Reference(ClientApiGuard::class),
                '$families'    => new Reference(DeviceScopeFamilyRegistry::class),
                '$authService' => new Reference(ClientAuthService::class),
                '$auditor'     => new Reference(ClientApiAuditor::class),
                '$contexts'    => new Reference(ClientContextResolver::class),
            ]));
    }

    /**
     * Since 1.29 (`client_api.user_checker`): the account check of every Bearer token use, password login and device
     * exchange. An explicit `service` is referenced as is; otherwise {@see ClientUserCheckerPass} resolves
     * `security.user_checker.<firewall>` (fallback: the UserCheckerInterface alias, or no check when there is none) and
     * flags a checker that refuses nobody (`required`). Off: no checker.
     *
     * @param array{enabled: bool, service: string|null, firewall: string|null, revoke_tokens: bool, required: bool} $checker
     */
    private function registerClientAccountChecker(ContainerBuilder $container, array $checker): void
    {
        $definition = (new Definition(ClientAccountChecker::class))
            ->setArgument('$userChecker', null)
            ->setArgument('$tokens', new Reference(ClientTokenRepositoryInterface::class))
            ->setArgument('$revokeTokens', $checker['revoke_tokens']);
        // Set to true by ClientUserCheckerPass when the resolved checker can refuse someone (audit SO-M1).
        $container->setParameter(ClientUserCheckerPass::EFFECTIVE_PARAMETER, false);

        if ($checker['enabled']) {
            $service  = $checker['service'];
            $explicit = is_string($service) && $service !== '';
            $definition
                ->setArgument('$userChecker', $explicit ? new Reference($service) : new Reference(UserCheckerInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE))
                ->addTag(ClientUserCheckerPass::TAG, ['firewall' => $checker['firewall'], 'auto' => !$explicit, 'required' => $checker['required']]);
        }

        $container->setDefinition(ClientAccountChecker::class, $definition);
        $checkerRef = new Reference(ClientAccountChecker::class);
        $container->getDefinition(ClientApiGuard::class)->setArgument('$accountChecker', $checkerRef);
        // Since 1.29 (audit SO-L1): no token for a refused account (password login, device exchange).
        $container->getDefinition(ClientAuthService::class)->setArgument('$accountChecker', $checkerRef);
    }

    /**
     * Configuration alias (`nowo_time_track`).
     */
    public function getAlias(): string
    {
        return Configuration::ALIAS;
    }

    /**
     * Switches that decide what the container holds: an environment variable is a placeholder string here, so its value is
     * not known.
     *
     * @param array<string, mixed> $switches path below the root key => processed value
     */
    private static function assertLiteralBooleans(array $switches): void
    {
        foreach ($switches as $path => $value) {
            if (!is_bool($value)) {
                throw new InvalidConfigurationException(sprintf('"%s.%s" must be a literal true or false (or a %%parameter%% that holds one): it is read while the container is built, so an environment variable such as "%%env(bool:NAME)%%" cannot change it. To set it per environment, use when@<env> or config/packages/<env>/.', Configuration::ALIAS, $path));
            }
        }
    }

    /** @param array<string, mixed> $security */
    private function registerAccessChecker(ContainerBuilder $container, array $security): void
    {
        if ($security['allow_unauthenticated'] === true) {
            $accessCheckerId = 'nowo_time_track.access_checker.allow_all';
            $container->setDefinition($accessCheckerId, new Definition(AllowAllTimeTrackAccessChecker::class));
            $container->setAlias(TimeTrackAccessCheckerInterface::class, $accessCheckerId);

            return;
        }

        $accessCheckerId = $security['access_checker'] ?? null;
        if (!is_string($accessCheckerId) || $accessCheckerId === '') {
            $accessCheckerId = 'nowo_time_track.access_checker.default';
            $container->setDefinition($accessCheckerId, (new Definition(ConfigurableTimeTrackAccessChecker::class))
                ->setAutowired(true)
                ->setArgument('$accessRoles', $security['access_roles']));
        }

        $container->setAlias(TimeTrackAccessCheckerInterface::class, $accessCheckerId);
    }

    /**
     * Prefer kernel.bundles: ContainerBuilder::hasExtension() can be false while SecurityBundle
     * is already registered (e.g. during early Flex cache:clear boots).
     */
    private function isSecurityBundleAvailable(ContainerBuilder $container): bool
    {
        if ($container->hasExtension('security')) {
            return true;
        }

        if (!$container->hasParameter('kernel.bundles')) {
            return false;
        }

        /** @var array<string, class-string> $bundles */
        $bundles = $container->getParameter('kernel.bundles');

        return isset($bundles['SecurityBundle']);
    }

    /**
     * Since 1.23.0 (the only mode since 2.0, REQ-ARCH-001 rule 6): the bundle's private entity manager
     * on the source manager `database.entity_manager`, its registry, the unit-of-work boundary subscriber and (doctrine/dbal
     * 4) the rollback middleware on the source's connection ({@see PrivateEntityManagerPass}). The repositories and the
     * user reference resolver then get {@see TimeTrackEntityManager} instead of the source manager.
     */
    private function registerPrivateEntityManager(ContainerBuilder $container, string $emName): void
    {
        $container->setParameter(self::PRIVATE_ENTITY_MANAGER_SOURCE_PARAMETER, $emName);
        $container->register(TimeTrackEntityManager::class, TimeTrackEntityManager::class)
            ->setArguments([new Reference('doctrine'), $emName, new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE)])
            ->addTag('kernel.reset', ['method' => 'reset'])
            ->addTag('monolog.logger', ['channel' => 'time_track'])
            // Audit NJV-1: loads of the private manager inside a transaction are tracked like its writes.
            ->addTag('doctrine.event_listener', ['event' => 'postLoad', 'method' => 'postLoad', 'lazy' => true]);
        $container->register(TimeTrackManagerRegistry::class, TimeTrackManagerRegistry::class)
            ->setArguments([new Reference('doctrine'), new Reference(TimeTrackEntityManager::class), $emName]);
        if (PrivateEntityManagerPass::supportsRollbackMiddleware()) {
            $container->register(PrivateEntityManagerMiddleware::class, PrivateEntityManagerMiddleware::class)
                ->setArguments([new Reference(TimeTrackEntityManager::class)])
                ->addTag('doctrine.middleware');
        }
    }

    /**
     * Since 1.27.0 (Beacon spec 239): the bundle's transaction runner ({@see TimeTrackTransactionRunner}, also
     * `nowo_time_track.transaction_runner`), injected into the bundle's stores and services by its concrete class (a
     * runner the application binds to `TransactionRunnerInterface` is never used), the 503 / 409 subscriber of the
     * bundle routes, and the unit-of-work boundary subscriber: it drops the private manager at every request, message
     * and command boundary.
     */
    private function registerTransactions(ContainerBuilder $container, Reference $emRef, Reference $registryRef, string $emName): void
    {
        $container->register(TimeTrackTransactionRunner::class, TimeTrackTransactionRunner::class)
            ->setArguments([
                '$entityManager' => $emRef,
                '$registry'      => $registryRef,
                '$managerName'   => $emName,
                '$logger'        => new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ])
            ->addTag('monolog.logger', ['channel' => 'time_track'])
            ->addTag('kernel.reset', ['method' => 'reset']);
        $container->setAlias(TimeTrackTransactionRunner::SERVICE_ID, TimeTrackTransactionRunner::class);
        $container->register(StorageFailureSubscriber::class, StorageFailureSubscriber::class)
            ->setArguments([
                '$responses' => new Reference(ClientResponseFactory::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                // The shared policy (409 by default); absent when the host did not register nowo-tech/transaction-doctrine's bundle (the subscriber then uses 409 + 1 s).
                '$policy' => new Reference('nowo_transaction_doctrine.conflict_response_policy', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ])
            ->addTag('kernel.event_subscriber');
        if (interface_exists(ConflictResponseFormatterInterface::class)) {
            $container->register(StorageFailureConflictFormatter::class, StorageFailureConflictFormatter::class)
                ->setArguments(['$responses' => new Reference(ClientResponseFactory::class, ContainerInterface::NULL_ON_INVALID_REFERENCE)])
                ->addTag(ConflictResponseFormatterInterface::TAG);
        }

        $resettables = [
            new Reference(TimeTrackTransactionRunner::class, ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE),
            new Reference(TimeTrackEntityManager::class, ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE),
        ];
        $container->register(UnitOfWorkBoundaries::class, UnitOfWorkBoundaries::class)
            ->addTag('kernel.event_subscriber');
        $container->register(PrivateEntityManagerSubscriber::class, PrivateEntityManagerSubscriber::class)
            ->setArguments([new Reference(UnitOfWorkBoundaries::class), new IteratorArgument($resettables)])
            ->addTag('kernel.event_subscriber');
    }

    /**
     * Since 1.23.0: the slot the bundle's services reference for a port configured by option only, an internal alias
     * `nowo_time_track.port.<name>` of the configured service ({@see TimeTrackPortsPass} points it at the 1.23 twin's
     * gate when the service implements only the twin).
     */
    private function portSlot(ContainerBuilder $container, string $name, string $serviceId): Reference
    {
        $slot = TimeTrackPortsPass::SLOT_PREFIX . $name;
        $container->setAlias($slot, $serviceId)->setPublic(false);

        return new Reference($slot);
    }

    /**
     * Prepends the Doctrine mapping, the UiKit stack defaults and the `time_track` FormKit profile.
     */
    public function prepend(ContainerBuilder $container): void
    {
        if ($container->hasExtension('doctrine')) {
            // Since 1.23.0 (REQ-ARCH-001 rule 2): `database.mapping_type` (attribute or xml) and, with `user_mapping: id`,
            // the bundle-owned host user rows (mapped only then).
            [$mappingType, $userMapping] = $this->rawMappingOptions($container);
            $mappings                    = ['TimeTrackBundle' => ['type' => $mappingType, 'is_bundle' => true]];
            if ($userMapping === UserMapping::ID) {
                $mappings['TimeTrackHostUsers'] = [
                    'type'      => $mappingType,
                    'is_bundle' => false,
                    'dir'       => $mappingType === 'xml' ? __DIR__ . '/../Resources/config/doctrine-host-users' : __DIR__ . '/../UserRef/Entity',
                    'prefix'    => 'Nowo\\TimeTrackBundle\\UserRef\\Entity',
                ];
            }
            $container->prependExtensionConfig('doctrine', ['orm' => ['mappings' => $mappings]]);
        }

        $this->prependUiKitDefaults($container);
        $this->prependFormKitDefaults($container);
    }

    /**
     * Since 1.23.0: `database.mapping_type` and `user_mapping` as configured (last value wins), read before the
     * configuration is processed; the defaults otherwise.
     *
     * @return array{0: string, 1: string}
     */
    private function rawMappingOptions(ContainerBuilder $container): array
    {
        $mappingType = 'attribute';
        $userMapping = UserMapping::RELATION;
        foreach ($container->getExtensionConfig('nowo_time_track') as $config) {
            $type = is_array($config['database'] ?? null) ? ($config['database']['mapping_type'] ?? null) : null;
            if ($type === 'xml' || $type === 'attribute') {
                $mappingType = $type;
            }
            if (in_array($config['user_mapping'] ?? null, UserMapping::values(), true)) {
                $userMapping = (string) $config['user_mapping'];
            }
        }

        return [$mappingType, $userMapping];
    }

    /**
     * Registers the `time_track` FormKit profile of the manage UI forms (REQ-TWIG-005 rule 11) unless the host defines
     * `nowo_form_kit.profiles.time_track` itself. The profile adds no classes and no convention label / placeholder /
     * help keys: the forms render exactly their explicit options until a host themes the profile.
     */
    private function prependFormKitDefaults(ContainerBuilder $container): void
    {
        if (!$container->hasExtension('nowo_form_kit')) {
            return;
        }

        $configs = $container->getExtensionConfig('nowo_form_kit');
        foreach ($configs as $cfg) {
            $profiles = $cfg['profiles'] ?? null;
            if (is_array($profiles) && array_key_exists(TimerActionType::FORM_KIT_PROFILE, $profiles)) {
                return;
            }
        }

        $seed = ['profiles' => [TimerActionType::FORM_KIT_PROFILE => self::formKitProfile()]];
        if ($configs === []) {
            // No FormKit config in the host: keep FormKit's implicit `default` profile as the default one (a config
            // that only lists this profile would otherwise make it the default of every host form).
            $seed['default_profile']     = 'default';
            $seed['profiles']['default'] = ['alias' => 'default'];
        }

        $container->prependExtensionConfig('nowo_form_kit', $seed);
    }

    /**
     * Default `nowo_form_kit.profiles.time_track` (REQ-UI-003 "Form theme" row).
     *
     * @return array<string, mixed>
     */
    public static function formKitProfile(): array
    {
        return [
            'alias'              => TimerActionType::FORM_KIT_PROFILE,
            'translation_domain' => TimeTrackBundle::TRANSLATION_DOMAIN,
            'auto_placeholder'   => false,
            'auto_help'          => false,
        ];
    }

    /**
     * When UiKit is installed, seed nowo_ui_kit.css_framework / icon_set with the bundle's defaults (tabler,
     * tabler-icons) so kit macros resolve the same stack. Does not override keys the host already set. (The 1.x
     * `templates.css_framework` that chose the seed is removed in 2.0.).
     */
    private function prependUiKitDefaults(ContainerBuilder $container): void
    {
        if (!$container->hasExtension('nowo_ui_kit')) {
            return;
        }

        $hostHasCssFramework = false;
        $hostHasIconSet      = false;
        foreach ($container->getExtensionConfig('nowo_ui_kit') as $cfg) {
            if (array_key_exists('css_framework', $cfg)) {
                $hostHasCssFramework = true;
            }
            if (array_key_exists('icon_set', $cfg)) {
                $hostHasIconSet = true;
            }
        }

        if ($hostHasCssFramework && $hostHasIconSet) {
            return;
        }

        $defaults = [];
        if (!$hostHasCssFramework) {
            $defaults['css_framework'] = 'tabler';
        }
        if (!$hostHasIconSet) {
            $defaults['icon_set'] = 'tabler-icons';
        }

        $container->prependExtensionConfig('nowo_ui_kit', $defaults);
    }
}
