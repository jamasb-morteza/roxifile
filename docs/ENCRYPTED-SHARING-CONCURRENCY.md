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

## F.3.7 — Production-like concurrency and bounded stress (2026-12-02)

Run the two separate isolated scenarios:

```bash
python3 tests/Live/run-production-like.py --stress
python3 tests/Live/run-production-like.py --grant-race
```

Both modes explicitly reject live Telegram. They reuse private PostgreSQL
and Redis sockets, four Octane HTTP workers, real Fortify sessions and
CSRF, Reverb, the production queue consumer, storage drivers and
operation leases. The checkout's production gate and configuration are
unchanged. There are no new dependencies. Only the external MTProto
boundary is synthetic for stress; the preceding live E2E fixture remains
separate. No real user files or production account are used.

### Encrypted transfer stress and worker recovery

Eight authenticated users configure independent vaults through real
HTTP. The unmodified client crypto module running in Node generates 45
128 KiB ROXIF001 ciphertexts with encrypted metadata and authenticates
and decrypts every returned ciphertext; the server does not receive
vault passwords or plaintext. Client HTTP concurrency is bounded at 16,
queue-consumer concurrency at four. QA-only limits are six files per
user by bytes, a 30-second worker lock/operation lease and 45-second
Redis reserved-job redelivery. The normal encrypted staging mode is
used. No timestamps are artificially advanced for crash recovery.

The first upload is interrupted by SIGKILL of the dedicated worker
before publication. Its reservation, lease and random_id are checked.
Recovery refuses to take the still-leased operation. Remaining uploads
are submitted while the worker is down. After the lock expires, the
replacement worker consumes the real Redis backlog and redelivered job;
the crashed operation completes on its second attempt with unchanged
random_id. Seven other uploads and seven corresponding downloads
encounter one synthetic network error each; failed partial downloads
are discarded. An injected ambiguous publication is retained for
review, not blindly retried or cancelled. Duplicate queue jobs are
dispatched while leases are held and the queue must drain.

| Check | Final encrypted stress result |
| --- | ---: |
| Active authenticated users/vaults | 8 |
| Ciphertexts submitted | 45 |
| Accepted / rejected by quota | 43 / 2 |
| Completed uploads / downloads | 42 / 42 |
| Ambiguous publication held for review | 1 |
| Duplicate deliveries injected | 170 |
| Distinct synthetic publications / duplicates | 43 / 0 |
| Peak simultaneous payloads | 4 |
| Concurrent preparation requests / unique operations | 126 / 42 |
| Returned ciphertext and authenticated plaintext digests matched | 42 |
| Cross-user download attempts denied | 42 |
| Expired download files removed by real cleanup command | 42 |
| HTTP requests measured (excluding login) | 539 |
| Stress interval / launcher wall time | 50.75 s / 57.48 s |

All 85 operation rows have terminal states: 84 completed and one
needs_review. No operation lease remains. The queue drains. Only the
uncertain upload's reserved 131072 bytes and staged source remain until
the synthetic sandbox is removed. Prepared-cache expiry is explicitly
aged for the cleanup test; recovery lease expiry is real elapsed time.

| HTTP request | p50 ms | p95 ms | max ms |
| --- | ---: | ---: | ---: |
| Upload | 130.6 | 158.5 | 172.4 |
| Prepare download | 80.5 | 116.3 | 156.2 |
| Download | 57.6 | 75.4 | 111.8 |
| Operation polling | 31.7 | 81.8 | 123.1 |
| Cross-user denial | 49.1 | 73.2 | 96.0 |

Observed queue peaks: ready 185, reserved 5, delayed 7 (independent
sampled maxima, not a simultaneous total). Sampled peak process-tree
RSS: Octane 282.8 MiB, PostgreSQL 228.6 MiB, Redis 14.9 MiB, Reverb
72.3 MiB and resumed worker 76.6 MiB. Peak CPU sample relative to one
logical core: 180.2%, 46.8%, 6.9%, 3.7%, and 50.9%, respectively.
RSS sums may count shared pages more than once, and sampling every
0.5 seconds can miss shorter peaks. These are local workload
measurements, not capacity guarantees or actual Telegram throughput.
The initial plaintext/synthetic baseline also passed; the reproducible
final runner uses actual ciphertext and the default encrypted staging.

### Real HTTP replay and quota races

Chromium uses the real browser crypto client with the normal
authenticated HTTP flow. Four concurrent HTTP races passed with four
Octane workers: six enrollment confirmations for each of two devices
(one 201, five 404 per device); six key accesses with one proof (one 200,
five 404); and seven requests competing for the last download allowance
(one 200, six 404). The download race includes two distinct valid
challenges/proofs bound to independent Fortify sessions; the second
session authenticates over real HTTP using a restricted QA-only helper,
not a shared browser cookie or fake session. The helper is restricted to
one isolated synthetic grant and a random QA token. Browser decryption,
independent copy, grant retirement, exact download_count=1 and no
remaining challenges all passed. Four file operations completed and
both private upload completion events arrived. Exit 0, launcher 13.38 s.

