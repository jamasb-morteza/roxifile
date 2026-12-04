# Sharing security review — 2026-12-04

Status: internal, scoped engineering review and regression candidate. **Not an independent penetration test or a production release approval.** All active tests used isolated databases, loopback HTTP services, synthetic files and dedicated authorized Telegram QA chats.

## Threat model and trust boundaries

Untrusted guests know or attempt to guess a share token; authenticated outsiders may supply arbitrary resource IDs; previously authorized recipients may race revocation, password rotation, file moves or quota exhaustion. The app owns authorization and accounting; the loopback worker receives short-lived HMAC capabilities and does not receive arbitrary chat IDs from the caller. Telegram transport does not establish application-level authorization. Encrypted content remains ciphertext on the server; independent cryptographic review is still required. A recipient can retain bytes already legitimately delivered. Host compromise, database modification by a privileged operator and compromise of APP_KEY are outside the current acceptance.

## Findings and remediation

| ID | Severity | Finding | Remediation / evidence |
| --- | --- | --- | --- |
| SR-01 | Medium | Public preparation checked authorization before acquiring the owner reservation lock; a waiting request could reserve storage after a committed revoke or folder move. | Owner -> share -> file locks; re-resolve and reauthorize before reservation; queue dispatch after commit. Real PostgreSQL revoke and move races return 404 with zero new operations. |
| SR-02 | Medium | Public share/owner management endpoints lacked consistent exception redaction and defensive response headers. Unexpected debug failures could disclose implementation details. | ProtectSharingResponse for full surface; generic 500 response, minimal log, noindex on public failures. Feature tests cover redaction and error headers. |
| SR-03 | Medium | Previously issued Worker download capability did not independently recheck owner deletion state; public shares likewise lacked a uniform deletion-state gate. | Reject deleting owners in public share resolution and worker lookup. Tests check deleting owner, trashed file, forged token, cross-file and cross-owner use. |

| SR-04 | Medium | Amp request concurrency limits released their slot on response creation, rather than at completion of long direct downloads. | Hold a per-worker and per-owner permit until response disposal, propagate busy status and Retry-After, close rejected and HEAD upstream bodies. Real loopback socket and Octane tests verify rejection, cancellation and recovery. |

## Retest evidence

- `php artisan test --compact tests/Feature/Files/FileSharingTest.php tests/Feature/Files/SaveSharedFileTest.php tests/Feature/Files/TelegramStreamDownloadTest.php tests/Feature/Telegram/TelegramDownloadStreamRangeTest.php`: 43 passed / 439 assertions.
- `tests/Concurrency/run-postgres.sh --http`: 203 passed / 4901 assertions, including existing workspace roles, ACLs, encrypted grant proof/replay, file requests, copies and playlists.
- `tests/Concurrency/run-postgres.sh`: 42 passed checks, including revoke and move fencing. Initial move case exposed a harness-only missing ModelNotFoundException-to-404 conversion; corrected and reran.
- `tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=direct-stream`: 1 test / 497 assertions, 1,048,689 ciphertext bytes, full/prefix/cross-block/suffix ranges. Dedicated IPC adapter obtains actual remote range bytes using bounded callbacks; the production socket/HTTP bridge and its streaming cancellation were not exercised end-to-end. Verified against checksum-validated prepared bytes. Confirmed QA remote cleanup.
- `python3 tests/Live/run-production-like.py --share-qa --live`: real Telegram 41-byte fixture, PostgreSQL/Redis/Octane/Chromium, owner/recipient/guest/outsider contexts, password, quota, revoke, navigation, attachment bytes and cache cleanup. Two real HTTP requests with unlocked guest cookies, cross-site Fetch Metadata and no CSRF token returned 419; normal preview then succeeded. This is a server-side forgery probe, not a complete cross-origin browser attack simulation.

- `python3 tests/Live/run-production-like.py --bridge-qa`: private real HTTP bridge, synthetic Telegram transport; full/range/HEAD, invalid capability/range, corrupt/truncated body and malformed length rejection; four simultaneous streams, 18 excess requests denied without upstream reads, disconnect propagation and permit recovery; exact single reservation under temporary quota, duplicate idempotency, 2/32 authenticated HEAD requests rate-limited with no payload reads. Focused PHP 48 passed / 471 assertions; Pint passed.

- Follow-up live cancellation: `--live --fixture=bridge-cancel` passed 1/14, actual dedicated IPC callback download through the real loopback Amp HTTP server; remote RPC settled on disconnect after 524,288 of 524,368 fixture bytes and the next verified range succeeded. Initial attempt failed on vendor PHP 8.5 WrappedCancellation deprecation; QA uses cooperative callback cancellation plus bounded serialized deadline instead. No production vendor patch; no assertion about bytes already fetched into Telegram buffers.
- Shared process-local bridge admission: six total, download/ upload/ music maxima 4/2/2, one reserved upload and music slot each, per-owner per-class cap 2; session-bound upload and response-bound download/music permits. Focused regression 144/2977, mixed-handler admission and synthetic real-service bridge passed. TUS part leases are independent.

- Global worker admission follow-up: shared weighted 12-unit budget across bridge, Redis and TUS with class headroom; queue/TUS alternating dispatch, bounded durable TUS width and drain. Private PostgreSQL HTTP 209/4970 and PostgreSQL/Redis process tests 3/25 passed; real HTTP synthetic bridge passed; eight-owner synthetic stress completed 42 upload/download pairs with 126 deduplicated prepare requests and crash/ambiguous-send fencing. Single-worker coordinator bounds only; no new live Telegram validation or independent pentest.

- Multi-tenant scheduling follow-up: bounded Redis lookahead with atomic native-format reservation, per-owner cap and aged/urgent priority, durable TUS owner ordering and combined bridge owner cap. Private PostgreSQL HTTP 211/4985, Redis/PostgreSQL process 6/54, focused 141/2775 and isolated bridge/stress passed. No live mixed-workload test or independent penetration test; large backlog cost and distributed scheduling remain open.

## Remaining release gates

Independent manual penetration testing with separate reviewer; dedicated Bot live QA; combined Octane/native MTProto cancellation, pre-first-byte cancellation and live proxy changes; sustained distributed abuse/resource pressure (repeated disk hashing, bandwidth, multi-worker/queue/TUS and bridge coordination); broad browser/security headers and gateway log/referrer review; independent encryption and key lifecycle review. Imported files with no original trusted checksum are observation-based, not proof of initial authenticity. No claim that critical/high findings are absent until independent review is complete. Keep SHARE-QA-03 open.
