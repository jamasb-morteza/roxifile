# RoxiFile Production Runbook

Operational guide for running RoxiFile in production. For architecture, read
`README.md`; for the source specification, read
`docs/Production Specification — RoxiTel Telegram Virtual File Manager.md`.

---

## 1. Processes that must run

RoxiFile uses the following supervised processes:

| Process         | Command                                        | Restart policy             | Notes                                                                                                                                            |
| --------------- | ---------------------------------------------- | -------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------ |
| Web/Octane      | `php artisan octane:start --server=frankenphp` | `always`                   | Never serve without opcache.                                                                                                                     |
| Default queue   | `php artisan queue:work --queue=default`       | `always`                   | Non-Telegram application jobs. Never consume the telegram queue here.                                                                            |
| Reverb          | `php artisan reverb:start`                     | `always`                   | WebSocket server for realtime events.                                                                                                            |
| Scheduler       | `php artisan schedule:work`                    | `always`                   | Runs cleanup, reconciliation, verification sweeps.                                                                                               |
| Telegram worker | `php artisan telegram:worker`                  | `always` (restart on exit) | Long-running MadelineProto runtime + `telegram` queue consumer. Single instance — a Redis runtime lock makes a second instance exit immediately. |

The Telegram worker must run on **exactly one machine** (per lock name
`TELEGRAM_WORKER_LOCK`). Web and Telegram must share the same private local storage on this single-server deployment. Multi-server file transfer requires shared storage and is not implemented.

### Worker supervision expectations

- The worker writes a heartbeat every ~15s to `telegram_worker_status`
  (singleton row id = 1). A heartbeat older than 45 seconds ⇒ the UI health strip shows the
  worker offline.
- If the worker exits, the supervisor restarts it. On boot it re-acquires the
  lock, re-registers the status row, and reconnects Roxi's session. Authorization readiness is reported after the runtime has actually started; accepting a launch request does not imply readiness.
- The worker logs errors via the application log channel and stamps
  `last_error` / `last_error_at` on the status row.

---

## 1a. Native TUS rollout and rollback

Native resumable transfer is still a gated candidate. See
[FILE-10F release checklist](FILE-10F-RELEASE-CHECKLIST.md) before enabling it.
Do not interpret a passing local rehearsal as production release approval.

### Upgrade order (operator-approved maintenance window)

1. Record the deployed revision, intended revision, feature flags, service
   topology and migration status. Check installed PHP extensions with
   `composer check-platform-reqs --no-dev`. Build from the reviewed lockfiles
   using the supported Node/Composer toolchain.
2. Keep the existing feature flags unchanged. Before an upgrade involving old
   reservation writers, isolate ingress at the deployment boundary; an old
   writer does not enforce the new database admission flag. Stop scheduling
   new work and allow active jobs to finish. Do not force-release an IPC/DB
   lease or stop the only recovery worker while an uncertain send is unresolved.
3. Quiesce web, scheduler, queue and Telegram writers for the consistent backup
   and schema change. Back up the application PostgreSQL database and the exact
   corresponding private spool, persistent application configuration/APP_KEY,
   and the separate Madeline state database/session store under access controls.
   A database-only restore cannot recover missing spool bytes or roll back
   Telegram messages. Never restore an old publication marker and blindly
   replay a remote send.
4. Apply the reviewed migrations with `php artisan migrate --force` as part of
   the coordinated deployment; verify `php artisan migrate:status`. The new
   admission column is additive and defaults open. If admission must remain
   closed, run `php artisan files:tus-admission pause` before exposing any new
   reservation writer. Do not serve new code against the old schema.
5. Refresh configuration/routes and start compatible services from the same
   revision. Verify `config:cache`, `route:cache`, the /up endpoint, Redis
   coordination, scheduler registration for `files:cleanup-resumable-uploads`,
   Reverb, Telegram authorization/heartbeat, owner isolation, and private
   storage ownership. Use service-specific stop/start commands from the actual
   deployment, not hardcoded paths from the example systemd units.
6. Confirm `php artisan files:tus-admission status --json`, validate a small
   isolated transfer and retained receipts. Reopen intake only after readiness
   checks pass and an operator approves. Keep V1–V3 and other experimental
   flags disabled unless their separate gates have passed.

### Drain, rollback and recovery

- `php artisan files:tus-admission pause` closes new native TUS reservations
  without changing existing ingress/retry/publication/recovery. It does not
  block legacy uploads. Refreshing the file manager can select the legacy path
  for new files; an already submitted TUS request is never silently replayed.
- Keep compatible workers and cleanup running while inspecting
  `php artisan files:tus-admission status --json`. A successful drain needs
  admission closed and no unresolved reservations, active leases or ambiguous
  publications. The aggregate counts overlap. A retained cleaned receipt
  does not prevent drain. Investigate `needs_review` and use the read-only
  reconciliation command rather than clearing checkpoints.
- Prefer rollback of feature activation over schema rollback. Do not start
  older code that cannot interpret existing generations/part ledgers.
  For a reviewed downgrade, first isolate all ingress and quiesce all writers
  and workers, verify backup and resolution of pending/uncertain work, and
  only then reopen the admission flag *while ingress remains isolated* if
  the reviewed migration downgrade requires it. Do not reopen public intake
  as a way to satisfy a rollback guard. Use the exact reviewed migration
  target; never run a broad batch rollback blindly.
- The admission migration refuses rollback if its singleton is missing,
  admission is paused, an uncleaned reservation exists, a lease is active,
  or publication remains uncertain. This guard is not a substitute for
  quiescing incompatible writers. After downgrade or restore, verify schema,
  receipts and external publication evidence before restarting compatible
  services. No automatic resend from restored data.

Local reproducible checks (private temporary services only):
```bash
tests/Concurrency/run-postgres.sh --admission-rollout
python3 tests/Live/run-production-like.py --tus-rollout
```
The second uses actual local PostgreSQL/Redis/Reverb/Octane and a synthetic
Telegram transport; it is not a production deployment or real Telegram test.

---

## 2. Roxi first-time login (one time, ever)

Roxi is the single shared MTProto identity all users store through (spec Rule 2 —
one Roxi session total).

