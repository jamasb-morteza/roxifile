# FILE-10F — Native TUS release checklist

2026-12-04 — implementation checkpoint; not authorization to deploy.

## Functional evidence

- [x] Native protected and plaintext ingress: owner isolation, exact-source digest, bounded PATCH, capacity reservation, stale browser scope and protocol validation.
- [x] Real PostgreSQL isolated HTTP suite: 124 tests / 2443 assertions; independent process concurrency suite: 27 checks.
- [x] Synthetic Telegram with real local PostgreSQL/Redis/Octane/Reverb: generation redirect, worker SIGKILL, uncertain publication reconciliation, concurrent cleanup and quota reuse.
- [x] Prior isolated live Auto DC matrix: 16/16 trials, 320/320 acknowledged parts and verified ciphertext/decryption/cleanup; speed conclusions deferred due to network variation.
- [x] Prior fixed-width parallel live crash and browser replay evidence (G.3.3–G.3.5); not evidence of sustained playback QoS or V3 live recovery.
- [x] Browser TUS source recovery and transfer manager checks in their documented Chromium/Firefox scopes.
- [x] Current-candidate small live publication crash recovery and exact remote cleanup: 1,048,689 ciphertext bytes, actual SIGKILL after send, automatic dirty IPC recovery, unexpired lease respected, one send and read-only search reconciliation, exact download/decryption and remote/local cleanup; exit 0. See 2026-12-04 functional evidence.

## Before external release

- [ ] Complete remaining bounded live adaptive recovery and actual browser playback validation; no claim that local V3 tests establish live behavior. Defer performance optimization and repeated speed matrices until reliable networking. Do not waive integrity, fencing or resource bounds.
- [ ] Verify remaining real TCP/SOCKS5 and proxy-change fault scenarios applicable to the current candidate; preserve prior evidence without treating it as validation of later changes.
- [ ] Review representative file resource bounds (spool quota, disk, memory, bounded request/part size). No new 200 MiB benchmark; choose bounded functional scenarios and existing evidence first.
- [x] Final bounded first-party security review of current TUS/DC/admission changes: prevent TUS domain-exception input flashing regardless of Accept header; redact offline account scope in both Caddy profiles (verified in a real local access log); hide cached DC for disabled/deleted connections. Locked Composer and npm audits exit 0 with no reported advisories. Full PHPUnit: 1,003 passed, 9 skipped, 9,400 assertions (exit 0). Focused security tests, PostgreSQL HTTP 128/2553, frontend 12/12, report tests 10/10 and Pint 41 files passed; local cached-service rollout/recovery/cleanup passed.
- [ ] Complete independent security review and resolve critical/high findings. First-party automated QA is not a penetration test.
- [x] Local deployment/rollback rehearsal: actual private PostgreSQL pre-admission schema upgrade preserves reservation/spool/sequence, pause survives reconnect, unsafe rollback refused, logical database backup/restore preserves all reservation fields and gate, safe cleanup/rollback/reapply preserves receipt. Cached configuration/routes, cleanup schedule and isolated Octane restart verified; synthetic worker publication recovery and drain passed.
- [ ] Review target-specific staging/deployment configuration and supervised service order, deployed toolchain, consistent encrypted backup/restore of database plus spool/session material, private storage persistence/permissions, TLS/proxy limits and log redaction. Local logical database restore did not restore the filesystem or Telegram state.
- [x] Durable new-reservation admission control: database capacity-row lock serializes pause/resume with creation; CLI status/pause/resume, owner UI banner and explicit HTTP 503 rejection. Existing flags, receipts and worker leases are unchanged. Legacy only for fresh selections after refreshed capabilities; no silent replay or downgrade.
- [x] Isolated real-service drain validation: current Octane HTTP workers observe CLI pause, reject plaintext/protected registrations, preserve existing PATCH and publication/reconciliation/cleanup. Exactly one synthetic message/file/operation after worker SIGKILL. Cleaned receipt does not block drain; explicit resume restores admission. PHP and browser tests verify retry and retained receipts. Local rollout/schema rollback rehearsal now passed; target-specific deployment remains open.
- [ ] Capture actual reviewed commit, build, migration and staging evidence; obtain explicit rollout approval.

## Admission and drain runbook

After deploying the new migration and compatible code to all reservation writers, use `php artisan files:tus-admission pause`, `php artisan files:tus-admission status --json`, and `php artisan files:tus-admission resume`. The singleton PostgreSQL row persists the gate across processes and restarts; it defaults open on migration, while existing feature flags still default off. Pause is not a worker stop and does not cancel transfers. A successful command commits the requested transition; status is a point-in-time aggregate. A drain is complete only while admission is closed, no uncleaned reservations/active leases/uncertain publications remain; cleaned receipts can remain. Counts overlap and are not additive. Investigate needs-review and expired/retiring uploads rather than force-release leases. Keep web/worker configuration consistent and the scheduler running. New selections on a refreshed file manager use the existing standard upload path; this is **not** a global upload shutdown. Already selected TUS cards or stale pages receive an explicit rejection without automatic fallback. Resume/retry of existing receipts remains independent. No restart is required to change this database gate once deployed.

Do not drop the migration while paused or unresolved reservations exist. Before a schema rollback, quiesce every writer and worker, resolve all reservations/leases, explicitly reopen the gate while ingress is isolated, and use only a reviewed compatible rollback; never reopen live intake solely to satisfy the migration guard.

## Operational guidance (after approval)

Keep native TUS, adaptive V1–V3 and automatic recovery opt-in until their corresponding gates pass. Auto media DC is the default; do not override account authorization. Keep web and worker configuration consistent. The default sequential fallback is not a substitute for settling existing parallel-generation reservations. Avoid rolling workers back to code that cannot interpret the durable ledger.

Monitor owner-scoped transfer states, generation changes, acknowledged cursor, retry schedule, publication state and bounded capacity. The Connections DC observation is advisory (TTL), not a route override. Track needs-review and retained spool quota; never log source bytes, credentials or protected metadata.

Use the scheduled files:cleanup-resumable-uploads command for safe retirement. For an eligible uncertain publication, files:reconcile-resumable-upload UUID schedules read-only lookup, not a resend. An operator must verify authorization and exact publication identity. Keep the spool and durable marker until resolution. No blanket delete or database edits.

**Current decision: NO-GO for public rollout.** Continue feature development and functional QA while remaining gates are open. See ROADMAP.md, ENCRYPTED-TELEGRAM-QA.md and RUNBOOK.md for evidence and operational context.
