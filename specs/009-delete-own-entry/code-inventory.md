# Code inventory — 009 delete an own entry (2.5.0)

| Area | Files | Requirements | Tests |
| --- | --- | --- | --- |
| Service | `src/Service/TimeEntryDeletionService.php`, `src/Exception/TimeEntryDeletionRefusedException.php` | FR-DEL-001, FR-DEL-003 | `tests/Unit/Service/TimeEntryDeletionServiceTest.php`, `tests/Functional/DeleteEntryClientApiTest.php` |
| Grant | `src/Service/TeamAccessGuard.php` (`ACTION_DELETE`, `isDeleteGranted()`) | FR-DEL-002 | `TimeEntryDeletionServiceTest.php`, `DeleteEntryClientApiTest.php` |
| Store | `src/Repository/DeletableTimeEntryRepositoryInterface.php`, `src/Repository/DoctrineOrmTimeEntryRepository.php` (`deleteLive()`) | FR-DEL-003 | `DeleteEntryClientApiTest.php`, `tests/Database/LoadReadinessDatabaseTest.php`, `tests/Support/DeletableInMemoryTimeEntryRepository.php` |
| Events | `src/Event/TimeEntryDeletedEvent.php`, `src/Event/TimeTrackEvents.php` (`TIME_ENTRY_DELETED`), `src/Event/MonitoringSpanDiscardedEvent.php` (`REASON_ENTRY_DELETED`), `src/Monitoring/MonitoringSpanDiscardListener.php` (`onTimeEntryDeleted()`) | FR-DEL-004 | `TimeEntryDeletionServiceTest.php`, `tests/Functional/MonitoringAuditPmTest.php` |
| Endpoint | `src/Controller/TimeTrackCalendarApiController.php` (`deleteEntry()`), `src/Routing/TimeTrackRouteLoader.php` (`entries_delete`), `src/DependencyInjection/Configuration.php` (`clients.routes.entries_delete`) | FR-DEL-005 | `DeleteEntryClientApiTest.php`, `tests/Functional/ClientApiV1AliasTest.php`, `tests/Integration/Routing/RouteCollectionFixtureTest.php` |
| Wiring | `src/DependencyInjection/TimeTrackExtension.php` (`TimeEntryDeletionService`, monitoring listener tag) | FR-DEL-001, FR-DEL-004 | `DeleteEntryClientApiTest.php` |
| Docs | `docs/CLIENT-API.md`, `docs/USAGE.md`, `docs/CONCURRENCY.md`, `docs/CONFIGURATION.md`, `docs/UPGRADING.md`, `docs/CHANGELOG.md` | FR-DEL-005 | — |
