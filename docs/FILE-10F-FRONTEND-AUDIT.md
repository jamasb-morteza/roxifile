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

## Follow-up — checksum worker and OPFS copy optimization (2026-12-03)

Scope is limited to the browser TUS path. Other consumers of offlineSha256.ts, transport, worker processes, server contracts, and storage migrations are unchanged.

- Whole-source SHA-256 for TUS sources larger than 1 MiB runs in a dedicated module Web Worker using the existing incremental algorithm. Only the Blob snapshot is structured-cloned, never a full-file ArrayBuffer or vault key. Progress at bounded slice boundaries rechecks the account; abort terminates the worker immediately; errors, malformed replies, and 30-second progress stalls fail verification. If Worker is unavailable or its constructor throws, the existing bounded main-thread algorithm verifies every byte. No async worker-error fallback that hides a verification failure. Small sources still use native WebCrypto through the existing helper.
- A one-use WeakMap proof binds an exact Blob object to the complete digest, encrypted registration receipt ID and account/installation scope. It is minted only after a validated successful registration response, never persisted, and only skips redundant pre-copy hashing for a large registered ciphertext. Arbitrary/reselected sources still need a full pre-copy digest. The new OPFS snapshot is always structurally checked and fully hashed before its IDB pointer commits; on failure the previous verified source remains. The server validates the expected digest independently during its existing pipeline; a successful registration alone does not establish server-side integrity.
- File Manager switches to the committed, verified OPFS snapshot and disposes its original staging file before network upload. Resume still hashes the entire selected source, reconciles authoritative HEAD and uses SHA-256 for each PATCH (<=1 MiB). This removes a redundant scan and shortens duplicate file lifetime; it is **not** zero-copy adoption. Two files may still coexist while the recovery copy is being written.
- Browser tests exercise the worker itself (including termination, abort, scope revocation, absent/blocked constructor fallback and independent digest), actual registration-bound proof, corrupted replacement rejection, prior source preservation, account/installation fences and cross-tab locks. The File Manager regression also uploads a 33 MiB protected fixture, verifies no additional root staging file survives until PATCH, exactly one receipt-scoped OPFS file exists, then cancels. An older generic staging file may survive abrupt navigation before disposal; its safe scoped cleanup remains future work, not an unqualified claim of zero orphan files.
- 25 TUS unit tests passed (5 browser cases skipped in that invocation), 5/5 actual browser fixtures passed across Chromium and Firefox, final direct vue-tsc passed, isolated build passed and emitted a 3,012-byte tusChecksum.worker asset. No production deployment. Previous build warnings are unrelated.

### Local comparison (64 MiB plaintext source)

| Browser | Prior recovery save (ms) | Optimized recovery save (ms) | Observed reduction | Same-run main-thread hash (ms) | Worker registration hash (ms) |
|---|---:|---:|---:|---:|---:|
| Chromium | 2002 | 1040 | 48% | 811 | 820 |
| Firefox | 5484 | 3073 | 44% | 2324 | 2194 |

The earlier and later recovery-save samples are separate runs on the shared Omarchy machine, not a statistically controlled A/B. The paired hash measurements within the new fixture include registration mock overhead for the worker path and show similar algorithm speed; the worker's purpose is moving CPU work off the UI thread, not claiming a faster cryptographic algorithm. The benchmark includes no real network/Telegram transport. Independent hash and streamed plaintext checks passed at 16/64 MiB, with 17/65 bounded PATCHes. Browser tree RSS and event-loop measurements are noisy; no guaranteed memory or latency improvement is claimed.

Remaining: define account-scoped lifetime and cleanup for abandoned generic staging and logout retention, evaluate true zero-copy adoption only with a safe ownership/rollback contract and browser support, repeat 100/200 MiB measurements and release QA after D/G stabilize. No backend or production gate is closed by this work.

## Follow-up — scoped TUS browser storage lifecycle (2026-12-03)

Scope: the resumable protected upload staging path and existing offline logout policy. No D/G transport, queue worker, server deletion, proxy, database, schema, or production configuration changes.

