# Phase F.2 — PostgreSQL transaction and concurrency checks

Run as an unprivileged Linux user with installed Composer dependencies,
PostgreSQL server utilities, PHP CLI with PDO pgsql, and Python 3:

```bash
tests/Concurrency/run-postgres.sh
```

The standalone runner creates a private mode-0700 temporary PostgreSQL
cluster with a Unix socket and no TCP listener. It uses a clean environment,
fresh app key, isolated storage and cache paths, and checks the actual
database, role, socket and data directory before bootstrapping Laravel.
All migrations run on the fresh test database; queues are faked and stray
Laravel HTTP requests are prevented. The cluster is stopped and removed
on exit. No existing database or real user data is used. The usual PHPUnit
suite remains SQLite-only. The unchanged candidate Gate rejects PostgreSQL,
including when the existing testing opt-in is enabled.

## Shared transaction implementation

The internal EncryptedGrantTransactions service requires an active
transaction and assumes authorization has already been checked by its caller.
It has no public endpoint and delivers neither keys nor ciphertext.

- Account locks are acquired in ascending user ID order.
- Proof consumption locks the challenge row, checks operation and session
  binding, deletes the challenge and returns the verified binding or null.
  The two-transaction proof/reauthorization boundary remains unchanged.
- Final quota charging uses a conditional atomic UPDATE, verifying recipient,
  active grant, manifest, expiry and remaining quota. The audit event is
  inserted in the same transaction.
- Grant retirement locks rows in stable ID order in batches of 100,
  clears signed envelopes, manifests and sidecars, removes challenges,
  and inserts audit events. Repeated retirement does not duplicate audits.
  Direct revocation, collection retirement and source trash use this service.

Inviting a collection member now locks both accounts in ascending order
before the collection: PostgreSQL takes a foreign-key lock on the invited
account when inserting membership. This avoids the account/collection
lock-order inversion with access transactions. Collection grant creation
also takes the collection lock before source locks, as access does.

## Verified checks

PostgreSQL 18.7, separate PHP processes and database connections.
A parent transaction holds conflicting locks; pg_blocking_pids confirms
actual blocking before release. Lock and statement timeouts bound tests.
Unexpected SQL errors fail the suite. All 19 checks passed:

| Check | Result |
| --- | --- |
| Candidate Gate | PostgreSQL denied |
| Fresh application migrations | Passed |
| Concurrent identical proof | One accepted, one denied |
| Four competing quota contenders | One charge, one audit |
| Revocation before waiting delivery | Denied, envelope and proof erased |
| Concurrent invalid proof | One 422, one 404 |
| Rollback | Charge and audit both reverted |
| Opposite-direction account locks | Both finish |
| Cross-contributor administrator retirement | Waiting recipient denied |
| Invitation account/FK ordering | Completes under contention |
| Conditional UPDATE without prior account lock | One accepted, one denied |
| Source retirement between proof and delivery | Denied, no charge, one source audit |
| Expiry before final charge | Denied |
| 105-row retirement across batch boundary | Complete erasure, idempotent audit |
| Concurrent real device enrollment proof (6 processes) | One success, five denied |
| Invalid device proof followed by replay | Proof consumed; replay denied |
| Four device enrollments competing for final slot | One accepted |
| Six concurrent contact-card rotations | One successful compare-and-swap |
| Device revocation while contact rotation is blocked | Rotation denied |

These tests exercise shared SQL transaction primitives, representative
transaction compositions and the source retirement action, not the entire
concurrent domain/HTTP stack. The device enrollment cases use real RSA-OAEP SHA-256 proof generation;
other primitive fixtures do not represent full membership authorization
or Telegram delivery.
Full PostgreSQL action/HTTP concurrency and stress tests, including device
rotation, membership lifecycle, source moves, account deletion and worker
cleanup, still require an approved integration design. The production Gate
must remain closed. No new dependency, production configuration or migration
is required. Independent protocol review and live browser/Telegram worker
QA remain release blockers.


## Isolated PostgreSQL HTTP feature validation (2026-12-02)

Run `bash tests/Concurrency/run-postgres.sh --http`. The runner creates a
private PostgreSQL cluster on a Unix socket and a disposable source copy.
Only that copy substitutes the SQLite-specific candidate/test guards after
checking the actual PostgreSQL server, database, socket and data directory.
Composer autoload mappings resolve application/test code from that copy.
The checked-out production gate remains unchanged; the primitive suite
independently confirms it denies PostgreSQL. No production data, .env,
sessions, Telegram credentials or Redis are reused.

The grant, device and contact feature suites passed 28 tests / 874
assertions (exit 0). One SQLite-specific attached-database test is excluded
from this PostgreSQL mode and remains in the normal test suite. These are
HTTP feature-kernel tests, not concurrent HTTP traffic to the deployed
server. The new process-level enrollment and contact races are covered
separately by the 19-check primitive/action runner. Full grant/collection,
account and worker lifecycle HTTP races and load tests remain open.
