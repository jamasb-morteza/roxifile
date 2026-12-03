# FILE-10F — Frontend security and performance audit

Date: 2026-12-03. Scope: the existing RoxiFile browser transfer candidate, following e1dd8db. This is bounded frontend QA, not approval of the FILE-10F release gate.

## Isolation from D/G

All execution used temporary browser profiles, loopback-only Vite fixtures, mock TUS HTTP and synthetic sources on Omarchy. Browser tests ran sequentially at nice +10. No production service, PostgreSQL/Redis, Telegram session, proxy, worker, transport, configuration, migration, or deployed assets were changed. No worktree was created. Shared D/G work is excluded from this delivery.

## Findings and changes

| Finding | Resolution |
|---|---|
| A transfer panel could mount before the browser account scope was bound; a logout marker could precede the account/epoch change. An async refresh, action or notification might outlive the scope. | Gate the manager on the bound account and installation. Check active scope before/after list and mutation, before recording cancellation or claiming/sending notifications, and after notification permission. Revoke the page on pending logout, retained logout or scope invalidation. An old page cannot reactivate itself after the marker is cleared; reopen under a fresh authenticated page. |
| Pause while waiting for the recovery storage lock, digesting ciphertext or copying OPFS data did not abort that work. | Abort-aware storage lock, bounded digest/copy checks and IDB transaction abort. Save the minimal receipt before the cancellable ciphertext copy, keep prior verified data on failed replacement. This does not cancel Telegram forwarding. A pending /offline/scope verification may still take its existing bounded network timeout. |
| Recovery returned an entire stored receipt object; a malformed private-file pointer could refer to another record in the same scope. | Explicit receipt projection on read/write, reject invalid scope/digest identity, and require a canonical UUID-prefixed private filename belonging to the receipt before access or removal. Reject changed ciphertext by digest. |
| Large source verification repeatedly hashes the entire file. | Measured rather than bypassing integrity checks. Continue to require full-source SHA-256, 1 MiB PATCH checksums and HEAD offset reconciliation. See performance follow-up. |

## Browser QA

New test: tests/frontend/tusAudit.browser.test.mjs and its synthetic fixture. Chromium 158.0.8127.107 and Firefox 161.0.1 both passed. Each uses actual WebCrypto, IndexedDB, OPFS and two independent tabs of one private profile. Verified:

- 16 MiB and 64 MiB plaintext synthetic sources, real ROXIF001 encryption; 16 MiB uses IDB Blob and 64 MiB uses OPFS ciphertext. Recover exact ciphertext after disposing staging, verify bounded wire checksums and byte count; independently compare source SHA-256 against Node and compare every streamed decrypted byte to the known source.
- Reject plaintext persistence, sanitize injected receipt extras, reject a foreign receipt's OPFS pointer, preserve the rightful file when removing the malformed record, reject same-length corrupted ciphertext, and preserve the original verified source during simulated quota exhaustion and abort.
- Abort while waiting for the storage lock and during digest verification; release browser receipt lock and reject a competing tab with 423. Exactly one notice claimed across the two tabs.
- Separate account and installation scope; revoke an existing tab after account switch, reject source access/removal/notice, and clean all test recovery records/private files.
- Actual File Manager Chromium regression: pick/drop/multiple files, interrupted upload, pause/resume, protected metadata and ciphertext recovery, optional notifications, legacy path, pending logout revocation before account switch, no old-page reactivation, and subsequent account switch.
- Existing manager/RTL/theme/parallel display and browser reload recovery regression fixtures also passed in the preceding run. Unit TUS suite: 24 passed, 5 browser fixtures skipped, zero failures. Direct vue-tsc --noEmit passed. Git diff --check passed.