- New protected TUS staging writes to `roxifile-tus-staging-v1/<installation>-<account>/stage-<uuid>`. A shared scope Web Lock and exclusive per-file Web Lock are held from before creation through writes, finalization and consumer disposal. Normal disposal is idempotent and releases the locks even if file removal fails. An abruptly closed tab releases its locks without requiring a shutdown hook. No keys or plaintext are written to this namespace. When OPFS is absent, the existing bounded in-memory encryption fallback applies.
- The scoped garbage collector runs after an authenticated recovery-list or transfer-list snapshot in File Manager, at most once per 15 minutes per mounted page. It uses nonblocking shared scope and per-file locks, verifies the current account/installation before deleting, skips locked/fresh/unrecognized entries, and removes at most 64 known orphan files aged at least 24 hours per sweep. Age alone is never permission to delete a live file. No background service worker or timer while the page is closed. Existing recovery OPFS orphan pruning stays separate; referenced recovery sources are not expired solely by age.
- Default logout (retain offline copies disabled) reuses the established account logout lock, pending marker and epoch fence. It aborts scoped uploads via the existing browser event, waits up to 10 seconds for cooperative staging/receipt/storage locks, erases the account's scoped temporary staging directory, TUS recovery IDB rows and recovery OPFS directory, plus its cancellation history, notice deduplication and browser notification preference. Local erasure does not send DELETE to TUS or cancel a server transfer. If exact ciphertext was erased, protected resume requires an independently retained exact source; re-encryption is not an equivalent replacement.
- Retained logout keeps scoped recovery receipts, exact ciphertext and transfer metadata/preferences alongside intentional offline copies. Temporary TUS staging is still erased. Read/write recovery requires fresh authentication; it is not exposed as offline reading. The retention UI now explicitly explains resumable upload recovery in English/Persian. This deliberately reuses the existing retain choice rather than adding another setting.
- Lock ordering is receipt lock before storage lock for normal completion, cancellation, and logout receipt removal. Logout does not hold a storage lock while waiting for a receipt lock. The account marker prevents new work while cleanup proceeds. Busy or failed storage cleanup rejects logout through the existing error flow instead of claiming erasure; cleanup is idempotent on retry, not an atomic transaction spanning IDB and OPFS.
- Development compatibility decision: old unowned root `roxifile-transfer-*` files are not migrated and are not guessed to belong to the current account. They may be cleared via site-data reset in the development browser after closing old tabs. This feature does not automatically delete them, because old builds do not hold the new locks. Generic download, encrypted sharing and non-TUS staging retain their prior behavior; broad lifecycle migration for those consumers is outside this TUS follow-up.

### Verification

Actual Chromium and Firefox fixtures verified aged live staging preservation, busy exclusive cleanup timeout, normal disposal, actual abrupt tab closure without disposal, fresh orphan preservation, aged orphan collection (synthetic future clock), unknown-entry preservation, other-account/installation isolation, retained logout and fresh sign-in recovery, default logout erasure of IDB and large OPFS ciphertext, and waiting for staging and receipt locks. The updated Chromium File Manager test also verified that a paused encrypted upload cooperatively releases staging on actual default logout and that the server reservation and committed offset remain unchanged (no DELETE). Existing 16/64 MiB digest/streamed plaintext, worker, recovery and manager regression scenarios passed. Five browser fixtures passed, plus a separate rerun of the expanded File Manager logout test. Final full non-browser suite: 275 passed, 20 browser-only cases skipped, zero failures. Direct vue-tsc and isolated Vite build passed. No live Telegram or production deployment.

Remaining release gates: D/G/F live QA, independent security review, larger 100/200 MiB measurements and optional true zero-copy adoption; generic non-TUS temporary storage lifecycle remains a separate enhancement. The current development user's browser storage was not reset or manually erased.

## Follow-up — in-place OPFS adoption and 100/200 MiB audit (2026-12-03)

This supersedes the earlier outstanding TUS zero-copy and local large-file benchmark items. Server/Telegram release gates remain open.

