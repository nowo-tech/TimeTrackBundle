# Code inventory — 020 sign-in method of client sessions (2.19.0)

| Area | Files | Requirements | Tests |
| --- | --- | --- | --- |
| Column and mapping | `src/Entity/ClientToken.php`, `src/Entity/DeviceAuthorization.php`, `src/Resources/config/doctrine/ClientToken.orm.xml`, `src/Resources/config/doctrine/DeviceAuthorization.orm.xml`, `docs/sql/2.19.0/*.sql`, `demo/symfony8/migrations/Version20270102000000.php` | FR-SIM-001 | `tests/Functional/SignInMethodSchemaTest.php` |
| Allowed values | `src/Client/SignInMethods.php`, `src/DependencyInjection/Configuration.php` (`client_api.sign_in_methods`), `src/DependencyInjection/TimeTrackExtension.php` | FR-SIM-002, FR-SIM-007 | `tests/Unit/Client/SignInMethodsTest.php`, `tests/Unit/DependencyInjection/SignInMethodsConfigurationTest.php` |
| Kit and host values | `src/Service/ClientAuthService.php`, `src/Controller/TimeTrackClientApiController.php` (`login()`), `src/Service/DeviceAuthorizationService.php` (`approve()`, poll) | FR-SIM-003, FR-SIM-004 | `tests/Functional/SignInMethodTest.php` |
| Inheritance | `src/Service/DeviceFamilyExchangeService.php`, `src/Client/DesktopUpdateCredentials.php` | FR-SIM-005 | `SignInMethodTest::testPasswordLoginRecordsAppPasswordAndTheExchangeAndUpdateCredentialInheritIt` |
| Listing and export | `src/Query/ClientSessionView.php`, `src/Query/DeviceSignInView.php`, `src/Query/ConnectedDeviceView.php`, `src/Query/DoctrineTimeTrackQuery.php`, `src/PersonalData/DoctrineTimeTrackPersonalData.php`, `src/Resources/translations/*.yaml` (`sign_in_method.*`) | FR-SIM-006 | `SignInMethodTest::testOlderSessionsAreListedAndExportedAsUnknown` |
| Docs | `docs/CONFIGURATION.md`, `docs/USAGE.md`, `docs/UPGRADING.md`, `docs/CHANGELOG.md` | all | — |