1. Configure `TELEGRAM_APP_ID`, `TELEGRAM_API_HASH`, `TELEGRAM_ROXI_USERNAME`
   (and the `TELEGRAM_DB_*` block for the Madeline state database).
2. As a super admin, open **Settings → Telegram → Roxi Telegram account** and
   complete the sign-in (phone, code, and optional 2FA password). Confirm your
   RoxiFile account with its password or passkey when prompted. The login uses
   the same session store as the worker and CLI. Stop the worker first if the
   settings page reports that the session is busy.
   Alternatively, run `php artisan telegram:roxi:login` interactively on the
   server.
3. The session persists in the dedicated Madeline state store. Never delete it
   without planning a new login window: MTProto mode requires that session before startup. Bot-only mode is available when MTProto credentials are not configured.
4. Start `php artisan telegram:worker`. The health strip should show
   "Roxi connected".

The settings flow is restricted to super admins, requires recent RoxiFile
password/passkey confirmation, and serializes access with the worker's runtime
lock. Login codes and Telegram 2FA passwords are sent only for the active
request; they are not stored in RoxiFile's application database or logs. The
CLI command remains available for server-side recovery.

---

## 3. Session revoked / unauthorized alerts

Symptoms: `unauthorized`, `auth_key_unregistered`, `session_expired` errors on
the health strip or in `telegram_connection_attempts`.

1. Check `telegram_worker_status.last_error` and the worker log.
2. If Telegram revoked the Roxi session:
    1. Stop the worker (`supervisorctl stop telegram-worker`).
    2. Re-run the Roxi login (see §2).
    3. Restart the worker and confirm "Roxi connected".
3. If a **bot token** was revoked, update it from the Telegram Connections page
   (connection menu → update token). Tokens are stored encrypted; they are
   never displayed again.

---

## 4. Reconciliation triage (spec §43)

The scheduler runs two sweeps:

- `telegram:reconcile` — daily 03:30. Samples up to 100 uploaded files (oldest
  `last_reconciled_at` first, with an ID tie-breaker), asks the storage driver whether the Telegram message
  still exists, and flags mismatches in `files.metadata.reconciliation`
  (`{flagged_at, kind: message_missing}`). **It never deletes anything.**
- `telegram:verify-stale` — every 6h. Queues re-verification for connections
  with `last_verified_at` older than 24h (or never verified).

Triage for flagged files:

1. Find flagged files: the Files page shows an amber warning triangle and the
   health strip shows the count. Query:
   `SELECT id, user_id, name, metadata FROM files WHERE metadata->'reconciliation' IS NOT NULL;`
2. Confirm the message is really gone (check the Telegram chat).
3. If gone: delete the file row from the Files page (trash → purge). The
   Telegram delete of an already-missing message is a harmless no-op.
4. If present: clear the flag by re-running the reconcile sweep — an
   `exists=true` observation clears `metadata.reconciliation`.

Temporary Telegram faults never flag files. Unknown observations rotate the sample without clearing existing evidence. Bot API message existence is unknown; no fictional getMessages request is made.

---

## 5. Temporary files, Trash and operations

- Temporary files are private under `storage/app/private/telegram-upload` and
  `telegram-download`, shared by the HTTP process and Telegram worker.
- Ordinary Trash never deletes Telegram content. Active upload/copy transfers
  must finish or be cancelled first. Restoring keeps the real storage state.
  Folder deletion uses a batch ID; restoring a folder does not revive children
  independently trashed earlier. File names may repeat, as in the existing VFS;
  folder names remain unique among live siblings.
- Purge returns 202 while queued and 200 only when complete. Remote identifiers
  survive failures. Review/retry failures in Recent transfers; a failed physical
  deletion does not prove the content was removed.
- Encrypted uploads retain a private, SHA-256-verified source by default
  (`TELEGRAM_UPLOAD_RETRY_MODE=encrypted`). Set `all` explicitly to also
  stage plaintext uploads, or `stream` for the legacy diskless bridge.
  Retained sources count toward the per-user temporary quota
  (`TELEGRAM_MAX_TEMP_USER_BYTES`, default 2 GiB). The web process and worker
  need access to the same private storage. A failed transfer can be retried
  without resubmitting its body. The job starts the upload again from the
  retained source; it does not persist Telegram part offsets.
- Transient failures use `TELEGRAM_MAX_ATTEMPTS=5` total attempts by default,
  with exponential delays (5/10/20/40 seconds) and longer FloodWait delays
  respected. `TELEGRAM_TRANSFER_ATTEMPT_TIMEOUT_SECONDS=900` bounds Roxi
  MTProto payload calls, not every personal-session IPC call. An uncertain
  send is never blindly retried.
- Retained upload source copies are removed after committed completion.
  Failed uploads retain their source for the existing one-hour retry
  grace period. An expired or non-retained source requires a new browser
  upload, unless a known remote result can already be completed.
- Download preparation is a background job. Authenticated GET then serves the
  prepared file, with ownership checked for every Range request. A ready copy
  expires after 15 idle minutes; successful reads renew that window. Cleanup
  runs every five minutes, so expired bytes may remain until the next sweep.
  An HTTP transfer must finish within that inactivity window. Lost browser
  connections leave the copy available for resumption until expiration.
- HTML/SVG remain attachments. Raster images, PDF, small plain text (1 MiB),
  and supported audio/video use the same private prepared copy. Playback uses
  BinaryFileResponse Range support, not Telegram-to-browser diskless streaming.
- Recovery runs every minute for abandoned operations older than two minutes.
  Live leases and backoff timestamps are respected. A recorded upload result
  is reused; an interrupted send without a known result becomes `needs_review`
  and cannot be blindly retried or cancelled. Operators must inspect the chat
  and reconcile the outcome before releasing this retained record/source.
- Operation IDs correlate browser history and safe operation logs. Worker
  errors include a separate safe reference. Never paste sessions/tokens or
  unsanitized exception dumps into tickets.

## 6. Spec §58 constraint audit

Final constraints, item by item:

