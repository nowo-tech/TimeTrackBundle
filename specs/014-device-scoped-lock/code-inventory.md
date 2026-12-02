# Code inventory — 014 device-scoped locking read of the device cascade (2.10.0)

| Area | Files | Requirements | Tests |
| --- | --- | --- | --- |
| Index | `src/Entity/ClientToken.php` (`#[ORM\Index]` `time_track_client_tokens_device_idx`), `src/Resources/config/doctrine/ClientToken.orm.xml`, `docs/sql/2.10.0/*.sql`, `demo/symfony8/migrations/Version20261202000000.php` | FR-DL-001 | `tests/Functional/DeviceIndexSchemaTest.php`, `tests/Functional/ScopeFamilySchemaTest.php`, `tests/Unit/Doctrine/XmlMappingParityTest.php` |
| Locking read | `src/Repository/LockingDeviceClientTokenRepositoryInterface.php`, `src/Repository/DoctrineOrmClientTokenRepository.php` (`lockDeviceSessions()`, `findDeviceSessions()`, `SESSION_COLUMNS`, `deviceSessions()`) | FR-DL-002 | `tests/Functional/DeviceExchangeClientApiTest.php` (`testTheLockingDeviceReadIsTheOwnersDeviceOnly`), `tests/Database/LoadReadinessDatabaseTest.php` (`testTheDeviceLockLeavesTheOwnersOtherDevicesFree`) |
| Cascade | `src/Client/DeviceSessionCascade.php` (`endDevice()`) | FR-DL-002 | `DeviceExchangeClientApiTest.php` (`testACustomStoreWithoutTheLockingReadStillEndsTheDevice`, `tests/Support/PlainDeviceClientTokenStore.php`), `LoadReadinessDatabaseTest.php` (`testARevocationInsideAnOlderHostSnapshotEndsWhatAnExchangeCommittedSince`, `testTwoProcessesEndingDevicesOfOneOwnerNeverDeadlock`), `tests/Database/worker.php` (`end-devices-even` / `end-devices-odd`) |
| Exchange | `src/Service/DeviceFamilyExchangeService.php` (unchanged: time row first, plain rotation read) | FR-DL-003 | `LoadReadinessDatabaseTest.php` (exchange tests of 2.9.0) |
| Docs | `docs/CONCURRENCY.md`, `docs/SECURITY.md`, `docs/USAGE.md`, `docs/UPGRADING.md`, `docs/CHANGELOG.md` | all | `DeviceIndexSchemaTest.php` (UPGRADING carries the scripts) |
