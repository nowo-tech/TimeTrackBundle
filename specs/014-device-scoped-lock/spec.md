# Feature Specification: Device-scoped locking read of the device cascade (TimeTrack 2.10.0)

**Feature Branch**: `feat/2.10.0-device-scoped-lock`  
**Created**: 2026-12-02  
**Status**: Implemented (2.10.0); FR-DL-004 implemented (2.10.1, unreleased)  
**Input**: pre-tag audit ZHP of 2.9.0 (`bundles/BUNDLES_SECURITY_ANALYSIS.md`, Appendix ZHP, finding ZHP-L1, shipped in
2.9.0 as a documented residual); coordinator plan 2026-12-02 (index, device-scoped locking read, tests on the Load
readiness jobs). 2.10.1: pre-tag audit ZHS of 2.10.0 (`bundles/BUNDLES_SECURITY_ANALYSIS.md`, Appendix ZHS, ZHS-1..5).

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
  exchange of the same time session holds that time row, so no other exchange of that time session inserts into the
  device meanwhile; a locking read there would take gap locks that its own inserts then wait on (two exchanges of two
  devices could deadlock). A token the rotation misses still belongs to the device and ends with it.
- Residual (audit ZHS-3): two time sessions linked to one device (same owner, same device key) lock different time
  rows, so their exchanges do not serialise and each may keep its own token of a family; both end with the device's
  cascade.
- Residual (audit ZHS-4): the cascade of one linked time session racing an exchange of the other can deadlock (each
  holds its own time row and needs a row of the device the other holds); one is rolled back
  (`TransientStorageFailure` / `409` + `CONFLICT_001`), nothing of it committed, retry-safe. Unchanged since 2.9.0.

### FR-DL-004 Credential-scoped locking read of `revokeByCredential()` (2.10.1, audit ZHS-1)

- Gap (2.10.0): `ClientTokenRevoker::revokeByCredential()` found the credential's sessions with the plain
  `findSessionsByCredentialId()`. Inside a host REPEATABLE READ snapshot (MySQL / MariaDB), a time session issued from
  the credential after the snapshot was missed: its time token was deleted (`removeByCredentialId()` is a `DELETE`, it
  sees the latest rows), but its device was never ended, so its family tokens survived.
- `Repository\LockingCredentialClientTokenRepositoryInterface extends DeviceClientTokenRepositoryInterface` with
  `lockSessionsByCredentialId(string $credentialId): list<ClientSessionRecord>`; the Doctrine store implements it. A
  separate interface, not a new method of `LockingDeviceClientTokenRepositoryInterface`: a custom store written for
  2.10.0 keeps working in a patch release.
- One `SELECT … FOR UPDATE` equality lookup `credential_id = :credential ORDER BY id` (the existing index
  `time_track_client_tokens_credential_idx`; no owner bound, as the plain read); scalar columns only, never the hash;
  the credential compared again byte for byte in PHP; an empty credential locks nothing.
- `revokeByCredential()`: with the capability the lookup runs in a unit of its own (`inTransaction()`: a savepoint
  inside the host's transaction, whose locks are then held until the host commits); without it the plain read. Then
  `endDevice()` per time session, then `removeByCredentialId()`. Lock order: the credential's rows (its time rows), then
  per time session that time row again and its device's rows — the cascade's order (time row first).
- Deadlock pairs (CONCURRENCY.md, residual risks): the credential lookup's next-key locks on MySQL / MariaDB vs an
  exchange of one of the credential's time sessions that inserts a family token whose credential id sorts next to it;
  two linked time sessions of one device revoked at once (unchanged). Both retry-safe; PostgreSQL has no gap locks.

## Success criteria

- SC-1: inside a host transaction with an older snapshot, revoking the time session ends the chat token another
  process's exchange committed since (MySQL 8.4, MariaDB 11.4, PostgreSQL 16, DBAL 3 and 4); without the locking read the
  test fails on MySQL and MariaDB.
- SC-2: two processes ending disjoint devices of one owner at once never deadlock; the two existing two-process
  revocation tests stay green.
- SC-3: the locking read of one device leaves the owner's other devices free (EXPLAIN printed; the device index and a
  `ref` access asserted on MySQL / MariaDB).
- SC-4: 100% coverage, PHPStan, CS, Rector, Igor, translations unchanged.
- SC-5 (2.10.1): inside a host transaction with an older snapshot, `revokeByCredential()` ends the chat token of a
  device another process signed in from the credential and exchanged since (MySQL 8.4, MariaDB 11.4, PostgreSQL 16, DBAL
  3 and 4; fails on MySQL and MariaDB with the plain read); the credential's locking read leaves another credential free
  (EXPLAIN printed, the credential index and `ref` asserted on MySQL / MariaDB); a custom store without the capability
  keeps the plain read and still ends the device.