Regression: all 19 PostgreSQL primitive/action concurrency checks
passed again. The isolated browser/crypto regression passed 57 tests,
3884 assertions, two explicit live-only skips, exit 0. Both stress
modes refuse --live, syntax checks, Pint and git diff checks passed.
Successful sandboxes were removed; primary Octane and worker remained
active and were not restarted. No live QA publication journal exists.

### Remaining release coverage

This completes the bounded production-like P0 load/replay/recovery
scenario, not an exhaustive production capacity or security
certification. Sustained soak and higher user/file-volume testing,
concurrent live MTProto payloads, real deployed worker/systemd crash
recovery and default lease/retry timing, full collection/membership/
account lifecycle races, Redis/PostgreSQL outages, deployment TLS and
independent security review remain open. No production release gate
was relaxed. Do not extrapolate local HTTP latencies to internet or
Telegram transfer speeds.


### F.3.8 security regression

20 PostgreSQL primitive/action concurrency checks passed after adding a
real device-revocation race. A waiting quota charge and contact rotation
are blocked by the retirement transaction; both fail after commit (404
and 409), delivery material and challenges are erased, quota remains
zero and the retirement audit event is recorded once. This test uses
synthetic grant records but the actual device retirement action and
PostgreSQL locking. It does not open the production candidate gate.
32 isolated PostgreSQL HTTP feature tests (1009 assertions) and the
production-like HTTP grant race also passed.


### F.3.12 — Bounded failure injection and disaster resilience (2026-12-02)

Run:

```bash
python3 tests/Live/run-production-like.py --resilience
```

This opt-in variant of the real-service synthetic stress fixture refuses
live Telegram. It retains the private socket-only PostgreSQL/Redis
configuration, four HTTP workers, actual queue consumer, storage drivers,
operation leases, eight authenticated users and client-generated ROXIF001
ciphertext. Only the external Telegram payload boundary is synthetic.
No primary process, database, proxy or account is used.

The fixture obstructs the otherwise empty private upload staging path with
a regular file. The actual HTTP upload returns 500, with no committed file,
operation or quota reservation. After the path is repaired, upload succeeds.
An initial long-lived Octane run continued to fail after repair; refreshing
PHP's stat/realpath cache before storing a new upload resolved the observed
failure. This is a real filesystem path/write error, **not ENOSPC**. The
remote tool blocks mount operations needed for an independently sized
filesystem. No shared disk was filled.

At the pre-publication checkpoint, the worker and web process groups are
SIGKILLed. The database row, reserved bytes, original staged ciphertext and
random_id survive. Fresh leases are not bypassed. The disposable Redis
server is also SIGKILLed; with persistence intentionally disabled, its
replacement starts empty. HTTP is restarted and the synthetic users
reauthenticate. PostgreSQL is then stopped in fast mode while HTTP remains
up and the worker is down. The authenticated request fails with HTTP 500.
After PostgreSQL restarts, the same running web server reads the original
operation successfully.

The worker remains down while additional uploads are queued. After the
actual 30-second QA operation lease has elapsed, only the abandoned
fixture row's updated_at is aged by three minutes in UTC to exercise the
existing two-minute recovery cutoff without an extra wait. The recovery
command reconstructs its lost queue reservation, and the replacement worker
completes the same operation on attempt two without changing random_id.
An initial QA SQL age calculation used the database's local timezone;
the final fixture explicitly uses UTC to match Laravel timestamps.
Production lease and recovery timing is not changed.

Recovery command now continues processing later operations when one queue
dispatch throws, reports a failed command exit if any enqueue failed, and
logs only operation ID and exception class. Pending records remain eligible
for a subsequent recovery sweep after the existing age threshold. A
regression verifies that an earlier enqueue failure cannot prevent a later
ambiguous send from being marked needs_review. Another regression verifies
rollback of a failed staged upload and successful admission after repairing
the storage path.

Final run (exit 0, launcher 58.96s, measured stress 51.63s):

| Check | Result |
| --- | ---: |
| Users/vaults | 8 |
| HTTP staging failure | 1, rolled back |
| Accepted uploads / quota denials | 43 / 2 |
| Completed uploads / downloads | 42 / 42 |
| Ambiguous publication held for review | 1 |
| Duplicate queue deliveries injected | 170 |
| Distinct synthetic publications / duplicates | 43 / 0 |
| Peak simultaneous payloads | 4 |
| Prepare requests / unique operations | 126 / 42 |
| Ciphertext SHA-256 and authenticated plaintext matched | 42 |
| Cross-user download attempts denied | 42 |
| Prepared temporary files removed | 42 |

All completed operations and the uncertain operation reach their intended
terminal states; the queue drains and leases clear. The uncertain send's
reservation/source survives until the isolated sandbox is removed.
Targeted UploadFlowTest and OperationRecoveryTest: 20 tests, 94 assertions,
exit 0. No production service restarted. This is not a test of concurrent
real Telegram publication during a database outage, actual disk exhaustion,
power loss, or production systemd restart sequencing. The ambiguous send
fault is synthetic, not a second actual process crash after publication.
Production release remains blocked.