| #   | Constraint                                            | Status       | Where                                                                                                                     |
| --- | ----------------------------------------------------- | ------------ | ------------------------------------------------------------------------------------------------------------------------- |
| 1   | Laravel 13                                            | ✅           | `composer.json` (`laravel/framework` 13.x)                                                                                |
| 2   | PHP 8.5                                               | ✅           | `composer.json`                                                                                                           |
| 3   | PostgreSQL for application data                       | ✅           | `config/database.php`                                                                                                     |
| 4   | MySQL for MadelineProto persistence where appropriate | ⚠️ Deviation | PostgreSQL `roxifile_madeline` is used instead (decision #1, see below).                                                  |
| 5   | Inertia.js                                            | ✅           | `resources/js/app.ts`, all controllers `Inertia::render`                                                                  |
| 6   | Vue 3                                                 | ✅           | `resources/js/pages/**`                                                                                                   |
| 7   | Laravel Vue Starter Kit                               | ✅           | Base scaffolding (auth, settings, teams)                                                                                  |
| 8   | shadcn-vue                                            | ✅           | `resources/js/components/ui/**`                                                                                           |
| 9   | Laravel Reverb                                        | ✅           | `config/reverb.php`, Echo configured in `app.ts`                                                                          |
| 10  | Multiple Telegram accounts                            | ✅           | `telegram_accounts` table + `TelegramConnectionsPageController` (accounts stay internal)                                  |
| 11  | Multiple connections per account                      | ✅           | `telegram_connections.telegram_account_id` (no unique constraint)                                                         |
| 12  | Every connection has a chat_id after connection       | ✅           | `VerifyTelegramConnection` / `ReconcileConnection` stamp `chat_id` from driver verification                               |
| 13  | Bot connection                                        | ✅           | `CreateBotConnection`, `BotTelegramStorageDriver`, `tests/Feature/Telegram/BotConnectionTest`                             |
| 14  | Roxi shared account connection                        | ✅           | `EnsureRoxiAccount`, `StartRoxiProvisioning`, `RoxiTelegramStorageDriver`                                                 |
| 15  | Personal account placeholder                          | ✅           | `PersonalTelegramStorageDriver` (throws `PersonalTelegramNotAvailable`)                                                   |
| 16  | One persistent Roxi MadelineProto session             | ✅           | `telegram:worker` + `WorkerLock` (`app/Domains/Telegram/Runtime/*`)                                                       |
| 17  | Long-running Telegram worker                          | ✅           | `app/Console/Commands/TelegramWorkerCommand.php`                                                                          |
| 18  | No MadelineProto init on HTTP requests                | ✅           | Controllers only talk to Actions; MTProto lives in the worker (`RoxiRuntime`, tests assert with fakes)                    |
| 19  | Virtual filesystem                                    | ✅           | `directories` + `files` tables, `DirectoryPathService`                                                                    |
| 20  | Virtual paths in PostgreSQL                           | ✅           | `directories.path` (materialized path), `DirectoryPathServiceTest`                                                        |
| 21  | File tags                                             | ✅           | `tags`/`file_tags`, `app/Domains/Files/Actions/*Tag*.php`                                                                 |
| 22  | File descriptions                                     | ✅           | `files.description`, `UpdateFileDescriptionController`                                                                    |
| 23  | MIME-based file type                                  | ✅           | `FileType::fromMime` (content-sniffed MIME, never extension)                                                              |
| 24  | File rename                                           | ✅           | `RenameFile` + endpoint                                                                                                   |
| 25  | Directory creation/rename/move/delete                 | ✅           | `CreateDirectory`…`PurgeDirectory` + endpoints, `DirectoryActionsTest`                                                    |
| 26  | File move/delete/restore                              | ✅           | `MoveFile`/`DeleteFile`/`RestoreFile`, `DownloadDeleteTest`                                                               |
| 27  | File-to-account mapping                               | ✅           | `files.telegram_account_id` (Rule 8)                                                                                      |
| 28  | File-to-connection mapping                            | ✅           | `files.telegram_connection_id` (Rule 8)                                                                                   |
| 29  | File-to-chat mapping                                  | ✅           | `files.telegram_chat_id`                                                                                                  |
| 30  | File-to-message mapping                               | ✅           | `files.telegram_message_id`                                                                                               |
| 31  | Queue-based Telegram operations                       | ✅           | `TelegramOperationJob` on the `telegram` queue consumed by the worker                                                     |
| 32  | Reverb-based operation status                         | ✅           | `App\Domains\Files\Events\*`, `useTelegramEvents.ts`, `RealtimeEventsTest`                                                |
| 33  | Retry/idempotency                                     | ✅           | `ErrorClassifier`, `TelegramOperationJob` backoff + completed-op gate (`UploadFlowTest`)                                  |
| 34  | Temporary file in Phase 1                             | ✅           | `TelegramTempStorage` (private local disk, ULID names)                                                                    |
| 35  | Immediate temp cleanup after successful upload        | ✅           | `TelegramOperationProcessor::upload` deletes temp on success, `UploadFlowTest`                                            |
| 36  | Future diskless streaming TODO                        | 📋 Deferred  | README "Future TODO"                                                                                                      |
| 37  | Secure session/token handling                         | ✅           | Bot tokens encrypted (`Crypt`), Roxi credentials env-only, nothing secret in API payloads (`BotConnectionTest`)           |
| 38  | Proper Laravel Policies                               | ✅           | `app/Domains/*/Policies`, ownership re-validated per request (§37)                                                        |
| 39  | Tests for all critical flows                          | ✅           | 200+ tests: upload/delete/download lifecycles, VFS, tags/search, policies, worker status, reconciliation, realtime events |

### Documented deviations

1. **Madeline state store**: PostgreSQL (`roxifile_madeline`) replaces MySQL.
   MadelineProto's state store is DB-agnostic; PostgreSQL was chosen to match
   the application stack. The application never queries those tables
   (`config/telegram.php` `database` block).
2. **Broadcast queue**: worker-emitted events ride the `telegram` broadcast
   queue (`FileOperationEvent::$broadcastQueue`) so the worker itself pushes to
   Reverb without cross-process Redis fan-out (spec doc §4.2).

---

## 7. Local development quick start

```bash
composer install && npm install
./vendor/bin/sail up -d           # or configure .env manually
php artisan migrate
npm run dev                       # Vite
php artisan reverb:start          # realtime
php artisan queue:work --queue=default # non-Telegram jobs
php artisan schedule:work         # scheduler
php artisan telegram:worker       # Telegram runtime (Bot-API-only mode without MTProto credentials)
```

Without `TELEGRAM_APP_ID` / `TELEGRAM_API_HASH` the worker runs in
Bot-API-only mode: bot connections work end-to-end, Roxi connections report
"worker runtime not available" until `telegram:roxi:login` is done.

Automated tests never touch Telegram: `php artisan test --compact`
(sqlite `:memory:`, `Queue::fake`, `FakeTelegramStorageDriver`,
`Http::fake()`).

## 8. Configuration and managed deployment

Required MTProto values are `TELEGRAM_APP_ID`, `TELEGRAM_API_HASH`,
`TELEGRAM_ROXI_USERNAME` (without @), and `TELEGRAM_DB_HOST`,
`TELEGRAM_DB_PORT`, `TELEGRAM_DB_DATABASE`, `TELEGRAM_DB_USERNAME`,
`TELEGRAM_DB_PASSWORD`. Provision the dedicated PostgreSQL database first;
MadelineProto creates its own tables. Use `CACHE_STORE=redis` and working
`REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD` settings for shared ownership.
The supported queue name is `telegram`; reserve it exclusively for this worker.
Both operation and Telegram broadcast jobs explicitly use the Redis connection.
Bot tokens belong to encrypted account credentials, not a global MTProto token.
Reverb requires its normal `REVERB_*` / `VITE_REVERB_*` settings when enabled.

`docs/telegram-worker.service` is a template, not an installed service. Review its
Unix user, PHP 8.5 binary and working directory for the host. Bootstrap login as
that same Unix user, with private filesystem permissions (`umask 077`), before
starting the service. Ensure `storage/app/private/madeline` exists and is
accessible only to the service user. Login codes and 2FA passwords stay in the
interactive terminal, never `.env` or chat.

For a planned rollout, apply application migrations before restarting the worker
and reloading Octane. The new connected-Invite unique index deliberately refuses
existing duplicates: inspect and resolve them before migration instead of deleting
records automatically. Stop the Telegram service gracefully for code updates;
its consumer stops accepting new work and drains for `TELEGRAM_DRAIN_SECONDS`
(default 60). The supervisor's final stop deadline handles hung work; recovery
retains/revisits abandoned operations. Restart/reload web and Telegram separately.
Restarting Octane never boots a Telegram session. No live migration, service
installation, restart or Telegram login is part of this implementation delivery.

Operational defaults, not commercial plan promises:

| Setting                              | Default     | Meaning                                                            |
| ------------------------------------ | ----------- | ------------------------------------------------------------------ |
| `TELEGRAM_MAX_UPLOAD_KIB`            | 204800      | 200 MiB for MTProto connections; PHP upload/POST limits exceed this |
| `TELEGRAM_MAX_USER_BYTES`            | 10737418240 | Stored and reserved file bytes, including Trash                    |
| `TELEGRAM_MAX_TEMP_USER_BYTES`       | 2147483648  | Temporary bytes reserved per user                                  |
| `TELEGRAM_MAX_ACTIVE_OPERATIONS`     | 10          | Active transfers, including outcomes needing review                |
| `TELEGRAM_MAX_CONCURRENT_OPERATIONS` | 4           | Worker dispatch ceiling                                            |

Raise the application upload limit only together with the web server/PHP upload
and POST limits. Public Bot API uploads are additionally capped at 20 MiB here to
preserve downloadability. Telegram documents a larger sendDocument limit, a
20 MB getFile limit, and deleteMessage age/permission restrictions; verification
cannot promise future deletion. See the [official Bot API](https://core.telegram.org/bots/api#deleteMessage).

### Native tus personal IPC reconnect candidate

`ROXI_TUS_AUTO_RECONNECT_ENABLED=false` is the default.
Do not enable it outside isolated QA until the remaining live and
cross-process ownership checks pass. Automatic restart applies only to
temporary-part retries with current worker ownership and an idle
personal session; it does not restart the system Roxi daemon or replay
a publication. `session_busy` is a five-second deferral that does not
consume the network attempt budget; it can persist while another
download/stream or detached IPC future remains active. A failed
verification quarantines the session in the current worker. Review
sanitized failure diagnostics, preserve transfer checkpoints, and
drain active requests before a controlled worker restart. Never kill
a shared daemon or bypass the configured proxy to clear the state.
A worker restart is required for a config change.

#### Cross-process session fencing

The auto-reconnect candidate now adopts a persistent same-host
personal session fence. Before enabling for an existing account,
drain all old application workers/IPC clients and ensure its exact
personal daemon has stopped. All processes must use fencing-aware
code, identical session paths and the same private local filesystem.
Do not enable on an independently mounted/multi-host session layout.
Already adopted sessions remain fenced even when auto-reconnect is
turned off; new unadopted sessions retain the old path while off.

The owner-scoped sibling .roxi-owner.lock and .roxi-activity files
are permanent coordination state, not disposable caches. Do not
remove/replace them, reset a dirty marker, delete the vendor lock,
or copy session state over a running daemon. A dirty marker after
worker crash with a still-held vendor lock intentionally prevents
new RPCs and restart. Inspect the exact affected account and drain
or arrange a verified controlled shutdown of that daemon, then let
the new worker acquire ownership and recover from existing transfer
checkpoints. Do not send a duplicate publication or force-release
the reservation. A clean marker and released owner lock can permit
handoff without a daemon restart. No automatic force-stop of a
dirty live daemon, distributed multi-host fencing or protection
against independent uncooperative clients is claimed.

### Native tus publication retirement

Keep the documented Laravel scheduler running. The
`files:cleanup-resumable-uploads` command runs every five minutes and
can also be run manually, even when candidate flags are disabled.
It releases published spools only after durable publication and
safe disk retirement. Owner-authorized HEAD retains a lightweight
published receipt for the configured upload TTL (24h by default),
with `Roxi-Spool-Released: 1`. Receipt DELETE/expiry does not remove
the registered File or Telegram message. A disk/path cleanup error
retains capacity until corrected; do not manually delete DB rows
or recursively remove unexpected entries to bypass this safeguard.

Uncertain publication remains reserved even after expiry or
account deletion. Investigate with the original authenticated
destination and keep the write-ahead checkpoint. When the native
ingress/forward/publication and relevant encryption-mode gates are
enabled, the following operator command requeues only read-only
reconciliation of an eligible needs_review reservation:

```bash
php artisan files:reconcile-resumable-upload <upload-uuid>
```

No new sendMedia is attempted. If a unique message cannot be
verified, the reservation remains held for review; do not interpret
an empty search as proof of absence. Account final deletion waits
until native reservations are safely retired. Do not enable the
candidate gates solely to run this command before live QA.

## 9. Account deletion and retained cleanup failures

Account deletion immediately ends sessions and disables new requests. It records
`users.deletion_requested_at` durably and disables provisioning. The scheduler
runs `telegram:cleanup-accounts` every minute, removes active and trashed content
through the same durable purge workflow, and deletes the identity and exclusive
Bot credentials only after cleanup completes. Shared Roxi and other users' data
are preserved. A known sent-upload result is materialized before cleanup; an
unknown outcome keeps the account and evidence for operator review.

Use `php artisan telegram:cleanup-accounts` to inspect remaining account IDs and
continue cleanup. Fix the underlying authorization/service problem first, then
run `php artisan telegram:cleanup-accounts --retry-failed` for known failed
physical deletions. A previously cancelled purge is resumed by the irreversible
account-deletion request. Failures keep identifiers/credentials; there is no
automatic deadline that discards them and falsely reports successful deletion.

## 10. Offline checks and isolated concurrency tests

Normal PHPUnit uses SQLite and fake Telegram adapters/HTTP. It requires no real
Telegram credentials, OTP, or production data. Frontend event correlation uses
Node's built-in test runner (`npm run test:frontend`). CI installs locked
packages on PHP 8.5 / Node 24, builds, formats/checks, runs PHPStan, TypeScript and
PHPUnit, then runs process tests against disposable PostgreSQL 18 / Redis 7.

The process tests are opt-in locally:

```bash
ROXIFILE_PROCESS_TESTS=1 \
ROXIFILE_TEST_PG_PORT=55432 \
ROXIFILE_TEST_REDIS_PORT=56379 \
php artisan test --compact tests/Feature/Telegram/ProcessConcurrencyTest.php
```

They require a dedicated `roxifile_concurrency_test` database, create/drop only a
random schema, and use isolated Redis key prefixes. Override connection details
with `ROXIFILE_TEST_PG_{HOST,PORT,DATABASE,USERNAME,PASSWORD}` and
`ROXIFILE_TEST_REDIS_{HOST,PORT,PASSWORD}`. Never point them at application services.
They cover real queue redelivery, ownership fencing, bounded dispatch/drain,
parallel quota enforcement, concurrent Invite confirmation, yielding multipart
HTTP, and HTTP → separate worker → authenticated byte-for-byte download.

### Worker-wide transfer budget

`TELEGRAM_WORKER_TRANSFER_BUDGET=12` (range 5–64) sets the single fenced
worker's shared coordinator reservation budget. A bridge download, upload
session or music stream and a Redis delivery each use one unit; a TUS
forwarding window reserves up to its configured part width, further bounded
by the durable per-account/global lease limits. Each inactive class keeps
one unit of headroom. The six-slot bridge limit, 4/2/2 class caps, two
streams per owner per class, and `TELEGRAM_MAX_CONCURRENT_OPERATIONS`
continue to apply. Queue/TUS dispatch alternates when both are eligible;
with only one coordinator slot a waiting bridge upload prefers its queue
consumer. Bot-only mode uses one queue slot and no native TUS forwarding.

This budget is not a count of physical Telegram RPCs, sockets, or a
distributed limit. A bridge upload and its queue consumer each reserve a
unit, intentionally counting both resources. Unused provisional TUS width
is held conservatively through the window. Scheduler fairness is between classes and known job owners. The existing
Redis ready, delayed, reserved and notify keys are retained. The fair
selector examines the first 64 entries and a rotating window of up to
64 additional entries, prioritizes less-active owners and cycles owner IDs.
`TELEGRAM_MAX_QUEUE_PER_OWNER=2` (range 1–8) caps running Redis deliveries
per owner. Unknown/system jobs share a lane. Live bridge uploads may take
two successive turns before ordinary eligible work; interactive jobs age
back to FIFO after 30 seconds of visible wait. A user can hold at most
four combined bridge streams. These are bounded selection policies, not
hard wait-time promises; jobs already running are not preempted.

### Transfer monitoring

Super Admin > Settings > Connections displays worker capacity, Redis queue
depth, class reservations, admission pressure and a bounded fairness sample.
Apply both `2026_12_04_070000_add_resumable_tenant_dispatch_order` and
`2026_12_04_080000_add_transfer_snapshot_to_worker_status` before restarting
the updated worker. The latter is a nullable JSON column on the singleton
worker status row; each owned heartbeat replaces the snapshot. No queue
payloads, credentials or filenames are retained. The existing status API
returns detailed metrics only for super admins and is private/no-store.
The browser polls every ten seconds; offline/expired worker data is hidden.

Interpret free budget as unreserved coordinator units, not immediately
admissible sockets. TUS units are reserved parts, Redis units include
provisional reservations, and background capacity checks contribute to
backpressure counters. A queue depth of null means unavailable, not zero.
Job age includes retries; fairness is a bounded selection sample (up to
128 candidates, eight oldest visible owners), suppressed after 45s. A
sampled age of at least two minutes is a risk signal, not proof of starvation.
Counters reset on restart; history is retained independently of the worker.

### Transfer metrics history and alerts

Apply `2026_12_04_090000_create_telegram_transfer_metrics` after the two
previous scheduler migrations, build frontend assets and restart the worker
and web runtime gracefully. Ensure `php artisan schedule:work` (or a cron
invoking `schedule:run`) is active; a stopped scheduler cannot detect its
own outage. The minute command is idempotent and skips if its migration
is missing. Manual sample/prune commands:

```bash
php artisan telegram:transfer-metrics
php artisan telegram:transfer-metrics --prune
```

The history endpoint requires Super Admin and recent password confirmation.
Use 1-hour or 6-hour charts. A minute has at most one row; default retention
is 7 days (~10,080 rows), configured by `TELEGRAM_METRICS_RETENTION_DAYS`
(clamped 1–30). Hourly pruning deletes at most 2,000 expired rows.
No owner IDs, session data or queue command payloads enter history.

Rates derive from measured upload callbacks and successful completion,
committed TUS ACKs, verified prepared downloads and aligned direct-download
blocks. They are interval payload averages, not network throughput; retries
may repeat bytes and prepared completion can be bursty. Music and shared-copy
source downloads are excluded. Gaps or changed worker identity yield null
rates. P50/P95/P99 are upper bounds of a fixed histogram of selected Redis
job age since original creation, including delayed retries, since worker
start; unknown/overflow returns null. Not exact ready-list waiting time.

Three adjacent positive minute samples open an alert: offline, >=85%
utilization with ready backlog, sampled possible starvation, or >=5 Redis
retry deliveries/min. Missing metrics are unknown, not recovery. Open/clear
transitions go to Laravel logs; the dashboard shows current evaluated alerts.
No email/webhook delivery, distributed aggregation or scheduler self-watchdog.
Monitor the scheduler service separately if external availability matters.

### Adaptive resource management

Apply `2026_12_04_100000_add_resource_mode_to_telegram_worker_settings`
after earlier scheduler/monitoring migrations. Build assets and gracefully
restart updated worker/web services on deployment. Super Admin > Settings
> Connections > Worker resource policy selects Manual (default) or
Adaptive. After deployment, mode changes take effect at the next worker
heartbeat; no additional restart is needed. Proxy settings are unaffected.

Adaptive starts at min(8, configured hard ceiling), reduces target by
25% on classified network/timeout/flood/rate-limit faults (minimum 5),
and adds one unit at >=15s intervals only with successful transfers and
demand. PHP allocated memory >=85% of finite PHP memory_limit reduces
target; <=70% clears memory pressure. This does not measure host RAM/CPU.
Three network/timeout failures in 30s open the bulk circuit for 30s.
Known queued payload jobs are not popped while open, except an existing
bridge upload's drain; TUS/new bulk bridge admission pauses. Metadata/control
work and music remain eligible. Recovery uses a restricted coordinator
and part width, closes after two observed successes on heartbeat, and
reopens on failure. Account-specific flood waits do not globally open
the circuit. Existing streams and lease checkpoints are preserved.
Protected lanes may exceed the soft target but not the hard ceiling.
These are worker-wide coordinator reservations, not physical RPC counts
or an exclusive per-proxy probe. Use Manual to disable this policy.
Live tuning, route-specific isolation, and host-wide resource telemetry
remain separate operational work.

### Route-specific fault isolation

With Adaptive selected, payload transport failures are scoped to their
observed route rather than reducing the entire worker budget. Bot API
uses resolved proxy configuration, native Roxi/Invite uses its shared
session route, Personal isolates each account/configuration. Route IDs
are opaque HMAC prefixes; they do not prove which network component failed.
Three network/timeout faults in 30s open that route for 30s. Two successful
operations on that route after cooldown close it; a new fault reopens it.
New bridge admissions and known queued destination routes respect cooldown;
TUS skips blocked accounts and restricts recovering claim width to one.
Existing uploads drain; existing leases/checkpoints are not reset. Flood
wait/rate limit affects the account, not other accounts on its proxy.
The local admission cooldown is capped at 300s; per-operation retry dates
remain authoritative. DC redirects and authorization failures are not
proxy network faults. The existing DC pin and generation fences remain.

Settings > Connections > Transfer monitoring shows up to 32 observed
route states, account cooldown count and separate fault diagnostics.
Route/account cooldown state now persists in a bounded singleton table.
Manual mode bypasses adaptive route admission. Apply migration
`2026_12_04_110000_add_proxy_failover_and_route_health_state` before
starting updated services. In Settings > Proxies > Edit proxy, assign an
explicit Bot transfer fallback proxy (or None). In Adaptive mode only,
Bot file transfers can choose that one named alternate when the primary
circuit is open or a recovery operation is already in flight. The primary
is tried again after cooldown, one recovering operation at a time; two
successes close it. Account cooldown is checked first and never bypassed.
No fallback chains, automatic direct routing, or active-transfer route
switching. A selected client is pinned through getFile and download;
ambiguous sendDocument is still Needs Review, never replayed on fallback.

Route faults and recovery transitions persist immediately; other successes
and counts flush on heartbeat. History uses existing minute sampling and
retention, shows opaque route summaries and sampled open circuit count.
If persistence is unavailable, the worker retains local advisory state;
restart after fixing an initial read failure to restore durable state.
The state table is not a distributed ownership fence. No credentials enter
health history. Personal TUS shows advisory applied IPC settings fingerprint
and configuration match for up to five minutes, not actual socket routing.
For MTProto proxy changes, continue to use existing session restart/reconnect
procedures and preserve generation fences; automatic MTProto failover is
not enabled. Live fault injection, per-DC admission, source queue preflight,
music route feedback, polling failover and distributed health remain open.

### Experimental Personal MTProto session handoff

`ROXI_TUS_PERSONAL_PROXY_HANDOFF_ENABLED=false` is the default. Do not
enable on the main worker until independent-route, in-flight detection and
live failback acceptance passes. Bounded same-upstream relay QA passed.
With the flag and Adaptive enabled, the existing explicit named primary
profile's fallback is also authorized for Personal temporary-part transfers.
Only an already-owned, idle fenced session may initiate switching; mixed
account routes, direct fallback, outstanding native futures, music activity,
uncertain legacy calls, account cooldown and unresolved TUS publication
prevent it. Publication cannot initiate a switch. Failback is considered on
a later temporary part; a healthy fallback generation is not interrupted.
A 30-second local reconnect/handoff cooldown applies.

The worker first verifies the old session identity and settings, stages
only the approved Connection settings under the already-owned exclusive
idle fence, verifies the new route, explicitly serializes via IPC and
rechecks ownership and identity. The pinned MadelineProto daemon uses
persisted settings at startup, before constructor settings are applied.
The worker then detaches the old vendor client, waits for its destructor,
verifies the staged route through shutdown-only IPC, confirms vendor lock
release, starts the same session using the approved config, and checks
cached route/identity, live self and authorized DC before payload. A failed verification leaves a dirty fence and quarantines the
session. Route changes start a new Telegram generation and preserve
ingress offset and original digests; previously ACKed Telegram parts may
need replay. Do not manually clear fences or replay uncertain publication.
On cold worker restart, a live prior IPC is not attached with new settings
(the vendor constructor queues an update). Use existing verified dirty
recovery if eligible, or operator-confirmed graceful daemon shutdown.
Disabling the feature while a fallback session is still running may also
require controlled shutdown before returning to the primary. No automatic
central Roxi/Invite change, cold orphan alternate adoption, or guarantee
of availability for an unresolved channel. No changes were made to live
proxy settings or DC policy during candidate validation.

TUS selects the least recently dispatched owner before the oldest file
turn, using the indexed `telegram_dispatch_order` column. Apply migration
`2026_12_04_070000_add_resumable_tenant_dispatch_order` before starting the
new worker. It is additive, backfills approximate prior service history,
and does not change existing lease tokens. Existing durable lease fencing
and music-aware TUS adaptation are unchanged. Restart the worker gracefully
and clear/rebuild any applicable config cache to apply changes.

Run the isolated, synthetic upstream scheduler acceptance:

```bash
tests/Concurrency/run-worker-scheduler.sh
python3 tests/Live/run-production-like.py --bridge-qa
python3 tests/Live/run-production-like.py --stress
```

The first command launches private socket-only PostgreSQL/Redis and an
ephemeral loopback worker bridge; it never binds the normal bridge address.
The latter two use disposable real HTTP services and synthetic Telegram
transport. No production data or Telegram credentials are used.

Real Telegram roundtrip/login/restart smoke remains opt-in with a disposable
account/session and small test file. It was not performed using production
credentials. Browser playback/visual interaction is not covered by an installed
browser-test dependency; TypeScript, event contract and HTTP/Range behavior are
checked without adding dependencies.


## 10. Encrypted backup and disaster recovery (P0)

A PostgreSQL backup is a **catalog and authorization-state backup**, not
an independent copy of the Telegram content. A full disaster recovery
plan has separate recovery assets and owners:

| Asset | Protection and restore requirement |
| --- | --- |
| Application PostgreSQL database | Encrypted custom-format dump; retain schema, rows, sequences, constraints and migration version |
| Dedicated MadelineProto PostgreSQL state | Separate encrypted dump, captured consistently with private session files; treat as live account credentials |
| Private Madeline session files | Quiesced worker and IPC, private archive; never restore a socket/PID/lock file or launch a second copy of an active session |
| Installation secrets | Separately encrypted secret-manager/escrow export: APP_KEY, previous keys, stable ROXIFILE_OFFLINE_INSTANCE_ID, passkey user-handle secret, DB/proxy/API credentials, deployment settings; never put the unencrypted export alongside the database dump |
| User vault recovery kits | User-controlled, saved independently of the server; server stores wrapped keys, not a way to recover the master key by itself |
| Original file bytes | Independent, verified user-controlled content backup; database metadata cannot recreate deleted Telegram messages |
| TLS/ingress configuration | Document domains, origins, firewall, trusted proxies, certificate renewal and protected private keys; reissue certificates when appropriate |

The application key and offline instance identity are **not disposable**.
Changing APP_KEY can prevent credential decryption and changes offline
account scopes even if APP_PREVIOUS_KEYS permits old ciphertext to
decrypt. Keep the original account IDs and creation timestamps. A key
rotation needs an explicit compatibility/recovery plan. Preserve the
passkey relying-party origin and stable handle secret, too. Never store
raw vault passwords/recovery secrets in server backups.

### Backup procedure (operator-controlled)

1. Define RPO, RTO, destination, retention, recovery owner and independent
   escrow. Suggested starting point: daily encrypted backups, seven daily,
   four weekly and three monthly recovery points, with access-controlled
   deletion and more frequent backups if the required RPO is smaller.
   These are recommendations, not an installed schedule.
2. Quiesce writes and drain queue workers/scheduler and Telegram IPC.
   Record exact application revision, DB version and recovery watermark.
   Do not assume dumps of two separate databases are one atomic snapshot.
   Use an agreed maintenance window or coordinated snapshot/WAL strategy.
   Ensure no send is in an ambiguous publication state; preserve its
   record and required staged source separately when it cannot be resolved.
3. Produce separate PostgreSQL custom archives and encrypt with a reviewed
   backup recipient key. Keep private decryption keys in separate escrow.
   For example, on an authorized backup host with libpq service definitions
   and protected pgpass, and a verified GPG recipient fingerprint:

   ```bash
   set -euo pipefail
   umask 077
   # Set and validate these operator-specific values first.
   : "${BACKUP_DIRECTORY:?Set protected backup destination}"
   : "${BACKUP_RECIPIENT:?Set verified backup public-key fingerprint}"
   : "${PGSERVICE:?Select the intended read-only backup connection}"
   stamp=$(date -u +%Y%m%dT%H%M%SZ)
   tmp=$(mktemp "$BACKUP_DIRECTORY/.database-$stamp.XXXXXXXX")
   trap 'rm -f -- "$tmp"' EXIT
   pg_dump --format=custom --no-owner --no-acl |
       gpg --batch --encrypt --recipient "$BACKUP_RECIPIENT" --output - > "$tmp"
   test -s "$tmp"
   # Create a new filename; never silently overwrite an earlier backup.
   ln -- "$tmp" "$BACKUP_DIRECTORY/database-$stamp.pgdump.gpg"
   ```

   Use a separate service/filename namespace for the Madeline database.
   Protect the service definitions and credentials (0600); never use a
   connection URL with passwords in command arguments. No unencrypted dump
   should be written to shared temporary storage. Encrypt private session
   files and installation secrets in separate bundles with appropriately
   restricted recipients. The example is not a full scheduler or content
   backup implementation. Record encrypted archive checksums/size and
   signed inventory in an independently protected manifest; test actual
   decryption with the designated recovery custodian.
4. Store a copy off-machine in a separate failure domain (prefer immutable
   storage with separately controlled deletion). Check backup age,
   successful encryption, transfer, restore-test freshness and retention;
   an exit code alone is not proof of recoverability. Never automatically
   purge the sole known-good copy. Verify backup files are not included
   in public storage, Git, crash dumps, or external telemetry.

### Restore procedure: quarantine first

1. Stop/keep disabled the old and restored workers, scheduled jobs and
   outbound Telegram network access. Restore to a new private database
   with a new DB role, not over the primary database. Verify the target
   identity/host/database before every restore. Restore only trusted
   archives (SQL archives can execute code). Check backup manifest and
   GPG integrity before feeding the archive to pg_restore. For larger
   archives use a mode-0700 encrypted scratch volume or suitably sized
   private tmpfs; delete scratch plaintext after verification. Do not pipe
   unverified decrypted bytes straight into a live database.
2. Use pg_restore with --exit-on-error --single-transaction --no-owner
   --no-acl on an empty isolated target; provision target roles/grants
   separately. Match supported PostgreSQL/extension and application
   versions, then apply reviewed migrations when required. Restore
   installation identity from independent escrow. Do not start actual
   Madeline IPC until the authorized original is confirmed stopped.
3. Verify counts, checksums, sequences, owner-scoped records, encrypted
   credentials, vault wraps, user-held recovery credentials and sample
   independent file bytes. Validate a known offline recovery anchor and
   the original account scope. Repeat after restoring state files/database.
4. **Do not blindly trust authorization state from an old backup.**
   Restoring an older snapshot can resurrect revoked grants/devices/cards,
   reset quotas and undo account deletion or recovery-anchor revocation.
   Keep the candidate gate closed and all public share/request access
   quarantined until reconciled with independently retained post-backup
   revocation/deletion records. If trustworthy history is unavailable,
   fail closed: retire affected links/grants, revoke stale device/card
   trust and require new authorization. Preserve an audit trail. Do not
   silently reset download counts or re-enable retired identities.
   Previously downloaded plaintext cannot be revoked remotely.
5. Redis is ephemeral runtime state, not the source of truth for
   operations. Do not replay old Redis jobs, sessions, challenges, worker
   locks or leases from a snapshot. Reconcile pending/ambiguous Telegram
   sends with remote evidence; never retry an uncertain publication
   merely because a restored row says pending. Verify staging paths and
   hashes or require a new upload. Invalidate application sessions and
   outstanding challenges as part of planned recovery; verify any offline
   manifest recovery/revocation implications first.
6. Re-run security:preflight, verify permissions and ingress, TLS
   chain/hostname/renewal, Reverb origins, proxy forwarding, browser CSP,
   protected storage and session boundaries. Perform a staged read-only
   smoke test, then controlled reconciliation with the correct Telegram
   account before restoring writes. Measure actual recovery time and
   document missing content. Do not enable Encrypted Sharing publicly
   without the independent release review.

### Local log policy and access logging

Production defaults now use daily file rotation (14 files), warning level,
0600 file permissions and locked writes for Laravel single/daily/monthly
and TTS file channels. Existing explicit environment values override
defaults. Monolog's retention cleanup is opportunistic; single-file
logs, emergency fallback, systemd journal, Madeline and external logging
require separate operator retention and access controls. Use one
dedicated service identity, 0077 umask, mode-0700 private and log
directories; ensure the web and worker have the intended shared access.
Do not enable verbose upstream logging on sensitive request paths.
Do not automatically delete historical evidence; inspect and rotate
potentially exposed secrets through the appropriate owner.

Both Caddy templates replace the entire request URI in access logs,
rather than only one query parameter, because public link and receipt
tokens occur in path segments. Referer, Authorization, Cookie and
Set-Cookie fields are excluded; method/status/timing remain available.
This reduces URL-level troubleshooting detail. Apply equivalent policy
to the actual reverse proxy, CDN, APM and error logs; redaction of access
logs is not comprehensive telemetry sanitization. The static offline
entry receives HTTP frame-ancestors none and X-Frame-Options DENY in
addition to its meta CSP. The production sample's extra cleartext
all-interface port 8010 site has been removed; deployments depending on
it must migrate to the reviewed TLS ingress instead.

### Reproducible recovery drill

```bash
python3 tests/Live/run-production-like.py --backup-recovery
```

This opt-in mode refuses live Telegram and uses the existing private
PostgreSQL/Redis/Octane/worker/browser sandbox. After a successful
encrypted sharing/browser roundtrip and worker drain, it adds synthetic
encrypted credentials and a revoked offline anchor, dumps the real
application schema and a separate **synthetic** session-state database,
encrypts both with GPG AES-256, and encrypts the installation identity
with a different random secret. The small test archives are processed
in memory before restore; no plaintext dump file is written. Incorrect
passphrase, damaged archive and use of the data-backup key on the
identity bundle all fail. Both databases are restored into new databases
in the verified disposable cluster, never over the source. It compares
all table SHA-256 digests and sequence values, loads restored Laravel
models with recovered identity, verifies encrypted credentials, unchanged
vault/file metadata, retired grant and revoked anchor, and rejects a
wrong application key. This verifies recovery of the captured state,
not prevention of rollback to a stale backup. The private sandbox and
test archives are removed on success; on failure private diagnostics
are retained. No actual Telegram session, production database or user
file is backed up or restored. Production RPO/RTO and off-host escrow
still require a separate authorized drill.

The standalone live handoff fixture is:

```sh
python3 tests/Live/run-production-like.py --tus-proxy-handoff
```

It uses the dedicated QA session and two run-local TCP relay routes through
its configured SOCKS5 upstream. It cuts the primary only after one real
part ACK, explicitly injects the three route faults, and verifies actual
daemon replacement, new generation, full encrypted source digest and
remote download (no sendMedia). A successful run restores the original
QA proxy and stops the daemon. A failed run preserves private diagnostics
under its printed QA root. If boot fails because a serialized QA route
points at a discarded relay, restore only that exact authorized loopback
relay to the original QA upstream after confirming worker/QA ownership
locks and daemon state, then use verified dedicated QA-only recovery to
restore the original settings and stop the daemon; never edit serialized
auth state or clear fence markers. This fixture is not a production failover
procedure or proof of independent providers or mid-RPC fault detection.
