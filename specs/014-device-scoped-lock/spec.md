# Feature Specification: Device-scoped locking read of the device cascade (TimeTrack 2.10.0)

**Feature Branch**: `feat/2.10.0-device-scoped-lock`  
**Created**: 2026-12-02  
**Status**: Implemented (2.10.0, unreleased)  
**Input**: pre-tag audit ZHP of 2.9.0 (`bundles/BUNDLES_SECURITY_ANALYSIS.md`, Appendix ZHP, finding ZHP-L1, shipped in
2.9.0 as a documented residual); coordinator plan 2026-12-02 (index, device-scoped locking read, tests on the Load
readiness jobs).

**Related docs**: [`docs/CONCURRENCY.md`](../../docs/CONCURRENCY.md), [`docs/SECURITY.md`](../../docs/SECURITY.md#device-token-exchange-29),
[`docs/USAGE.md`](../../docs/USAGE.md), [`docs/UPGRADING.md`](../../docs/UPGRADING.md#to-2100),
[spec 013](../013-device-exchange-void-imported/spec.md) (FR-DX-003)

## Gaps (2.9.0)

- `DeviceSessionCascade::endDevice()` locked the time token's row, then read the device's sessions with a plain read.
  Inside a host transaction that had already read (MySQL / MariaDB REPEATABLE READ: the savepoint keeps the host's
  snapshot), that read missed the family tokens an exchange in flight committed; they stayed valid (ZHP-L1).
- The 2.9.0 pre-tag attempt (a locking read narrowed by owner) had no index on `device_key`: InnoDB locked every token
  of the owner, and two cascades of two devices of one owner deadlocked (CI Load readiness red in
  `testTwoProcessesRevokingTheSameSessionsRevokeEachOnce` / `testTwoProcessesRevokingSessionsByIdsRevokeEachOnce`).

## Contract (additive; no BC break)

### FR-DL-001 Device index

- `time_track_client_tokens_device_idx` on `time_track_client_tokens (device_key, user_id)`, in the attribute and the XML
  mapping (parity test), the table name following `table_prefix` like every index of the table.
- Leading `device_key` (not `user_id`): the locking read is an equality on both columns; Doctrine's own index on the
  `user_id` foreign key stays as it is (a `user_id`-leading composite would overlap it, and DBAL may fold the implicit
  foreign-key index into it, a wider schema diff); the plain
  `findDeviceSessions()` (`device_key = :key OR id = :key`) can use it too.
- Reference scripts `docs/sql/2.10.0/{mysql,mariadb,postgresql,sqlite}-{up,down}.sql` (MySQL / MariaDB `ALGORITHM=INPLACE
  LOCK=NONE`, PostgreSQL `CONCURRENTLY`), the demo migration `Version20261202000000`, UPGRADING "To 2.10.0".
- Run before deploying. Missing index: the same result, more contention (MySQL / MariaDB lock more rows; deadlocks are
  `TransientStorageFailure`, nothing deleted, retry-safe).

### FR-DL-002 Device-scoped locking read

- `Repository\LockingDeviceClientTokenRepositoryInterface extends DeviceClientTokenRepositoryInterface` with
  `lockDeviceSessions(string $ownerId, string $deviceKey): list<ClientSessionRecord>`; the Doctrine store implements it.
- Two `SELECT … FOR UPDATE` equality lookups (never one `OR` across two indexes, whose plan may widen to the owner):
  `device_key = :key AND user_id = :owner ORDER BY id` (the device index) and `id = :key AND user_id = :owner` (primary
  key: the token issued without a device key whose id is the key). Scalar columns only, never the hash; rows merged by
  id; owner and device key compared again byte for byte in PHP; an empty, look-alike or unstorable owner id locks nothing.
- `endDevice()`: `lockRowById(time)` first, then `lockDeviceSessions()` (a store without the capability keeps
  `findDeviceSessions()`), then the deletions, the time session last. Lock order: the time row, then the device's rows.

### FR-DL-003 Exchange path unchanged

- The exchange keeps `lockById(time)` first (the same first lock as the cascade) and a plain rotation read: every
  exchange of a device holds the time row, so no other exchange inserts into that device meanwhile; a locking read there
  would take gap locks that its own inserts then wait on (two exchanges of two devices could deadlock). A token the
  rotation misses still belongs to the device and ends with it.

## Success criteria

- SC-1: inside a host transaction with an older snapshot, revoking the time session ends the chat token another
  process's exchange committed since (MySQL 8.4, MariaDB 11.4, PostgreSQL 16, DBAL 3 and 4); without the locking read the
  test fails on MySQL and MariaDB.
- SC-2: two processes ending disjoint devices of one owner at once never deadlock; the two existing two-process
  revocation tests stay green.
- SC-3: the locking read of one device leaves the owner's other devices free (EXPLAIN printed; the device index and a
  `ref` access asserted on MySQL / MariaDB).
- SC-4: 100% coverage, PHPStan, CS, Rector, Igor, translations unchanged.