Reproduce (no application server required, one browser at a time):
```bash
CHROME_BIN=/usr/bin/chromium FIREFOX_BIN=/usr/bin/firefox nice -n 10 \
  node --test --test-concurrency=1 tests/frontend/tusAudit.browser.test.mjs
CHROME_BIN=/usr/bin/chromium nice -n 10 node --test --test-concurrency=1 \
  tests/frontend/tusUploadQueue.browser.test.mjs \
  tests/frontend/tusTransferManager.browser.test.mjs \
  tests/frontend/tusRecovery.browser.test.mjs
env -u CHROME_BIN -u FIREFOX_BIN node --test --test-concurrency=1 tests/frontend/tus*.test.mjs
node node_modules/vue-tsc/bin/vue-tsc.js --noEmit
```

## Local performance evidence

Successful run, milliseconds per stage (one sample per browser and size). Ingress includes full hash, checksummed PATCH and an in-page mock transport, not real HTTP/network throughput. Source input is a synthetic OPFS file, not persisted product plaintext. Decrypt uses bounded streaming; the ordinary decrypt path intentionally rejects buffering >32 MiB plaintext.

| Browser | Source MiB | Recovery | Encrypt | SHA-256 | Save receipt + ciphertext | Restore | Mock ingress | Stream decrypt + compare | Max sampled event-loop lag | Baseline / peak browser tree RSS MiB |
|---|---:|---|---:|---:|---:|---:|---:|---:|---:|---|
| Chromium | 16 | IDB | 155 | 220 | 277 | 191 | 356 | 295 | 16 | 1393 / 1518 |
| Chromium | 64 | OPFS | 603 | 824 | 2002 | 868 | 1625 | 1320 | 20 | 1440 / 1512 |
| Firefox | 16 | IDB | 144 | 587 | 812 | 627 | 882 | 238 | 102 | 1073 / 1412 |
| Firefox | 64 | OPFS | 450 | 2245 | 5484 | 2267 | 3275 | 501 | 36 | 1412 / 1504 |

Every PATCH <=1 MiB (17/65 requests); recovered ciphertext sizes 16,777,536 and 67,109,952 bytes. All independent digest and plaintext byte comparisons passed. RSS is a 250 ms sample of summed RSS of the isolated browser process tree (includes baseline and may double-count shared pages), not exact transfer-only heap, PSS or a bound on peak memory. Profiles were fresh per browser, not per size; browser caching/JIT/shared machine load can influence results. Event-loop lag is indicative, not a hard p99 guarantee. No A/B against backend modes and no speed claims for Telegram.

## Remaining release and improvement work

- **P0 after D/G contract stabilization:** run live end-to-end/real proxy, revocation/token expiry, worker recovery, quota/concurrent audio and 100/200 MiB release benchmarks, PostgreSQL safety and independent security review. Existing frontend tests are not a penetration test or proof of server authorization. Do not enable feature flags.
- **P1 frontend performance:** full-source hashing/copy dominates the 64 MiB preparation cost, particularly in Firefox. Evaluate a dedicated worker or reviewed streaming hash implementation and a safe OPFS staged-source adoption contract to avoid duplicate writes. Repeated exact-source verification is deliberate; do not skip it based on name/size/mtime. Repeat paired benchmark with process PSS/heap/storage telemetry and files near configured size limits after D/G performance runs finish.
- **Recovery/privacy boundary:** no plaintext source/key is stored by TUS recovery. Encrypted recovery, scoped digest/receipt and bounded notification/cancellation metadata remain local; they are not server history, and origin-level XSS or a compromised browser profile is outside this scope. Explicit logout retention/erasure semantics for recovery records need product-wide policy; do not claim that logout physically erases all storage. If a paused copy cannot be committed, the receipt remains but reload may require original ciphertext reselection. Browser storage eviction/unavailable Web Locks fail closed. Browser notifications require an active mounted page. Safari and mobile devices were not independently tested here.
- **Deferred test enhancements:** independent simultaneous browser processes with shared account via HTTP, abrupt full browser kill during OPFS commit, prolonged actual quota pressure, 100/200 MiB and repeated low-memory measurements; full release suite remains open.