- For ciphertext larger than 32 MiB, a finished scoped staging Blob can transfer ownership to the recovery receipt in place. The writer registers the exact Blob in a private WeakMap and holds the staging scope/file locks through the adoption attempt. The one-use registered-source proof or a full source digest, structural header check, matching receipt, authenticated scope and unique stage reference are required before the IDB record commits. No second OPFS writer, file move, or duplicate-byte quota reservation is required. The source remains in the same scope-private staging directory, now owned by a recovery record's `stageFile` reference. This is application-level zero-copy persistence, not a claim about browser-internal buffers or upload I/O.
- Dispose releases the staging locks, but conservatively preserves bytes once an adoption attempt begins, including failed or ambiguous transaction outcomes. No recovery source is returned without a valid committed row and exact digest. A failed pointer write leaves an unreferenced stage eligible for aged GC; a committed pointer survives disposal. Existing arbitrary/reselected sources continue through the verified copy fallback; small recovery Blobs continue to use IndexedDB. No browser schema version change or legacy migration required.
- Garbage collection checks live staging locks and current scoped IDB references before removal. A valid referenced file never expires simply by age. Recovery read rejects malformed/duplicate pointers and fully re-verifies ciphertext; deleting a row cannot erase a stage still referenced by another row. Normal completion releases the adopted file. Retained logout clears only unreferenced temporary files; default logout preserves referenced files while draining receipt locks, erases scoped recovery records, and then clears the staging directory. No server cancellation. Lock acquisition for removal from inside the storage lock is nonblocking; GC/retained logout can safely take staging locks before reading references.
- Actual File Manager Chromium test pauses a 33 MiB protected upload, verifies exactly one new scoped OPFS file and a stage reference instead of a copied recovery file, reloads/unlocks, resumes the same reservation to completion, verifies exact registered SHA-256 and confirms file cleanup. Browser lifecycle tests cover failed IDB insertion and aged orphan collection, duplicate-pointer rejection/removal, retention and normal logout, other-scope protection, quota simulation, and no new Writer/quota check during adoption. Firefox initially failed in the corrupted-record fixture because a cloned small Blob was reused after its original IDB record was deleted; the fixture now materializes those tiny bytes before deletion. Firefox rerun passed. Production error handling also now supplies an explicit transaction error if the browser reports null and aborts on synchronous request errors.

### Local large-file performance

Opt-in sizes are 100 and 200 MiB; ordinary audit remains 16 and 64 MiB. All test inputs are synthetic, local to temporary browser profiles on Omarchy. Actual encryption, SHA-256, OPFS and IDB, mock registration/HEAD/PATCH and streamed decryption verification. The local mock ingress includes source re-verification and bounded checksummed chunks; it is not real server, network or Telegram throughput.

| Browser | Source MiB | Encrypt ms | Registration hash ms | Recovery save ms | Restore ms | Mock ingress ms | Stream decrypt + compare ms | PATCH count | Peak RSS delta MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| Chromium | 100 | 927 | 1244 | 22 | 1315 | 2386 | 1993 | 101 | 110 |
| Chromium | 200 | 1836 | 2505 | 17 | 2643 | 4733 | 3729 | 201 | 131 |
| Firefox | 100 | 716 | 3431 | 27 | 3479 | 5031 | 1450 | 101 | 200 |
| Firefox | 200 | 1396 | 7657 | 26 | 7511 | 10784 | 1643 | 201 | 269 |

All four cases used the same staged Blob and zero recovery-phase createWritable calls or duplicate quota checks, even with synthetic zero available quota. Ciphertext lengths were 104,859,264 and 209,718,464 bytes; max PATCH 1 MiB. Independent plaintext digest, full streamed decrypted bytes and exact ciphertext verification passed. Latest successful 64 MiB recovery save samples: 35 ms Chromium and 39 ms Firefox (prior copy-based samples 1040 and 3073 ms). These are separate-run observations, not a controlled statistical A/B. RSS is the sampled sum of browser process tree RSS, not transfer-only memory or a hard upper bound; shared pages may be counted twice. Larger files still incur hashing/encryption costs. Browser-internal physical storage/heap implementation was not measured.

Reproduce with one browser at a time (the test runner serializes the browser cases):

```bash
TUS_AUDIT_LARGE=1 CHROME_BIN=/usr/bin/chromium FIREFOX_BIN=/usr/bin/firefox \
  nice -n 10 node --test --test-concurrency=1 tests/frontend/tusAudit.browser.test.mjs
```

No real Telegram session, production service, database, migration, proxy or D/G backend changes. Generic non-TUS staging lifecycle, independent security review and live D/G/F benchmarks remain separate. No migration or manual deletion of existing developer browser data.

Final verification: the expanded serial Chromium/Firefox audit and three Chromium integration fixtures passed (5/5); the full non-browser frontend run passed 275 tests, with 20 browser-only cases skipped and zero failures. Direct vue-tsc passed. Isolated production build succeeded. No deployed assets were changed.


### QA scope update (2026-12-03)

Owner removed future 200 MiB performance benchmarks, including optional local browser measurement; the large opt-in browser fixture now uses 100 MiB only. Previously completed 200 MiB measurements above remain historical evidence, not a future release gate. Production file-size limits and functional boundary tests are unchanged.
