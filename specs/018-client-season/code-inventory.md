# Code inventory — 018 season in GET me (2.17.0)

| Area | Files | Requirements | Tests |
| --- | --- | --- | --- |
| Port and wiring | `src/Client/ClientUserSeasonSourceInterface.php`, `src/DependencyInjection/Configuration.php` (`addClientApiSeasonSection()`), `src/DependencyInjection/TimeTrackExtension.php` (`ClientSeasonPresenter`, controller `$season` / `$defaultLocale`), `src/DependencyInjection/Compiler/ClientSeasonSourcePass.php`, `src/TimeTrackBundle.php`, `src/Resources/config/services.yaml` (excludes) | FR-SE-001 | `tests/Unit/DependencyInjection/ClientSeasonConfigurationTest.php` |
| Value objects | `src/Client/ClientSeason.php`, `src/Client/ClientSeasonScene.php`, `src/Client/ClientSeasonOrnament.php`, `src/Client/ClientSeasonRules.php` | FR-SE-002 | `tests/Unit/Client/ClientSeasonValueObjectsTest.php` |
| URL rule, horizon, failures | `src/Client/ClientSeasonPresenter.php` | FR-SE-003, FR-SE-004, FR-SE-005 | `tests/Unit/Client/ClientSeasonPresenterTest.php` |
| GET me | `src/Controller/TimeTrackClientApiController.php` (`me()`, `seasonLocale()`) | FR-SE-001, FR-SE-006, FR-SE-007 | `tests/Unit/ClientApi/ClientApiV217SeasonTest.php`, `tests/Functional/ClientSeasonClientApiTest.php` |
| Worker mode | all of the above | FR-SE-007 | `ClientSeasonClientApiTest::testWorkerModeTwoPeopleTakingTurnsGetTheirOwnSeason`, `ClientSeasonPresenterTest::testWorkerModeOneInstanceServesEveryRequestAndUserOnItsOwn`, `ClientSeasonValueObjectsTest::testTheSeasonClassesAreImmutableAndStateless` |
| Test support | `tests/Stub/StubClientSeasonSource.php`, `tests/Support/FunctionalKernel.php`, `tests/Support/ClientApiStack.php` | — | — |
| Docs | `docs/CLIENT-API.md`, `docs/schemas/season.v1.json`, `docs/CONFIGURATION.md`, `docs/USAGE.md`, `docs/SECURITY.md`, `docs/HIGH-LOAD.md`, `docs/FRANKENPHP-WORKER-AUDIT.md`, `docs/UPGRADING.md`, `docs/CHANGELOG.md`, `README.md` | all | — |
