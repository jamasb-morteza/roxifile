# RoxiFile — Roadmap & Feature Requests

Last reviewed: **2026-11-29** · Baseline: `ccc07f9` (main).

This is the living planning document for RoxiFile: the complete roadmap, implementation status, open feature requests, acceptance criteria, and release-validation debt. It consolidates the current working-tree README roadmap and the implemented features verified from repository history and targeted source inspection. The README is the public overview; use this file for detailed planning. This is a roadmap/backlog, not a replacement for the local per-issue tracker.

## How to maintain this document

- `[x]` = implemented; `[ ]` = pending; **partial** means only the described subset exists. Implementation does not imply production readiness.
- Priority: **P0** = next/highest implementation priority or release-blocking validation; **P1** = next milestone; **P2** = subsequent planned features; **P3** = exploration/future.
- Each request has a stable ID. Append new requests to the queue, with priority, scope, dependencies and acceptance criteria. Keep IDs when changing status; do not remove completed requests.
- When implementing a feature, update its checklist/status, reference the commit, add test evidence and record remaining limitations. Do not mark manual QA, external integration, or security review complete until actually performed.
- Existing tests are evidence for the behavior they cover, not proof of full end-to-end compatibility. Separate feature completion from release acceptance.
- Keep implementation work on the existing branch unless a new worktree is explicitly requested. Commit each coherent completed feature independently.

## Email delivery and collaboration access

- [x] **AUTH-01:** Native email verification, password-confirmed administrator manual verification, encrypted SMTP override and test email; verification middleware for workspaces, file requests and shared playlists. Public file links retain their existing access rules. Actual external SMTP delivery and browser QA remain to be validated.

## Future product separation (P3)

- [ ] **ARCH-01:** Separate RoxiFile and RoxiMedia into fully independent products, without a shared core. Deferred / low priority. See [product separation plan](PRODUCT-SEPARATION.md).

## Implementation snapshot

| Area | Implemented / verified in repository | Remaining / caveats |
| --- | --- | --- |
| Core file manager | Virtual nested folders; file CRUD, copy, move, trash, restore, purge; metadata and search; bulk operations; supported previews; transfer progress, cancellation and retry | More formats, versioning, duplicate cleanup, bulk and mobile UX improvements |
| Storage & identity | Shared Roxi/invite, bot and personal Telegram connections; multiple connections, connection limits, proxy CRUD and probes; worker status; authentication, roles and account security; English/Persian UI | Storage dashboard, reconciliation, backup, broader quota management |
| Offline storage | Browser-managed OPFS/IndexedDB copies, storage driver abstraction, registered local filesystem driver, localized storage settings, mixed-driver v3 catalog, preference-driven downloads, verified two-way copy migration, fingerprint reconciliation, encrypted local recovery manifests, selective foreground pin sync and storage budgets, encrypted bytes and metadata safeguards, offline player and chat music copies | Security hardening, headless Chromium/Firefox QA, streaming SHA-256 and synthetic large-catalog benchmarks implemented; manual/native-picker and independent release gates remain (P0 OFFLINE-08); separate native agent later |
| Tagging & organization | Advanced tags, categories, hierarchy, aliases, folder/file/music/playlist tagging, merge, bulk file tags, multi-tag modes, Tag Explorer, smart folders, saved searches and advanced condition builder | Duplicate-tag cleanup, stars/pins/custom metadata, automatic tagging; protected metadata remains client-side |
| Music & playlists | Chat discovery/sync/streaming; paginated chat playlists; manual/smart playlists, playlist folders, queue, visualizer, crossfade, offline copies, favorites, ratings, tags; collaborative playlists, member roles, follow/like, public discovery, opt-in guest listening, artwork, contributor-authorized track copies and smart snapshots | Canonical track identity, unified search/history, additional smart rules, artist/album pages, bulk cross-owner cloning, encrypted sharing and shared offline playback |
| Listening stats | Per-track play counts, actual playback duration, total plays and unique tracks on dashboard (both sources and authenticated shared playback) | More listening insights, completion/skip analytics; no historical duration backfill |
| Sharing & workspaces | Revocable links, verified-account recipients, password/expiry/limits, public page, Shared by me/with me; shared folder workspaces with six cumulative roles, delegated uploads, file editing, member management, comments, activity and unread indicators; public upload-only file requests with quotas, password, expiry and receipt status; independent recipient-owned file copies | Encrypted sharing, per-file comments, push/email notifications, delegated folder mutations, release validation |
| APIs and search | Existing authenticated web JSON endpoints, keyword filters and PostgreSQL trigram search | Versioned REST API, OpenAPI, scoped tokens, webhooks, native semantic/embedding search |

### Completed delivery history

| Commit | Delivery |
| --- | --- |
| 3683100, 42b4766, 114d999 | Connection/proxy CRUD, probes and compact UI |
| eb2b00c | MadelineProto log moved to private storage |
| d2522c6, 74aab33, 58b12e9 | Telegram chat music discovery, history sync, streaming and player UI |
| 35428c1, 3fc6efc | Visualizer redesign, saved preference, wave default |
| 586889d | Offline chat tracks and playlist browsing optimization |
| 28bb8c8 | Advanced tag metadata, Tag Explorer, AND/OR/NOT file filtering |
| c40573a | Hierarchical tags and safe reparenting |
| 119e263 | Folder tagging and tag-aware browsing |
| 2f9d2ef | Tag aliases and canonical resolution |
| 2fee9b4 | Bulk file tag removal and replacement |
| 9c8011c | Music and playlist tagging, smart tag filters |
| 73fe397 | Inline favorite and 5-star/10-point ratings for file and chat tracks |
| ff63c0d | Play counts and user listening-time dashboard |
| 724bfa2 | Smart folders and reusable saved searches |
| 9ad62f9 | Advanced saved conditions and sidebar navigation |
| 06d7aea | Secure file/folder sharing foundation |
| 5b6d908 | Bilingual in-app Markdown user guides and repository navigation |
| 278a344 | Shared folder workspaces, six roles, delegated transfers, membership, discussion and unread activity |
| 31a7d06 | Upload-only public file requests with atomic submission limits and private receipts |
| 74dacc0 | Secure collaborative playlist sharing, scoped playback, contributions, ordering, likes and follows |
| 3c29b87 | Independent recipient-owned file copies from authorized links and workspaces |
| b1823cf | Authenticated shared playback statistics |
| e4ea6f0 | Explicit manual snapshots of smart playlists |
| c65716e | Opt-in anonymous playback, cover management and Open Graph preview metadata |
| ccc07f9 | Contributor-authorized file and chat track copies |

## Prioritized implementation queue

The explicitly requested high-priority browser filesystem milestone remains P0. Security/QA gates below are required before declaring secure sharing production-ready; schedule them before public release, without marking them complete. Other priorities are proposed planning order, not fixed dates.

| Priority | Request / dependency | Status |
| --- | --- | --- |
| P0 | OFFLINE-01: offline storage abstraction | Implemented; real-browser v1 catalog upgrade and regression validation pending |
| P0 | OFFLINE-02: local filesystem driver | Implemented; native picker and persisted handle browser validation pending |
| P0 | OFFLINE-03: storage settings and UX | Implemented; browser UI validation pending |
| P0 | OFFLINE-04: download and playback integration | Implemented; native browser and checksum validation pending |
| P0 | OFFLINE-05: existing copy migration | Implemented; headless migration verified; native OS-picker QA pending |
| P0 | OFFLINE-06: reconciliation and recovery | Implemented; headless recovery verified; native directory and performance validation pending |
| P0 | OFFLINE-07: selective offline downloads | Implemented; synthetic catalog benchmark complete; manual pin UI and realistic workload validation pending |
| P0 | OFFLINE-08: browser local filesystem security and release validation | Code hardening, headless Chromium/Firefox QA, streaming checksums and synthetic 50k benchmarks complete; manual OS picker, Safari and independent review remain release gates |
| P0 release gate | SHARE-QA-01–03, WORKSPACE-QA-01, REQUEST-QA-01, COPY-QA-01, PLAYLIST-QA-01: browser QA, real Telegram transfers, independent penetration testing | Pending |
| P1 | SHARE-SEC-01: secure encrypted file/folder sharing | Partial: isolated A–E candidate, Phase F hardening, F.1 remediation and F.2 PostgreSQL transaction checks and F.3 worker integrity hardening implemented; release blocked by live encrypted Telegram QA, full integration QA and independent review |
| P1 | SHARE-SEC-02: preview/transfer semantics and recipient disclosure | Pending; existing enforcement in place |
| P1 | SHARE-03 / SHARE-08: workspace role and membership foundation | Implemented (278a344); release QA pending |
| P1 | SHARE-09: upload-only public file request links | Implemented (31a7d06); release QA pending |
| P1 | SHARE-10: authorized save-to-library | Implemented (3c29b87); release QA pending |
| P1 | SHARE-11: collaboration extensions | Pending |
| P1 | PLAYLIST-02–10: collaborative playlists, track copies, guests, artwork and smart snapshots | Implemented except full bulk cross-owner cloning and external preview/release validation |
| P1 | MUSIC-11: Media Player — Go to Page | Pending |
| P2 | Canonical music catalog, complete unified history and search; additional smart playlist rules | Partial |
| P2 | File content indexing, native embeddings / hybrid search | Pending |
| P2 | Versioned REST API and scoped credentials; automation and webhooks | Pending |
| P2 | Native sync agent (depends on API), WebDAV, PWA and RoxiFile Connect (v0.6) | Pending |
| P2 | Storage dashboard, backup/recovery | Pending |
| P3 | Social music | Pending |
| P3 | AI-assisted organization, version history, duplicate detection and music recommendations (v0.8) | Pending |

## Feature requests and release validation

### SHARE-SEC-01 — Secure sharing of encrypted files and folders (P1)

- [ ] **Status:** partial; cryptographic/device/contact trust foundations and an isolated encrypted grant authorization candidate implemented and tested. No encrypted file sharing is enabled outside isolated tests.
- **Current limitation:** files encrypted on the client cannot be shared; encrypted items are excluded from folder shares, shared playlists, guest streams and cross-owner copies. Existing sharing must not expose vault envelopes, keys or plaintext.
- **Design scope:** define recipient-specific client-side key exchange/wrapping, authenticated key identity and recipient verification, optional guest-link key delivery, protected metadata handling, expiry/revocation, recovery and key rotation. Do not send plaintext keys or decrypted metadata to the server, logs, analytics or Telegram. Do not implement a custom cryptographic protocol without security review.
- **Acceptance:** authorized recipients can decrypt only the explicitly shared content in their browser; unauthorized, expired and revoked access fails; encrypted bytes stay encrypted in transit/storage; guest and recipient access models have documented threat boundaries. Revocation blocks future server-mediated access but cannot revoke already copied keys or plaintext. Add negative, cross-user, recovery and browser compatibility tests.
- **Dependencies:** existing client-side vault/encryption architecture, secure key-management design, SHARE-QA-03 security review.
- **Additional playlist acceptance:** use a reviewed per-file content-key envelope for verified recipients, authenticate recipient device keys, deliver ciphertext through scoped access, decrypt only on the recipient device, and re-encrypt locally when making an independent copy into protected storage. Guest key delivery requires a separate explicit threat model. Never share a connection master key or enable plaintext server-side streaming as a shortcut. Keep all existing encrypted-track denial checks until this is implemented and reviewed.

**2026-11-30 — Phase A: isolated cryptographic foundation (not a release protocol)**

- [x] Derive and wrap only the existing ROXIF001 per-file AES-256 key; the connection HKDF master key and protected metadata key are not shared. No new file format, ciphertext upload, dependency or schema migration.
- [x] Experimental device key generation via Web Crypto RSA-OAEP (3072-bit modulus, SHA-256, exponent 65537), non-extractable private key, SHA-256 SPKI fingerprint, and per-file wrapping under a pre-verified recipient key. The experimental OAEP label binds instance, grant, owner, connection, file, recipient, device fingerprint and exact ciphertext header. This is not a standardized JWE serialization and is not an approved wire protocol.
- [x] Recipient-side non-extractable decrypt-only key and authenticated chunk stream, reusing the existing ROXIF001 chunk authentication. Reject changed scope, wrong device, malformed envelope, changed header, truncated/tampered ciphertext and cancellation. A successful chunk does not prove the whole file is intact; a complete copy must not be committed until EOF.
- [x] Evidence: 16 targeted Node tests passed (4 new and 12 existing encryption tests), including independent OpenSSL RSA-OAEP/HKDF verification; Chromium headless encrypted-media test passed with additional native Web Crypto recipient round trip and wrong-device rejection; 31 sharing/workspace/playlist PHP tests passed (704 assertions); TypeScript and production build passed. No production keys or user files used.
**2026-11-30 — Phase B1: owner-scoped device identity and management (experimental, not a key directory)**

- [x] Settings → Sharing devices. Bilingual UI with registration, complete SHA-256 SPKI fingerprint, locally present/missing/stale/revoked state, retry of unfinished enrollment, explicit revocation and local deletion. A replacement is a fresh key; register it and revoke the old device. There is no automatic restoration, escrow or migration of private keys.
- [x] Browser creates a non-extractable RSA-OAEP 3072/SHA-256 key pair and commits CryptoKeys to account-scoped IndexedDB before enrollment. Private keys are never serialized or sent to Laravel. Keys persist after logout; this is a personal-browser-profile feature, not a hardware-backed credential, and same-origin code/profile access can use keys. Clearing browser storage loses keys; recover by enrolling a new device and revoking the missing one.
- [x] Verified email, password confirmation within five minutes, web CSRF, throttling, mandatory current account-scope header, transactional per-user locking and canonical SPKI/RSA validation. PHP 8.5+ OpenSSL OAEP SHA-256 is required for enrollment; no SHA-1 fallback. Server issues a random 256-bit encrypted challenge; browser unwraps it as a non-extractable HMAC-SHA256 key and proves possession over challenge ID, scope and fingerprint. Server stores only the proof hash, binds it to the session and current password hash, expires in five minutes, consumes on accepted or invalid proof, and replaces unfinished challenges for the same fingerprint. Public keys are persisted only for own-account device inventory, not published for cross-user lookup; global fingerprint uniqueness prevents reusing active/revoked keys while their account record survives. Caps: 10 active, 10 pending and 100 historical devices per account; expired pending records pruned on enrollment.
- [x] Migration creates sharing_devices and sharing_device_challenges. No file grants, recipient key lookup, sender signatures, experimental content-key envelopes or server-side plaintext access are enabled. Existing sharing denial paths remain unchanged.
- [x] Evidence: five targeted HTTP tests / 115 assertions (auth, verified email, five-minute confirmation, malformed/weak keys, proof, expiry, replay, replacement, revocation, account/session scope); 40 selected PHP tests / 808 assertions including existing sharing/security regressions; native Chromium test passes Web Crypto proof against independent Node/OpenSSL RSA/HMAC and IndexedDB key reuse across tabs, wrong scope/device rejection and local deletion; TypeScript zero errors, Vite Plus build passed in 5.05s, Pint and git diff check passed. Local migration applied as batch 30. No actual user key enrolled by tests.
**2026-11-30 — Phase B2: recipient trust and signed distribution (review candidate)**

- [x] Settings → Trusted recipients, English/Persian. Private contact-card export/import; independent full SHA-256 verification code binds the instance/account, RSA encryption key, separate ECDSA P-256 signing key and random nonce. Local non-extractable signing keys and account-scoped IndexedDB pins, explicit per-device verification, revocation tombstones, no automatic replacement trust, independent pins for multiple devices and new-card recovery.
- [x] Owner opt-in exact-card status registry; no cross-user key directory or key lookup. Only the opaque digest is stored. Existing device registration, verified email, five-minute confirmation, CSRF, current account scope, separated rate limits and transactional compare-and-swap protect activation/rotation/retirement. Status requires exact recipient ID, RSA fingerprint and digest and returns only a boolean; replaced/revoked/stale/unverified/unknown cards are inactive. Status is advisory, not grant authorization. The UI checks the first ten pins on initial load/refresh; other pins can be checked individually.
- [x] Experimental compact JWS ES256 payload signing with independently pinned sender and recipient card digests and exact grant/file/owner/connection/header binding. Negative tests reject modified cards, signatures, wrapped keys, substituted pins and grant replay across scopes. No experimental file envelopes are persisted or delivered by real sharing routes.
- [x] Evidence: 3 targeted HTTP tests (61 assertions), 43 selected PHP tests (869 assertions), 28 targeted frontend encryption/localization tests, Chromium browser roundtrip with signing key persistence, pin isolation, replacement/revocation denial, multi-device and signed file-key opening, TypeScript and production build passed. No real user keys or files enrolled by tests.
- [ ] **Phase B2 release gate:** independent review of the protocol and encoding, remote identity proof, sender authenticity, status/grant atomicity, expiry, replay and key compromise/recovery; see [experimental protocol and threat boundaries](SHARING-TRUST.md). No public directory, grant activation, or ciphertext delivery until reviewed. Manual cross-user UI, Firefox/Safari and PostgreSQL concurrency QA remain pending. Local trust and status do not protect against malicious same-origin code or a malicious app delivery server.


**2026-11-30 — Phase C: explicit private file grants (isolated review candidate)**

- [x] Schema for immutable per-file/per-recipient-device grants, single-use device challenges and audit events. Owner-only creation/inventory/revoke; current verified accounts, independent contact card digests, registered RSA public keys and strict sender ES256 signature/scope validation. Snapshot binds source identity, locator, encryption header, size and checksum. No public/guest grants or plaintext metadata.
- [x] Recipient prepare/status/key/download authorization rechecks active sender/recipient cards, account scopes, immutable snapshot, expiry and transfer quota under ordered account/grant/file locks. Each operation requires its own two-minute RSA-OAEP/HMAC proof bound to session/password, grant, operation and exact device. Proof consumed before execution and reauthorization. Browser proof helper verified against independent Node/OpenSSL. No owner operation IDs or worker credentials returned.
- [x] Reuse prepared ciphertext only, verify header/size/SHA-256 through the same private descriptor, no Range or plaintext previews; charge one transfer at acceptance, no quota increment on key/prepare/status; erase envelope and pending proofs on owner revoke or source trash; restore cannot revive retired grants. Audit IDs/events only.
- [x] Evidence: 8 dedicated PHP tests / 244 assertions, 78 selected backend tests / 1325 assertions, 29 targeted frontend tests, TypeScript and production build passed. SQLite/fake Telegram queue/synthetic ciphertext used for HTTP tests, real encryption primitives tested independently. Migration applied as batch 32.
- [ ] **Phase C release gate:** [contract and threat boundaries](ENCRYPTED-GRANTS.md). Domain and route gate only permit explicit opt-in within isolated in-memory SQLite tests; no live file-key envelopes or encrypted sharing are enabled. Independent security review (including signed policy/snapshot, challenge protocol, replay, lifecycle and logging), PostgreSQL concurrency, real worker/browser integration and large-file optimization remain pending. Candidate caps: 64 MiB, 30 days, 1–100 transfers, 200 active/1000 historical grants per owner. No new dependency. Keep all existing deny paths until review.

**2026-11-30 — Phase D: protected metadata and presentation foundation (partial, review candidate)**

- [x] Explicit opt-in allowlist for name, MIME and description. Independent ephemeral HKDF sidecar master, ROXIF001 ciphertext and signed per-sidecar key wrapping; inner record binds grant and exact content header. No owner metadata key, tags, media fields or vault envelope shared. No server metadata sidecar persistence.
- [x] Browser presentation verifies exact scope and independently pinned cards, checks checksum and authenticates complete EOF before returning a memory-only plaintext Blob and selected metadata; bounded 8 MiB content and 16 KiB metadata; cancellation and caller-provided current authorization/account guard before and after. Inert text-only preview at most 64 KiB; independent destination-vault re-encryption helper returns staged ciphertext only.
- [x] Bilingual Settings → Encrypted sharing demo: synthetic document and disposable keys, simulated two-device selection, expiry/transfer counters, revocation, opt-in metadata, text preview, local download and verified independent copy round trip. Account change/unmount/cancellation clear stale state and release URLs. No real file, user vault, contact pin, upload or grant API is accessed. Phase C gate remains unchanged.
- [x] Five dedicated frontend tests cover selective disclosure, tampering, wrong device/scope, complete EOF, cancellation, current-guard rejection, safe preview, destination vault and simulated grant lifecycle. Chromium native browser cryptographic demo flow passed; 34 targeted frontend tests and 48 selected backend tests (1138 assertions) passed. TypeScript and production build passed (21.71s).
**2026-11-30 — Phase D integration (isolated review candidate)**

- [x] Mandatory ES256 manifest binds content header/checksum/size, exact envelope, both card digests, recipient scope, expiry and transfer limit, and optional encrypted sidecar presence/bytes/envelope. Server validates against authoritative source; recipient verifies against independent local pin before transfer. Migration adds two nullable columns, old unsigned rows fail closed, revocation/trash erase both.
- [x] Candidate-only /encrypted-grants/manage page, bilingual UI: owner-only source descriptor and local vault unlock, select account-scoped own signing card and trusted recipient device, explicit metadata selection, create, paginated owned/received inventory, revoke, separate proofs for key/prepare/status/download, bounded polling, authenticated EOF, safe local preview/download, cancellation/account-switch guard. Received inventory is discovery only; no owner vault or plaintext metadata delivered.
- [x] Independent Personal Library copy: recipient's own connected fully protected destination, locally unlocked vault, freshly encrypted bytes and selected metadata with opaque storage UUID; gated normal UploadFile reservation/worker bridge, recipient scope/ownership/mode checks under lock, status response. Not a cross-owner server copy. No plaintext upload or server-side decrypt.
- [x] Evidence: 87 selected backend tests (1476 assertions), 36 targeted frontend tests, Chromium native Web Crypto/IndexedDB integration using mocked HTTP transport (create, four proofs, open, copy multipart verification and account switch). See [integration contract and limits](ENCRYPTED-GRANT-INTEGRATION.md).
- [ ] **Phase D release gate:** [presentation and metadata threat boundaries](ENCRYPTED-SHARING-PRESENTATION.md). Integrated candidate is not production-ready: independent protocol review, live browser-to-Laravel/Telegram end-to-end QA, PostgreSQL concurrency, richer previews and large files, Firefox/Safari, recovery/rotation and production File Manager picker/navigation remain pending. Keep isolated test gate and existing deny paths until approved.


**2026-11-30 — Phase E: encrypted folder/workspace/playlist collections (isolated review candidate)**

- [x] Private candidate collection model for owned directory roots and ordered manual-playlist contributions; explicit reader/contributor membership and per-file entries. No membership-based automatic key publication, cross-owner wrapping, public/guest links or server decryption.
- [x] ES256 presentation v2 binds immutable collection, entry and both membership generations; v1 direct grants remain independent. Every grant creation, challenge and proof-gated access checks live collection, exact current member/contributor and source ancestry/manual playlist membership, in addition to all Phase C/D checks. Removal/rejoin cannot revive the old generation; source file/subtree moves and playlist removal retire entries. Retired-context grants fail closed; no recall of previously delivered data.
- [x] Bilingual gated collection management and contextual grant creation, member/entry removal and ordered received-grant filtering. Authenticated EOF before native local audio playback for explicitly disclosed allowlisted audio types. Existing protected independent copy reused.
- [x] Tests for explicit grants, context substitution/downgrade, cross-owner contribution denial, folder ancestry, member/contributor removal/re-add, source movement, playlist removal, positive proof-gated ciphertext download and default route denial. 117 selected backend tests (2122 assertions), 36 targeted frontend tests, native Chromium with mocked HTTP for collection-bound signed grant/open/copy flow, TypeScript and production build (6.14s) passed. Migration batch 34 applied; backend uses isolated SQLite.
- [ ] **Phase E release gate:** [collection model and limitations](ENCRYPTED-COLLECTIONS.md). Real existing workspace/playlist UI integration, recursive/batch grant UX, encrypted delegated uploads, richer media queue, large files, guest/offline sharing threat models, PostgreSQL concurrency, live worker/browser QA and independent security review remain pending. Keep all production deny paths and isolated test gate. Do not mark production sharing complete.

**2026-11-30 — Phase F: internal security review and release decision (NO-GO)**

- [x] Review A–E code and documented boundaries: vault/key derivation and authenticated EOF; device enrollment and contact pins; exact signed manifest, grant scope, proof lifetime/replay, recipient authorization, ancestry and contributor/membership generations; isolated copy/upload, cancellation and error paths. This is an internal code review, not independent cryptographic certification or penetration testing.
- [x] Harden the isolated gate: reject a SQLite URL override, mismatched resolved connection/driver, persistent main database or attached database. No new production toggle. JSON errors on sharing APIs avoid session flash of proof/envelope fields; unexpected errors expose a generic message, log exception type only, and receive private no-store/no-referrer/nosniff headers.
- [x] Fix one-time enrollment proof consumption when capacity changes after issuance. Reject trashed/purging/foreign/cyclic ancestor chains for direct grants. Lock live collection before grant row on access; verify active owner membership on collection access, recheck actor under lock for invitation/retirement. Explicit collection/member/entry retirement erases associated grant envelopes, manifests, sidecars and challenges, retains tombstones and records audit events; unrelated direct grants remain independent.
- [x] Abort stalled encrypted downloads via reader cancellation, check abort after reads/finish, reject invalid size. Replace flaky 300 ms fixed PBKDF2 failure wait in browser-copy regression with bounded wait for actual error state.
- [x] Evidence: full PHP suite 761 passed / 6496 assertions / 9 skipped, no failures (includes 29 targeted security tests / 837 assertions); Node content-encryption 13/13. Full frontend run 251 passed / 1 browser timing failure / 0 skipped; the failing browser-copy test passed on isolated rerun after the test wait fix. Chromium grant integration passed; extended Firefox grant integration + OPFS passed independently (both use real browser crypto/IndexedDB, mocked HTTP). TypeScript and build passed (7.07s).
- [x] Dependency audit on locked versions: npm audit reported zero known vulnerabilities. Composer audit reported 62 advisories across 15 packages (2 high, 2 medium, 1 low, 57 unrated; no abandoned packages). Examples: league/commonmark 2.10.0 high DoS advisory PKSA-m4t9-vsgq-8khn; symfony/http-foundation 8.1.6 high CVE-2026-108082; Laravel 13.30.1 low CVE-2026-128083; additional WebAuthn/COSE/PKI, Symfony and phpseclib advisories. Advisories are dependency-level, not proof that every affected path is exploitable in RoxiFile. Dependencies unchanged per project rules; audit must be rerun after approved patched upgrades.
**2026-11-30 — Phase F.1: dependency security remediation**

- [x] Approved targeted Composer update of all 15 advisory-affected packages with necessary transitive updates, using `--with-all-dependencies --minimal-changes` and the existing stable constraints. Laravel 13.30.1 → 13.44.1 (latest stable available in Composer registry at update time), 16 packages upgraded, two required transitive polyfills added, no package removed. Existing composer.json and npm dependencies unchanged.
- [x] Locked Composer audit: 62 advisories across 15 packages → zero advisories, zero abandoned packages. npm audit: zero known vulnerabilities. Package discovery, Composer validation and actual PHP platform requirements passed.
- [x] Full PHP suite: 761 passed, 6496 assertions, 9 skipped, zero failures. TypeScript and production build (6.26s) passed. All migrations already applied. No production sharing activation.
- [x] Full frontend suite: 251/252 passed, one Chromium Vault test failed only during temporary profile cleanup (ENOTEMPTY). Corrected teardown to check exit signal and retry transient removal errors; isolated rerun passed before and after the fix. Full suite was not rerun after the teardown-only correction. Chromium/Firefox grant tests passed in the full run. Octane reloaded and confirmed running on the updated installation.

**2026-11-30 — Phase F.2: PostgreSQL concurrency and transaction primitives**

- [x] Shared transaction primitives: ordered account locks, one-time proof consumption, conditional atomic quota charge with audit, bounded idempotent grant retirement. Reused by gated grant/collection actions and source trash. Invitation locks both accounts before the collection to avoid PostgreSQL foreign-key lock inversion; grant creation aligns collection-before-source lock order with access.
- [x] Standalone private PostgreSQL cluster runner: no TCP, isolated environment, actual database identity checks, synthetic fixtures and automatic cleanup. All migrations and unchanged Gate denial verified. PostgreSQL 18.7, separate PHP processes, actual contention confirmed using `pg_blocking_pids()`. All 14 checks passed, including replay, four-way quota contention, revocation, rollback, cross-contributor retirement, invitation FK ordering, expiry, source retirement between proof and delivery, and 105-row batch retirement. Repeated successfully after workstation reconnection.
- [x] Targeted Laravel regression: 37 tests / 866 assertions passed before final refinement. Full PHP regression after reconnection and final refinement: 761 passed, 6496 assertions, 9 skipped, zero failures (53.17s). Pint and git diff checks passed. See [concurrency contract and reproducible runner](ENCRYPTED-SHARING-CONCURRENCY.md). No new dependency, migration, production configuration or Gate change.
- [ ] **Remaining concurrency coverage:** shared transaction primitives tested on PostgreSQL; normal gated HTTP feature tests remain SQLite-only. Full PostgreSQL domain/HTTP race and stress coverage (including device rotation, actual collection membership changes, source movement and worker/account lifecycle) requires a separately approved integration design. Do not treat primitive tests as complete production validation.

**2026-11-30 — Phase F.3: Telegram end-to-end QA (partial; live transfer blocked)**

- [x] Read-only live preflight on the development workstation: Telegram Worker heartbeat fresh, Roxi MTProto connected, session loaded, successful operation within the previous day; anonymous loopback worker download request returned HTTP 401. One connected invite-method connection exists, with encryption disabled; no dedicated encrypted QA connection. No real user files, vaults, sessions or connection settings modified.
- [x] Harden prepared encrypted downloads: verify expected canonical ROXIF001 header, exact byte length and stored SHA-256 using a bounded stream before publishing a completed download operation. Failed integrity verification removes staged bytes, marks the operation failed and prevents new corrupted preparations from being served. Grant delivery still independently verifies the bytes before charging quota. Client-side authenticated decryption remains mandatory; the server does not decrypt.
- [x] New integration coverage: actual Laravel upload/worker/storage-driver roundtrip with test-generated two-chunk AES-GCM ciphertext, opaque upload name and protected metadata fixture; reject truncated, modified-header and modified-body downloads. Grant preparation executes the worker job instead of seeding a completed operation; corrupt bytes do not charge quota, re-preparation with correct bytes succeeds. MadelineProto network calls and upload bridge transport are mocked, and the database is isolated SQLite. Targeted regression: 99 passed / 1129 assertions, no failures. Pint and git diff checks passed.
- [x] Reproducible QA setup: read-only `php artisan telegram:encrypted-qa-preflight` checks fresh MTProto worker, two distinct verified owners and explicitly named empty protected QA connections with separate destinations; fails in production and when prerequisites are absent. Live preflight exit 1 (worker ready; both QA connections missing). Local fixture generator/verifier covers 0, 73 and 1,048,593-byte files and rejects modified downloads; no network or credentials used. Worker roundtrip extended to empty/small/multi-chunk valid AES-GCM files and real encrypted metadata, including EOF and metadata decryption in test-only fixture code. Preflight/roundtrip tests: 11 passed / 219 assertions; selected Telegram/Grant regression: 104 passed / 1225 assertions, zero failures. See [QA setup and runbook](ENCRYPTED-TELEGRAM-QA.md).
- [ ] **Real Telegram transfer gate:** provision separate, explicitly designated QA sender and recipient accounts/connections and private Telegram destinations, with protected encryption mode and fresh test-only vaults. Do not repurpose the existing unencrypted connection. On an approved isolated browser/Laravel/worker environment with the existing candidate boundary preserved, upload synthetic ciphertext (empty, small and multi-chunk fixtures), wait for actual operation completion, download from Telegram, verify ciphertext checksum and browser AES-GCM EOF, then exercise proof-gated share, revocation, retry, and independent re-encryption/upload/download to the recipient's QA vault. Confirm no owner keys or plaintext metadata reach the worker, verify cleanup of only the created test artifacts, and record actual Telegram outcomes. No live Telegram upload/download or live signed grant/copy flow was performed in this review. The already-running development worker was not restarted to avoid interrupting personal transfers. Restart it before testing new worker code. Existing cached preparations predate the new integrity check and remain subject to the independent Grant delivery check and expiry.

- [ ] **Release gate — blocked:** independent review of experimental crypto profile, device challenge/oracle, key recovery/rotation, signed snapshot/policy and trust model; full PostgreSQL action/HTTP concurrency and stress tests, live browser-to-Laravel/Telegram worker end-to-end QA, Safari/WebKit and larger-file tests, production UI integration, deploy-side proxy/TLS/CSP/logging review and independent penetration test. No release while high/critical risk remains unresolved. Do not enable encrypted sharing in production or present test-only candidates as production-ready.


### SHARE-SEC-02 — Preview semantics and transfer-limit UX (P1)

- [ ] **Status:** follow-up; current preview accounting is implemented in `06d7aea`.
- **Current behavior / inherent limitation:** preview and download each consume one transfer; preparation and status checks do not. Preview-only access is limited to supported safe formats, but recipients can save bytes they receive, capture the screen, or otherwise retain displayed content. There is no absolute prevention of copying.
- **Scope:** make the limitation clear in owner and recipient UI, improve remaining-limit feedback, review failed/partial transfer accounting and concurrency, and evaluate separate preview/download quotas only if the product needs them. Do not promise DRM or impossible anti-copy guarantees.
- **Acceptance:** accurate preview/download descriptions, consistent quota accounting under concurrent requests, safe format allowlist, no secret or owner API exposure, no count increment for preparation/polling, and explicit documentation of revocation/copy limitations.

### SHARE-QA-01 — Manual browser and end-to-end UI validation (P0 release gate)

- [ ] **Status:** not performed. Automated frontend checks and successful builds are not visual QA.
- **Scope:** use real desktop/mobile browsers (Chromium, Firefox and Safari where available); verify file/folder/collection share dialogs, copying links, password unlock, private recipient login, public navigation, pagination, safe preview/download, editing/revoke, expired/exhausted states, concurrent access, Persian RTL, English, light/dark mode and keyboard/accessibility.
- **Acceptance:** record browser versions, environments, test cases and results; resolve regressions and attach reproduction steps for any remaining defects. No real user secrets or production private files in evidence.

### SHARE-QA-02 — Real Telegram download integration (P0 release gate)

- [ ] **Status:** not performed; tests used the existing preparation pipeline and prepared test files/queue fakes.
- **Scope:** test with authorized test chats and actual worker downloads for supported Roxi/invite, bot and personal connections; small/large supported files, unavailable messages, disabled/revoked connections, queue failures, expiry, interrupted transfers, temporary storage and quota cleanup. Verify bytes/checksums, filename/content disposition and transfer accounting.
- **Acceptance:** documented real end-to-end downloads with expected bytes and authorization; no bypass via direct owner routes or worker endpoints; recoverable errors and cleanup demonstrated. Record provider-specific limitations.

### SHARE-QA-03 — Independent security review and penetration test (P0 release gate)

- [ ] **Status:** not performed. Automated authorization/throttling tests do not constitute a penetration test.
- **Scope:** authorized staging environment and independent review of IDOR/BOLA, nested-folder scope/move races, recipient account isolation, token entropy/storage/leakage, password brute-force and grant invalidation, CSRF, XSS/active content, cache/referrer headers, expiration, revocation, quota concurrency, abuse/resource exhaustion, worker authorization, secret redaction, and encryption boundaries.
- **Acceptance:** documented threat model and findings with severity, remediation and retest evidence; no unresolved critical/high findings before public production release. Review encrypted sharing design separately before enabling it.

### MUSIC-11 — Media Player: Go to Page (P1)

- [ ] **Status:** accepted; pending implementation.
- **Requested date:** 2026-11-30.
- **Problem / user value:** large music libraries and synced Telegram playlists require repeated previous/next navigation to reach distant pages.
- **Scope:** add only a compact numeric page input and a Go button inline in the existing Media Player pagination row, supporting Enter. Reuse the existing page indicators; do not introduce a separate row, toolbar, or dedicated label for Go to Page. Apply to paginated track lists where a reliable total page count is available.
- **Dependencies:** reuse existing pagination and authorized track queries; preserve current playlist, search, filters, sort order and selected page size.
- **Acceptance criteria:** jump directly to any valid page, including first and last; reject empty, fractional, non-numeric and out-of-range values; handle empty results and changing page counts gracefully; request only the target page for server-paginated lists. Navigation must not interrupt current playback, change the queue or reset playback position. Keep controls keyboard-accessible, responsive and localized for English and Persian RTL.
- **Validation:** automated pagination and input validation tests; manual browser checks with large synced playlists and active playback. No implementation or validation performed yet.

### Additional follow-up items from implemented features

- [ ] **ORG-QA-01 (P1):** Real browser QA for advanced tag dialogs, bulk editing, saved-search editor, advanced condition builder, sidebar navigation, pagination and protected metadata boundaries.
- [ ] **MUSIC-QA-01 (P1):** Real browser playback QA across file and chat sources, half-star controls, favorites, pause/seek/buffering/playback-rate/crossfade, offline event sync and listening totals. Confirm time accuracy under realistic playback conditions.
- [ ] **ARCH-QA-01 (P1):** Expand real PostgreSQL integration coverage for query plans, JSON rules, tag merge lifecycle, quota locking/concurrency and migrations; distinguish SQLite regression coverage from PostgreSQL-specific behavior.

### WORKSPACE-QA-01 — Shared workspace release validation (P0 release gate)

- [ ] **Status:** automated regression coverage passed; manual browser, live Telegram and independent security testing remain pending.
- **Implemented:** six cumulative roles; owner-selected folder and upload source; verified-account membership; manager cannot grant or remove manager/owner access; owner-scoped quota and worker operations; upload progress; nested resource ancestry checks; member removal and archive without deleting originals; workspace discussion, audit history and unread activity. See 278a344.
- **Current boundaries:** invitations grant immediate access to an existing verified account. Workspace members can see eligible files and existing workspace discussion history. Viewer supports safe previews only; downloader adds download, uploader adds upload/create subfolder, editor adds file rename/description/move within workspace/trash, manager adds lower-role member administration. Only the owner can change workspace settings/archive or manage managers. Encrypted or unavailable files are excluded. Delegated folder rename/move/trash, per-file discussion and external notifications remain pending. Public upload-only file requests are available separately to owners (SHARE-09). A transfer already reserved before revocation may finish; future access is checked again. Archive preserves originals and does not revoke independently created share links.
- **Acceptance:** run real browser tests for every role and role change, member removal, nested folder movement, expired/unavailable source, upload quota and progress, safe previews, activity and unread badges, Persian/English, dark mode and mobile. Run real Telegram upload/download checks and independent security review, including PostgreSQL locking and concurrent revocation. Validate against SHARE-QA-01–03.
- **Recorded automated results (278a344):** 8 workspace tests / 189 assertions; 173 backend regression tests / 1371 assertions (1 skipped); 128 frontend tests passed (7 skipped); TypeScript, Pint, local PostgreSQL migration and build succeeded; Octane reloaded. These are historical results, not independent validation.

### REQUEST-QA-01 — Upload-only file request release validation (P0 release gate)

- [ ] **Status:** automated tests passed; real browser, live Telegram and independent security testing remain pending.
- **Implemented (31a7d06):** verified owners create expiring public links with optional password, fixed owned destination folder and connected unencrypted upload source, file-count/per-file/aggregate-byte limits, revocation and submission history. Anonymous recipients can submit one file per request and receive an opaque receipt for safe status polling, without browse/download/delete privileges or owner credentials.
- **Current boundaries:** each accepted reservation counts toward the request limits even if storage fails or the file is later deleted; the owner can raise limits explicitly. An upload reserved before revocation may finish. Expiry/revocation or source unavailability can also prevent further receipt polling. Optional sender names are self-reported, not verified identity. The request destination is immutable; create a new link to change it. No encrypted destination, automated malware scanning, resumable guest upload or cross-reload receipt recovery is provided.
- **Acceptance:** verify guest upload and progress across browsers, password grants, expiry, revocation, file size/count/aggregate limits, owner quota, bot limits, owner submission history, independent receipt access, real Telegram storage and worker failure recovery. Review concurrent quota reservation on PostgreSQL, rate limits, abuse and denial-of-service controls, unsafe files and filenames, token/receipt leakage, upload body limits and credential isolation. Apply SHARE-QA-01–03.
- **Recorded automated results (31a7d06):** 9 focused tests / 127 assertions; 184 backend regression tests / 1520 assertions (1 skipped); 131 frontend tests passed (7 skipped); TypeScript, Pint, migration, build and Octane reload succeeded.

### COPY-QA-01 — Independent library copy release validation (P0 release gate)

- [ ] **Status:** implemented with automated authorization and fake-driver transfer tests; live Telegram and browser acceptance remain pending.
- **Implemented (3c29b87, ccc07f9):** verified recipients select a connected unencrypted destination, folder and filename; reserve recipient-owned copy operations with UUID idempotency, storage/temp quota, audit, scoped source grants and worker reauthorization. For playlists only a track contributor can enable permanent copies. Cross-owner file and discovered chat-track copies create new files; no source Telegram IDs or private metadata are exposed.
- **Boundaries:** each accepted share-link copy consumes a transfer even on later failure. Revocation or consent changes are rechecked before download/upload; already sent bytes and completed copies cannot be recalled. No encrypted destinations, bulk folder copy or full cross-owner playlist clone. Chat tracks use size/peer/message validation and do not have an existing content checksum.
- **Acceptance:** controlled real Telegram source/destination tests, failure and retry, destination quotas, cancellation, concurrent reservations, source removal, permission revocation, browser destination UI and independent security review.

### PLAYLIST-QA-01 — Shared playlist release validation (P0 release gate)

- [ ] **Status:** automated backend regression passed; full Chromium regression has failures, and manual visual QA, live Telegram and independent security validation remain pending.
- **Implemented:** original collaboration (74dacc0); authenticated listener statistics using existing playback events (b1823cf); smart playlist manual snapshots (e4ea6f0); owner-managed resized/re-encoded JPEG covers and opt-in anonymous player with Open Graph tags (c65716e); contributor-controlled independent per-track copies from both file and chat sources (ccc07f9).
- **Current boundaries:** up to 1,000 eligible references; smart publication creates a separate manual source snapshot and does not follow future rule matches. Original encrypted content stays excluded. Guest access defaults off, requires non-private visibility and explicit consent for guest contributions. Expansion to guests or broader visibility is blocked while other users' contributions remain. Artwork is public only for guest-enabled access; Telegram may retain cached previews. Authenticated shared playback contributes to dashboard stats; guest playback has no personal account and offline event retry/history views are not unified. Independent track copies require contributor consent (unless copying own track), not simply listening permission. Full bulk cross-owner cloning, encrypted sharing, offline shared playback and synchronized listening remain pending.
- **Acceptance:** verify cover/guest rendering, external Telegram preview, desktop/mobile and playback/range controls, private/member/guest boundaries, source changes, consent and quota checks, concurrent ordering and copy grants, abuse/resource exhaustion, source credential isolation and encryption boundary. Perform independent penetration testing and live Telegram transfer/playback tests before release.
- **Recorded automated results (ccc07f9):** 238 backend tests passed / 2669 assertions (1 skipped), TypeScript, Pint, PostgreSQL migrations, production build and Octane/Telegram worker reload succeeded. Chromium frontend run: 143 passed, 4 failed, 0 skipped. Failures: browser snapshots stream download; encrypted browser copy UI query selector; media viewer chat-track count timeout; protected metadata rename UI timeout. These are unresolved; regression attribution has not been established. Do not claim browser acceptance or real Telegram transfer validation.

### Last recorded sharing validation

At 06d7aea: 6 focused security/feature tests passed (106 assertions), 165 backend regression tests passed (1 skipped, before final focused refinements), 124 frontend tests passed (7 skipped), TypeScript and Pint passed, migration applied on local PostgreSQL, build succeeded, Octane running. No manual browser QA, real Telegram transfer validation or independent penetration test was completed. These are recorded historical results, not a new test run.

## Full roadmap by area

**A self-hosted alternative to traditional cloud drives, with a Spotify-like music experience and an API-first foundation.**

The goal is to make Telegram-backed storage useful as a complete personal cloud drive: store and organize files, share them securely, find information through tags and semantic search, and automate everyday file workflows. Alongside that, bring a Spotify-like experience to your own music collection. Telegram remains the storage layer; RoxiFile owns the interface, metadata, permissions, discovery, and automation. Your files and music should remain under your control whether you use the browser, a mobile client, a Telegram bot, or your own scripts.

The checklist below reconciles the README roadmap with the implemented code and commit history. Checked items mean implemented, not independently security-audited or released; unchecked items are pending, including explicitly marked partial work. Milestones are planning targets, not published release claims.

| Milestone | Focus |
| --- | --- |
| v0.2 | **P0: Local filesystem offline storage**, advanced file tagging, smart folders, unified music library and metadata |
| v0.3 | Secure file/folder sharing, shared workspaces, playlist sharing and collaboration |
| v0.4 | File content indexing, native embedding search, music discovery, artists and albums |
| v0.5 | Versioned REST API, file automation, Telegram inbox and integrations |
| v0.6 | Desktop synchronization, WebDAV, PWA and RoxiFile Connect |
| v0.7 | Storage management, backup and recovery, social music and listening insights |
| v0.8 | AI-assisted file organization, version history, duplicate detection and music recommendations |
| v1.0 | Stable, secure, API-first self-hosted platform |

### P0 — Local filesystem offline storage (next implementation priority)

Allow users to keep offline files and music in a real, user-selected directory using the browser File System Access API. Preserve the current Origin Private File System (OPFS) implementation as the default until a user opts in, and as the fallback for browsers without external directory access. No native installation is required for this milestone.

Implementation order:

- [x] **OFFLINE-01:** **1. Offline storage abstraction:** refactor the existing `resources/js/lib/browserDownloads.ts` storage operations behind a common client-side interface for capability detection, reading, streamed writing, listing, validation, deletion and cancellation. Keep IndexedDB as the account-scoped metadata catalog; version its schema and preserve existing OPFS copies, account guards, locks and encryption metadata.
    - **Delivery:** `feat(offline): abstract OPFS storage driver` (this implementation commit). `resources/js/lib/offlineStorage.ts` defines the driver and account-scoped directory contracts; `browserDownloads.ts` remains the existing facade and catalog coordinator.
    - **Compatibility:** IndexedDB v2 adds `storage_driver: opfs` to v1 records in the upgrade transaction, retaining keys, paths, encrypted metadata and existing OPFS bytes. New writes are staged under unique paths; account guards, Web Locks, cancellation and logout cleanup remain in the facade. OPFS was the only registered/default driver at delivery; OFFLINE-02 registers a second driver without changing the default. Explicit TypeScript imports are enabled for native Node frontend tests.
    - **Automated evidence:** 144 frontend tests passed (8 skipped, 0 failed; baseline 139 passed), including five new driver tests for account isolation, streamed size checks, cancellation, capability checks, quota failure and opaque bytes. TypeScript diagnostics match the baseline exactly (15 existing TS2339 errors in `resources/js/pages/telegram/Connections.vue`).
    - **Validation at delivery:** the real Chromium v1-to-v2 upgrade test was added but not executed at that stage. See OFFLINE-08 for later browser results. Run the browser suite, including encrypted offline copy and reload tests, before release; reload old tabs when deploying the v2 catalog. The local filesystem picker is implemented in OFFLINE-02; data migration between drivers remains pending.
- [x] **OFFLINE-02:** **2. Local filesystem driver:** feature-detect `showDirectoryPicker()` in a secure context, request read/write access from a user gesture, persist directory handles in IndexedDB and check permissions on reuse. Scope all operations to an app-managed subdirectory and account; never trust raw paths or overwrite unrelated user files. Keep OPFS available when the API is unsupported or permission is unavailable.
    - **Delivery:** `feat(offline): add local filesystem storage driver` (this implementation commit). `localFilesystemStorage.ts` registers the local driver, detects secure-context picker support, persists the selected root handle and account-scoped random managed directory in a separate IndexedDB database, and exposes selection, permission status and a prepared user-gesture reconnect callback.
    - **Safety:** only registered UUID-named files are accessed or removed; pre-existing paths are rejected, cleanup is non-recursive, account and logout epoch are checked, and Web Locks serialize local operations. Both drivers share the existing opaque streamed byte writer. An existing binding cannot be silently redirected to a different directory; OFFLINE-03 permits explicit replacement only when no managed paths remain, otherwise migration/recovery is required. Files outside the managed directory are not touched. The browser API does not provide atomic exclusive path creation against concurrent external OS edits, so users should not modify the app-managed directory while it is in use.
    - **Integration boundary:** OPFS remains the default. OFFLINE-03 connects the picker and saves the preference with explicit fallback; OFFLINE-04 activates preference-based downloads, mixed-driver reads and safe logout cleanup. OFFLINE-06 replaces automatic orphan deletion with separately confirmed local and OPFS cleanup and adds an opt-in encrypted recovery manifest. The ownership registry remains device-local IndexedDB metadata.
    - **Automated evidence:** 154 frontend tests passed (8 skipped, 0 failed), including ten new local driver tests. TypeScript diagnostics are identical to the baseline (15 existing TS2339 errors in `Connections.vue`). A native IndexedDB handle-cloning test using an OPFS-backed picker double was added to the Chromium suite; neither it nor the OFFLINE-01 browser upgrade regression could be run because no Chromium executable is installed/configured. Real OS picker, permission persistence across browser restart, Firefox/Safari fallback, and real disk behavior still need browser QA.
- [x] **OFFLINE-03:** **3. Storage settings and UX:** add an Offline Storage & Sync settings section with Browser Storage and Local File System options, directory selection/change, permission status and reconnect action, per-driver usage and clear offline availability indicators. Explain device-local settings, data visibility, and the fallback behavior. Never silently duplicate files into OPFS when an explicitly selected local folder becomes unavailable; offer an explicit fallback for new downloads.
    - **Delivery:** `feat(offline): add offline storage settings and preferences` (this implementation commit). Authenticated settings page at `/settings/offline-storage`, linked from the existing settings navigation with generated Wayfinder route. English/Persian translations, shared direction/theme tokens, directory picker, selected folder name, permission state, prepared reconnect action, refresh on focus/copy changes, and per-driver saved/available counts and catalog byte totals.
    - **Preference and fallback:** account-scoped device-local preference in localStorage, OPFS by default. Local selection requires a ready connection; permission loss never rewrites the preference. Choosing Browser Storage explicitly changes the preference for future downloads without moving or deleting copies. An empty local binding can be changed explicitly, leaving the former directory untouched. Non-empty bindings require migration. Settings guard asynchronous actions against account/logout changes.
    - **Integration boundary:** OFFLINE-04 activates the chosen driver and updates the page to describe the active preference and retention behavior. Usage is catalog-derived, not total disk usage, and encrypted files may require vault credentials. No directory handles or preferences are sent to the server. No copy migration or recovery is performed by this page.
    - **Automated evidence:** 160 frontend tests passed (8 skipped, 0 failed; six new tests), two authenticated/guest PHP route tests passed (12 assertions), Pint passed, TypeScript diagnostics unchanged (15 existing TS2339 errors in `Connections.vue`). Standard `npm run build` is blocked by existing vite-plus/Vite alias mismatch (expected @voidzero-dev/vite-plus-core@8.3.8001, installed vite@8.4.0); direct Vite build to an isolated temporary output directory succeeded, including the new page. Existing package changes were not modified.
    - **Validation at delivery:** Chromium was not available at that stage; see OFFLINE-08 for later browser results. Remaining UI checks: actual directory picker, reconnect, Persian RTL, responsive and dark-mode browser behavior remain to be verified. The isolated build was not deployed. OFFLINE-01/02 browser validation remains open.
- [x] **OFFLINE-04:** **4. Download and playback integration:** route existing file, bulk and playlist offline downloads through the chosen driver. Stream bytes directly to storage, verify completion and expected size (and checksum when available), handle interrupted writes and cleanup, and keep the catalog consistent. Resolve validated local copies before OPFS copies and then authorized online streaming; reuse the existing offline player, file previews and offline application shell. Revoke object URLs when no longer needed.
    - **Delivery:** `feat(offline): integrate selected storage with downloads and playback` (this implementation commit). File, bulk-file, library track and Telegram chat music/playlist downloads share preference-driven streamed writes. Batch operations pin the selected driver and skip already available copies; a changed preference or unavailable local directory cannot silently redirect new downloads to OPFS.
    - **Catalog and reads:** IndexedDB v3 migrates v1/v2 records transactionally to `driverCopies` keyed by account, file ID and driver. Existing OPFS paths, snapshot metadata and dates are preserved. A file may have independent local and OPFS snapshots; validated reads prefer local, then OPFS, then authorized online playback when permitted. Exact-snapshot preview, export, encryption and removal bind the bytes to the original catalog record. A refreshed snapshot cannot be removed through a stale row.
    - **Safety:** stream size and final stored size are checked before publishing the catalog entry. Cancellation, account changes and failed writes preserve complete copies. The same encrypted bytes and sanitized metadata are retained without writing plaintext. Logout respects explicit retention, otherwise clears registered local files and OPFS copies under account locks and guards; denied local permission blocks cleanup/logout instead of discarding catalog entries. Settings expose retention, reconnect and explicit preference fallback. No unrelated user files or Telegram originals are removed.
    - **Automated evidence:** 174 frontend tests (166 passed, 8 skipped, 0 failed; six new mixed-driver tests), TypeScript zero errors, standard Vite Plus production build passed (3.25 seconds, isolated output), and git diff check passed. Native browser tests extended for both v1/v2 catalog upgrades and mixed-driver selection, exact reads, fallback and blocked writes.
    - **Validation at delivery:** Chromium was unavailable at that stage; see OFFLINE-08 for later browser results. Native IndexedDB upgrades, actual OS picker/permission behavior, browser playback and offline reload tests were unexecuted at delivery. Existing download endpoints do not deliver a trusted checksum to the client. OFFLINE-06 adds a stored-byte fingerprint to detect subsequent same-size changes; server checksum delivery/verification remains an OFFLINE-08 release follow-up. Reload old tabs before deploying the v3 schema; the isolated build was not deployed.
- [x] **OFFLINE-05:** **5. Existing copy migration:** offer an opt-in, resumable migration from OPFS to a selected local folder (and back when sufficient browser storage is available). Copy and verify first, switch the catalog only after success, and remove the source only with explicit approval. Keep mixed-driver copies readable and avoid downloading the same file again.
    - **Delivery:** `feat(offline): add resumable verified copy migration` (this implementation commit). Offline Storage & Sync settings expose both migration directions, progress for copy/read-back verification, cancellation, results and a distinct localized destructive confirmation dialog. No Telegram/network fetch, decryption, new dependency or catalog schema change is required. The selected download preference is deliberately unchanged.
    - **Resume and conflicts:** copy each source under the existing account Web Lock into a fresh opaque destination path; the destination row is committed only after verification. The existing v3 mixed-driver catalog is the durable file-level checkpoint: rerun the same direction after cancellation or reload to verify/reuse complete destinations and restart an interrupted file from byte zero. Independently saved destinations with different bytes or snapshot metadata are preserved and reported as conflicts rather than overwritten; a missing/inaccessible existing destination is also preserved for explicit recovery. OPFS free capacity is checked using `navigator.storage.estimate()` when available, and write/quota failures are handled without discarding the source.
    - **Verification and removal:** compare source and read-back destination byte-for-byte in 1 MiB chunks, check recorded and actual sizes and recheck file modification indicators before commit/removal. Preserve ciphertext, sanitized metadata, vault envelopes, snapshot dates and original-missing status. Only the separate confirmed removal action deletes matching source copies, after fresh byte and metadata verification in the same account lock; missing, mismatched or inaccessible destinations are never treated as permission to delete. Equivalent pre-existing copies are eligible for this explicitly confirmed cleanup. No original Telegram file or unrelated local file is deleted.
    - **Isolation:** account and logout-epoch guards, cancellation and driver/account Web Locks remain in effect. An opened local directory is bound to its original managed directory ID so another tab cannot redirect a migration to a replacement empty folder. Failed staging files are removed when storage access permits; OFFLINE-06 adds explicit registered orphan cleanup and encrypted filesystem recovery.
    - **Automated evidence:** 186 frontend tests (178 passed, 8 skipped, 0 failed; 12 new tests covering migration, verification, quota/write failure, cancellation/resume, conflicts, account/directory changes and UI wiring), TypeScript zero errors, production Vite Plus build passed in 3.40 seconds to isolated output, and git diff check passed. The native browser suite was extended for two-way copy/verify/resume/removal using the existing OPFS-backed picker double.
    - **Validation at delivery:** Chromium was unavailable at that stage; see OFFLINE-08 for later browser results. Actual filesystem/picker, browser restart and cross-tab behavior were pending at delivery. The byte comparison verifies equality to the saved source, not a trusted Telegram checksum. The filesystem API cannot guarantee atomicity against concurrent external OS modifications; do not edit managed directories during migration. OPFS quota estimates are not reservations, and external disk capacity cannot be queried reliably. The isolated build was not deployed; no migration was run against actual user copies.
- [x] **OFFLINE-06:** **6. Reconciliation and recovery:** check missing, renamed, changed and externally deleted files on app startup, focus and explicit refresh; never treat a missing local file as a request to delete its Telegram original. Maintain a versioned, account-bound recovery manifest with protected metadata; treat restored manifests as untrusted and revalidate them. Support reselecting the folder after browser data loss and show distinct missing-file, disconnected-folder and permission-denied states.
    - **Delivery:** `feat(offline): add encrypted recovery manifests and reconciliation` (this implementation commit). Settings expose an opt-in recovery code, encrypted manifest creation, recovery of existing local copies, distinct copy health states, and separate destructive confirmations for local and private OPFS orphan cleanup. Download preference is unchanged; no new dependency, server endpoint or catalog schema upgrade is required.
    - **Manifest and recovery:** versioned ROXIR001 binary envelope, AES-256-GCM with random 96-bit nonce and independent random 256-bit recovery secret. Authenticated scope includes browser origin, account ID, managed directory UUID and manifest ID. The code must be saved outside the browser before enabling recovery; the secret is retained in the device-local binding, never included in the external manifest or sent to the server. Manifest records are sanitized, validated for unique IDs/UUID paths, then rechecked against actual size and fingerprint before adopting only verified paths. Catalog conflicts, wrong account/origin/code, tampering and unsafe paths fail closed. Skipped recovery records are retained in the encrypted manifest; recovery can be retried after restoring the bytes. A moved managed directory can be rebound when existing owned paths verify. Protected metadata, ciphertext and vault envelopes remain protected; vault credentials are still required for decryption.
    - **Reconciliation:** SHA-256-based domain-separated fingerprint chain over fixed 1 MiB chunks with bounded per-file memory; record new fingerprints at download/migration and baseline legacy copies from their present bytes. Check on app startup, focus, settings refresh and copy reads. Distinguish ready/unverified, missing, modified, permission-denied, disconnected and possible rename; never equate local loss with Telegram original loss. Rename detection is conservative, limited to 128 candidate files, 4096 inspected names and 256 MiB of candidate content per scan; it does not claim or rename external files. Restore their expected managed filename manually. Fingerprinting scans file contents and may take time on large libraries.
    - **Cleanup and consistency:** catalog and driver account locks/epoch guards protect mutations; update enabled manifests after local downloads, migration and removal, and reconcile on refresh. Manifest-only records are preserved after partial catalog loss. Local orphan cleanup requires explicit confirmation and excludes catalog/manifest references; an inaccessible or unauthenticated enabled manifest blocks cleanup. Private OPFS orphan cleanup is now opt-in, limited to unreferenced UUID-named regular files. No automatic deletion on startup, no unrelated file or Telegram original deletion. Logout without retention clears managed files and authenticated manifest. Manifest update is not atomic with filesystem/IndexedDB commits; a failed update preserves the committed copy, but recovery may be incomplete until a successful refresh. An existing damaged manifest is not silently overwritten. Restore is retryable at record level.
    - **Automated evidence:** 200 frontend tests (192 passed, 8 skipped, 0 failed; 14 new tests), two PHP authenticated/guest settings route tests (12 assertions), TypeScript zero errors, standard Vite Plus production build passed in 4.25 seconds to isolated output, git diff check passed. Browser suite extended for native catalog/handle database deletion and recovery using the existing OPFS-backed picker double.
    - **Validation at delivery:** Chromium was unavailable at that stage; see OFFLINE-08 for later browser results. Actual OS picker, restart, native handle persistence, cross-tab races, large-library performance and RTL browser QA were pending at delivery. The fingerprint verifies saved-byte consistency, not a trusted server checksum or pre-baseline content. Origin/account binding is not a separate server-installation identity and does not protect against a compromised same-origin app, shared recovery code, or replay of an older authentic manifest. Recovery requires an enabled valid manifest, saved code and surviving external bytes; OPFS bytes are not backed up by the manifest. Unknown orphan/renamed files are not automatically recovered; external filesystem edits cannot be made atomic with browser operations. Build was not deployed; no actual user data was migrated, cleaned or restored.
- [x] **OFFLINE-07:** **7. Selective offline downloads:** allow explicit pinning of files, folders, playlists, favorites and smart playlists; reconcile membership while the app is active and online, with progress, cancellation, storage budgets and a free-up-space action that removes only managed local copies. Do not promise continuous background synchronization or bidirectional propagation in a browser.
    - **Delivery:** `feat(offline): add selective pin sync and storage budgets` (this implementation commit). File and folder pins in both file views, media-track and Telegram chat pins, manual/smart/chat playlist and favorites pins, and a localized manager in Offline Storage & Sync. Pin state persists only selection identifiers, membership IDs, status, budget and pause preference, scoped to the current account and browser origin; no decrypted protected metadata is persisted by the pin registry.
    - **Membership:** authenticated, throttled, private/no-store GET `/offline/pin-members/{kind}/{id}` uses owner-scoped uploaded files, recursive non-trashed directory membership, current media library rules and existing Telegram chat access checks. File and chat ID namespaces remain distinct. Smart/favorite membership uses the same server rules as Media. No remote mutation or Telegram discovery is performed by pin reconciliation; chat membership reflects the current synchronized server catalog. A failed membership lookup retains last-known protection and does not download stale members. Unpinning or membership removal never deletes a saved snapshot.
    - **Foreground execution:** online, visible app only, startup/focus/reconnect/user request and 120-second periodic reconciliation. Separate account coordinator lock and shared catalog lock serialize writes and pin changes. Reuse available copies across drivers, preserve selected destination, avoid duplicate downloads on overlapping selections, and recheck membership and budget before publication. Cancel/pause preserves completed copies; resume downloads missing members. Playlist membership overlays the existing offline playback cache and pinned favorites are available in the offline player. Existing one-shot downloads remain supported.
    - **Budget and cleanup:** optional per-account byte ceiling counts all cataloged copies on both drivers, including unavailable and duplicate rows. Check planned size before pin transfer and actual snapshot size under the shared lock for manual/pinned downloads and migration. Conservatively require room for the full new copy before replacement; real free space, staging/orphan files and browser quotas can differ. Free Up Space removes one exact unpinned snapshot only with explicit confirmation, current membership status and catalog revalidation. It protects last-known pinned IDs and never removes Telegram originals. Logout without retention clears pin state after storage cleanup; explicit retention preserves pins and existing copies.
    - **Automated evidence:** 212 frontend tests (204 passed, 8 skipped, 0 failed; 12 new tests covering overlap, membership changes, budgets, cancellation, retention, account switching, encryption, offline playback and UI wiring). 32 related PHPUnit tests (727 assertions, including four new owner/membership endpoint tests), TypeScript zero errors, Vite Plus production build passed in 3.85 seconds to isolated output, Pint and git diff check passed.
    - **Validation at delivery:** Chromium was unavailable at that stage; see OFFLINE-08 for later browser results. Real picker/permission, multi-tab, offline playback, RTL and large-library performance QA were pending at delivery. Limits: 100 pins, 10,000 members per selection, 50,000 total stored membership references; no continuous background sync, remote deletion or bidirectional mirroring. Pin registry is browser-local and is not included in the file recovery manifest. Membership freshness depends on successful foreground requests; existing verified snapshots are reused rather than automatically refreshing content revisions. Budget is a catalog-based policy, not a disk reservation. Build emitted a non-fatal ineffective dynamic import warning; no deployment or real user data changes were performed.
- [ ] **OFFLINE-08:** **8. Security, compatibility and release validation:** preserve encrypted bytes and protected metadata without writing plaintext unless explicitly requested; isolate accounts and server instances, retain logout access guards and require confirmation before destructive local cleanup. Test migration, permission revocation, missing folders, disk-full/interrupted downloads, multiple tabs, encrypted previews/playback, account switching, offline reload and fallback. Validate real Chromium browsers and unsupported Firefox/Safari environments with capability detection rather than user-agent sniffing.
    - **Delivery:** `fix(offline): harden account scope, recovery and storage lifecycle` (this implementation commit). Reviewed OFFLINE-01–07 storage drivers, catalog, preferences, transfer paths, migration, recovery, pin synchronization, media playback and logout. Retain the unchecked release gate until real-browser and independent security validation are complete.
    - **Account and instance scope:** authenticated server-derived HMAC identities bind the installation and account (including account creation identity). Persist the binding in IndexedDB and localStorage, quarantine mismatches without deleting bytes, and require a fresh authenticated scope check before activation. Scoped file, chat, pin and history requests reject mismatched sessions. Existing unscoped catalogs are attributed to the first authenticated upgrade; historical ownership cannot be retroactively proven. Keep APP_KEY and ROXIFILE_OFFLINE_INSTANCE_ID stable; installations cloned with the same APP_KEY need distinct instance IDs. Changing either identity quarantines existing copies. A hostile same-origin script, compromised account or browser profile is outside this isolation boundary.
    - **Recovery trust:** ROXIR002 binds AES-GCM to the server/account scope. Owner-scoped, throttled private recovery-anchor endpoints store a digest and revocation state, not recovery secrets or file metadata. Database compare-and-swap serializes publications and rejects stale manifests; non-retention logout revokes registered manifests before deleting managed bytes. Pending digest intent allows idempotent retry after a lost response. Local removal tombstones prevent disconnected deletions from reappearing when the manifest synchronizes. Legacy v1 manifests with their trusted browser binding intact can upgrade online; an unregistered v1 file alone is not sufficient for scoped recovery after browser data loss. Recovery needs an authenticated online session, saved recovery code, matching latest anchored manifest and surviving bytes. Offline changes not yet anchored can leave recovery at the last server-confirmed state after total browser data loss. Server database rollback or compromise is not protected by this anchor.
    - **Lifecycle and concurrency:** hold the account logout fence through the actual server logout request; abort active operations, reject stale epochs and block new offline mutations during retained logout until authenticated activation. Recheck exact scope and current directory identity, preserve existing complete copies on cancellation or failed replacement, refuse staging-path collisions, and only clean paths created by the current operation. Retain failed cleanup state for retry. Cross-tab catalog revision events and generation guards prevent stale UI publication. External OS edits remain non-atomic with browser file operations.
    - **Integrity and performance at initial hardening:** authorized single-file snapshot endpoint returns stored SHA-256 (ciphertext for protected files) without enumerating the library. When available, verify server checksum with native WebCrypto for copies up to 32 MiB before publication. Larger copies use the existing bounded-chunk fingerprint and length validation; they are not claimed to be verified against the server's standard SHA-256. Telegram chat-track responses have no trusted server checksum. Full streaming standard SHA-256 for large files remains a release follow-up. Require opaque storage names for protected snapshots, preserve encryption boundaries, deduplicate concurrent scans, resolve exact copies by indexed keys, hash only selected pin members, and use maps/sets for recovery reconciliation. Existing budget/actual write failure checks remain active. No plaintext file storage or Telegram original deletion added.
    - **Automated evidence:** 223 frontend tests (215 passed, 8 browser tests skipped, 0 failed; 11 new regressions including scope quarantine, replay after browser-data loss, v1 upgrade, revoked anchors, lost publication response, offline-removal reconciliation, logout fencing, checksum mismatch, selected scans, rapid account switching, staging collisions and writable capability checks). 37 affected PHPUnit tests, 765 assertions (5 new tests, 38 assertions). TypeScript zero errors, production build passed in 3.03 seconds to isolated output, Pint and git diff check passed. Existing nonfatal ineffective dynamic import warning remains. PHP tests use isolated test database; no live migrations or user-data changes performed.
    - **Headless browser QA follow-up:** Chromium 141.0.7390.37 (Playwright's official Chromium test distribution) and Firefox 161.0 were installed on `joolio-dev` under `/opt/roxifile-browser-qa`, with required system libraries. The eight existing Chromium suites and the new Firefox WebDriver BiDi suite were exercised sequentially. The initial concurrent run produced high load and remote command timeouts; the sequential approach resolved this without restarting the server. Fixes: bound the optional persistence permission wait to 1.5 seconds so downloads proceed as best-effort storage if the browser does not answer; pass the authenticated account explicitly to ChatMusicPlaylist rather than assuming an Inertia context; update stale test fixtures for streaming fallback, playlist selectors, required props and asynchronous account reloads; pre-bundle dependencies and shut down Firefox gracefully so its profile is flushed. Tests use temporary profiles and isolated build assets.
    - **Browser coverage:** native IndexedDB v1/v2 upgrades, OPFS writes, cancellation, Chromium quota override, offline shell after restart, encrypted preview/export and media playback, vault/account lock, and Firefox OPFS restart and explicit unsupported-local fallback. Chromium now exercises real cross-tab cancellation on retained logout; the local driver uses native FileSystem handles backed by OPFS with a simulated picker and permission denial. Recovery exercises native registry/catalog restoration, v1-to-v2 upgrade, stale authenticated manifest rejection and anchor revocation against a test HTTP endpoint (Laravel anchor behavior is separately unit/feature-tested). No real Telegram traffic or user filesystem is involved.
    - **Reproduce:** run `npm run build -- --outDir /tmp/roxifile-browser-qa-build --emptyOutDir` and `CHROME_BIN=/opt/roxifile-browser-qa/chrome-linux/chrome FIREFOX_BIN=/opt/roxifile-browser-qa/firefox/firefox BROWSER_BUILD_DIR=/tmp/roxifile-browser-qa-build node --test --test-concurrency=1 tests/frontend/*.test.mjs`. Keep browser binaries isolated from production services; headless Chrome is launched without its sandbox in the test harness, on temporary profiles and loopback test servers only.
    - **Browser QA evidence at delivery:** full frontend run: 225 tests passed, 0 failed, 0 cancelled, 0 skipped (all 8 existing Chromium suites and 1 new Firefox suite included), 104.95 seconds at concurrency 1. TypeScript passed with zero errors; isolated production build passed in 3.31 seconds (existing ineffective dynamic import warning only); git diff check passed. No deployment or live migration performed.
    - **Streaming SHA-256 and performance follow-up:** new `offlineSha256.ts` implements incremental standard SHA-256 over fixed 1 MiB slices for large files; WebCrypto handles small files. A known server checksum is validated against the complete staged bytes before catalog publication regardless of file size; mismatches/cancellation preserve the old complete copy. Store the verified `sha256:<hex>` fingerprint and the server checksum, avoiding a redundant fingerprint pass. Existing `v1:<hex>` chain fingerprints and manifests remain readable, including mixed-version migration, rename detection and recovery; unknown server checksums (including Telegram chat music and legacy large copies without retained checksums) retain the v1 integrity mechanism. No dependency, schema migration, remote content change or plaintext handling added. Tests cross-check native Node SHA-256, chunk/padding boundaries, lengths beyond the 32-bit bit counter, cancellation, truncation, same-size corruption, migration and recovery. The implementation is not independently audited.
    - **Catalog optimization:** unlimited downloads/migrations avoid full account-row enumeration for budget checks; pin deduplication fetches exact composite keys. Configured budget still sums every catalog row under the existing account Web Lock, including duplicates and unavailable copies. Local scans use bounded groups of at most 64 file handles, loading the ownership registry once per group and checking membership and permissions; individual byte verification and exact playback guards remain intact. Rename candidates are indexed by size. No persistent integrity cache or weakened content verification. Local registry writes, full manifest rewrites, budget-enabled writes and full catalog scans remain potential large-library bottlenecks.
    - **Reproducible benchmark methodology:** temporary isolated headless browser profiles on joolio-dev, 8 logical CPUs, 7.8 GiB RAM; Chromium 141.0.7390.37 and Firefox 161.0. Native IndexedDB catalogs of 1,000/10,000/50,000 synthetic rows with 32 real five-byte OPFS snapshots; median of five timed samples after one warmup. Metadata-only scan passes an empty verification set; selected scan verifies all 32 backing files; exact read accesses one file; replacement uses an existing snapshot and an unlimited or sufficiently large configured budget. Optional persistence permission request is stubbed false only in the catalog benchmark to isolate storage operations. No user profile/data. Times in milliseconds (not production SLAs):

      | Browser | Rows | Metadata | Selected 32 | Exact read | Replace unlimited | Replace budget |
      | --- | ---: | ---: | ---: | ---: | ---: | ---: |
      | Chromium | 1,000 | 11.4 | 49.3 | 2.8 | 6.3 | 16.4 |
      | Chromium | 10,000 | 99.9 | 153.3 | 3.0 | 7.1 | 92.5 |
      | Chromium | 50,000 | 524.0 | 552.8 | 3.2 | 7.8 | 418.2 |
      | Firefox | 1,000 | 12 | 37 | 3 | 339 | 337 |
      | Firefox | 10,000 | 144 | 180 | 3 | 539 | 1109 |
      | Firefox | 50,000 | 762 | 774 | 3 | 366 | 1023 |

    - **Native full-scan benchmark:** separate Chromium run with a real, distinct zero-byte OPFS file for every row (not missing placeholders). Incremental seeding at 1,000/10,000/50,000 entries, single full integrity scan each. All files verified: 1,000 in 798.2 ms, 10,000 in 8,472.3 ms, 50,000 in 39,298.8 ms. Seed increments took 210.8/1,736.9/9,964.6 ms. This isolates native file-open and metadata overhead, not the latency of reading a full media library. Full scan remains O(rows + total verified bytes); no speedup claim against an unmeasured baseline.
    - **Large-file browser evidence:** real 33 MiB + 1 byte Blob, independently computed Node SHA-256, native OPFS write/readback, and same-size corruption rejection preserving the old path. Chromium: hash 414.2 ms, save + verification 546.3 ms. Firefox: hash 886 ms, save + verification 3,511 ms (normal persistence behavior included). Instrumentation forbade whole-Blob hashing and measured a maximum input slice of 1,048,576 bytes in both engines. This is a bounded input-buffer measurement, not a browser peak-RSS measurement; hashing executes on the main JS thread between asynchronous slice reads. Realistic multi-GB media, external filesystem latency, heap/RSS and responsive-UI benchmarks remain follow-ups.
    - **Reproduce performance benchmarks:** build to an isolated directory and set CHROME_BIN, FIREFOX_BIN and BROWSER_BUILD_DIR as in Browser QA above. Run `OFFLINE_BENCHMARK=1 node --test --test-concurrency=1 tests/frontend/browserDownloads.browser.test.mjs tests/frontend/offlineStorageFirefox.browser.test.mjs` for both metadata benchmarks; run `OFFLINE_FULL_SCAN_BENCHMARK=1 node --test --test-concurrency=1 tests/frontend/browserDownloads.browser.test.mjs` for the Chromium native full scan. Normal frontend tests always include large-file SHA-256 verification in both enabled browsers but skip the expensive benchmark loops unless explicitly requested.
    - **Latest performance QA evidence:** 234 frontend tests passed, 0 failed, 0 skipped, 0 cancelled (9 new regressions and all 9 existing browser suites), 124.79 seconds at concurrency 1. Node SHA-256 bit-length regression covers a synthetic 513 MiB + 17 bytes without whole-file buffering. Both browser benchmark suites and the 50,000-file native Chromium scan passed separately. TypeScript zero errors, isolated production build 3.44 seconds (existing non-fatal ineffective dynamic import warning), git diff check passed. No PHP code, database migration, live user data, or deployment changed. Reload old tabs/service workers during deployment: older clients do not recognize the new sha256 fingerprint prefix.
    - **Remaining release blockers:** real OS directory picker and permission persistence/revocation (not simulated), actual disk-full/interruptions (not quota override), Safari/WebKit and Edge browser checks, end-to-end scoped recovery against the deployed Laravel server, RTL settings UX, realistic multi-GB library, native external filesystem latency, peak-memory and UI responsiveness benchmarks, and independent penetration testing. Headless coverage is not production certification. The OFFLINE-08 release gate remains unchecked.
    - **Deployment:** new `offline_recovery_anchors` migration must be applied before deploying the new frontend and enabling scoped recovery. Keep instance identity stable, reload older tabs/service workers, and upgrade existing v1 manifests while their browser binding still exists. Do not clear browser data to resolve an identity mismatch without first preserving a recoverable backup. Build not deployed.

Acceptance criteria: a supported browser can download a file or track directly into a chosen directory and reopen it offline without network requests for the bytes; existing OPFS downloads remain usable; unsupported browsers retain existing behavior; revoked permissions or deleted files produce actionable states without data loss; encrypted files stay encrypted on disk; local cleanup never removes Telegram originals. The offline shell and catalog remain browser-managed, so clearing site data may require reconnecting the directory and recovering its manifest.

Out of scope: OS-level file watchers, always-on background transfers, automatic propagation of arbitrary local edits/deletions, and virtual drive mounts. These belong to the separate RoxiFile Sync Agent project below.

### File manager sharing and collaboration

- [x] **SHARE-01:** Share individual files, folders, or selected collections through secure, revocable links with optional expiration, password protection, and transfer limits. See 06d7aea; previews also consume a transfer. Encrypted files excluded (SHARE-SEC-01).
- [x] **SHARE-02:** Invite a specific verified RoxiFile user with viewer (supported safe previews) or downloader permissions. See 06d7aea.
- [x] **SHARE-03:** Add uploader, editor, and manager permissions with explicit per-resource authorization in authenticated workspaces (278a344). Public and single-recipient file links remain viewer/downloader only.
- [x] **SHARE-04:** Shared with me / Shared by me dashboard for managing links, recipients, access, expiry, quota, and revocation. See 06d7aea.
- [x] **SHARE-08:** Add shared folders and team workspaces with explicit membership, cumulative workspace-level roles inherited by eligible descendant files, and per-resource authorization (278a344).
- [x] **SHARE-09:** Create upload-only file request links so recipients can submit documents without seeing the owner's storage. See 31a7d06.
- [x] **SHARE-05:** Initial activity history and audit events for share creation, updates, revocation, previews, and downloads. See 06d7aea.
- [x] **SHARE-06:** Workspace-wide discussion, collaboration activity and per-member unread indicators with polling, including member changes, delegated transfers and edits (278a344).
- [ ] **SHARE-11:** Extend collaboration with file-specific threaded comments, push/email notifications, invitation acceptance, delegated subfolder rename/move/trash, per-folder ACL overrides where justified, and additional audit coverage. Do not expose protected descendants or owner credentials.
- [x] **SHARE-07:** Send share URL via Telegram and provide a lightweight authorized preview/download page without exposing Telegram credentials. See 06d7aea.
- [x] **SHARE-10:** Save download-authorized shared files and workspace files into a verified recipient’s independent unencrypted library, with destination quota, copy grants and audit (3c29b87).

Sharing should be private by default. Validate file permissions on every preview, download, upload, and mutation, including nested folder contents. Revoking a link must prevent future server-mediated access; it cannot recall copies already downloaded. Encrypted storage must retain its client-side trust boundary.

### Advanced file tagging and organization

- [x] **ORG-01:** Colors, icons, descriptions, categories, hierarchical tags, and aliases. See 28bb8c8, c40573a, 2f9d2ef.
- [x] **ORG-02:** Folder tags, multi-tag AND/OR/NOT filters, bulk tag removal and replacement, and alias-aware autocomplete. See 119e263, 28bb8c8, 2fee9b4, 2f9d2ef.
- [x] **ORG-03:** Dedicated tag explorer, usage counts, and tag merging. See 28bb8c8, 119e263, 9c8011c.
- [ ] **ORG-04:** Dedicated duplicate-tag detection and assisted cleanup beyond manual merging.
- [x] **ORG-05:** Smart folders and saved searches based on tags, file type, dates, size, storage source, and metadata; advanced conditions with AND/OR, relative dates, tag presence, field-specific comparisons, and sidebar navigation. See 724bfa2, 9ad62f9. Virtual views return files, not physical folders, and exclude protected metadata.
- [ ] **ORG-06:** Add starred files and folders, pinned locations, recently opened files, and custom collections spanning multiple folders.
- [ ] **ORG-07:** Support custom metadata fields, file notes, and document attributes such as project, status, and expiry date.
- [ ] **ORG-08:** Suggest tags and classifications from file metadata and supported content, with user approval and optional local AI.
- [ ] **ORG-09:** Add rule-based organization: for example, tag incoming PDFs as Documents or move matching invoices into a Finance folder.

Smart folders and collections should reference files rather than duplicate their bytes in Telegram.

### File previews, productivity, and transfers

- [ ] **FILE-01:** Improve image galleries, thumbnail generation, PDF/document previews, text and code viewers, and audio/video previews.
- [ ] **FILE-02:** Add an advanced document viewer with page navigation, search, and optional OCR for scanned documents.
- [ ] **FILE-03:** Preview supported archive contents safely and selectively extract files with resource limits.
- [ ] **FILE-04:** Add browser-side text/Markdown editing and save new versions of supported files.
- [ ] **FILE-05:** Add file version history, replacement with conflict handling, comparison, and restore of earlier versions.
- [ ] **FILE-06:** Support bulk rename, drag-and-drop folder uploads, recursive directory imports, and downloadable ZIP collections.
- [ ] **FILE-07:** Improve resumable uploads and downloads, transfer priorities, bandwidth controls, and recovery after interrupted sessions.
- [ ] **FILE-08:** Add duplicate detection through content checksums, with explicit confirmation before cleanup and correct reference accounting.
- [ ] **FILE-09:** Improve keyboard navigation, multi-select, context menus, configurable views, and mobile file management.

### Telegram cloud storage management

- [ ] **STORAGE-03:** Add a storage dashboard with usage by account, connection, folder, file type, trash, and temporary transfers.
- [x] **STORAGE-01:** Existing application per-user storage/temporary transfer quotas and upload limits (see current config and EnsureStorageCapacity).
- [ ] **STORAGE-02:** Complete per-connection quotas, headroom visibility, quota alerts and storage management UX.
- [ ] **STORAGE-04:** Support user-controlled storage placement rules across authorized Telegram connections, with predictable accounting.
- [ ] **STORAGE-05:** Add verified migration and copy workflows between storage chats/accounts, with progress, integrity checks, and recovery.
- [ ] **STORAGE-06:** Detect missing Telegram messages, orphaned metadata, failed transfers, and inaccessible storage connections.
- [ ] **STORAGE-07:** Provide a reconciliation and repair workflow with dry runs, explicit confirmation for destructive actions, and safe retries.
- [ ] **STORAGE-08:** Add configurable trash retention, cleanup schedules, duplicate reports, and temporary-storage management.
- [ ] **STORAGE-09:** Export and restore the virtual filesystem manifest, tags, metadata, and permissions; support independent content backups to user-controlled storage.
- [ ] **STORAGE-10:** Offer optional secondary copies for important files, respecting Telegram limits, quotas, and user consent.

Telegram is a convenient storage backend, not a guaranteed unlimited disk or a substitute for independent backups. The application should not bypass account limits or flood-control policies, and backups must be tested for recoverability.

### File synchronization and automation

- [ ] **SYNC-01:** Add a Telegram File Inbox for registering authorized incoming documents and media in chosen virtual folders, building on existing import workflows.
- [ ] **SYNC-02:** Integrate the separately developed RoxiFile Sync Agent for selected local folders (see the dedicated roadmap below).
- [ ] **SYNC-03:** Explore WebDAV support for compatible desktop file managers and applications, with documented limitations and scoped access.
- [ ] **SYNC-04:** Add scheduled backup tasks, watched folders, and configurable workflows driven by tags, file arrivals, or metadata changes.
- [ ] **SYNC-05:** Extend PWA support for offline file browsing and managed offline copies, including storage budgets and explicit synchronization.
- [ ] **SYNC-06:** Add file upload, download, sharing, tagging, and sync integrations through the REST API and webhooks.

### RoxiFile Sync Agent (separate project, after API foundation)

- [ ] **AGENT-01:** Create an independent cross-platform repository and release lifecycle for a lightweight native sync service (Go is the initial candidate; language choice to be validated).
- [ ] **AGENT-02:** Use the versioned RoxiFile REST API with scoped, revocable device credentials, incremental change tracking, stable file versions and resumable transfers; do not depend on browser storage or direct database access.
- [ ] **AGENT-03:** Provide selected-folder sync, OS-level file watching, startup/background execution, bandwidth limits, persistent local sync state and retry queues.
- [ ] **AGENT-04:** Deliver download-only sync first, then opt-in upload and bidirectional sync with conflict copies, explicit deletion policies and protection for encrypted storage.
- [ ] **AGENT-05:** Explore a CLI, system tray UI and secure optional browser integration; consider virtual filesystem mounts only after the core synchronization engine is reliable.

The native agent is not a dependency of the P0 browser-local filesystem milestone. Its repository and implementation are deferred until the API contracts and native sync scope are defined.

### Unified music library and tagging

- [ ] **MUSIC-08:** Unify file-based music and directly discovered Telegram tracks under a consistent track identity, without duplicating the stored audio.
- [x] **MUSIC-01:** File and discovered Telegram track favorites, half-star ratings (1–10), personal tags, per-track play counts and recorded listening time. See 9c8011c, 73fe397, ff63c0d.
- [ ] **MUSIC-02:** Unified Recently Played / Most Played history and rankings for all sources; current history lists remain file-centric even though both sources have playback events.
- [x] **MUSIC-03:** Track and playlist tags using canonical tags, categories, alias-aware search and filters. See 9c8011c.
- [ ] **MUSIC-04:** Dedicated bulk music/playlist tagging and typed music taxonomies (genre, mood, activity).
- [ ] **MUSIC-05 (partial):** Extract and normalize audio metadata (title, artist, album, year, genre, duration, artwork) from ID3 and other supported formats. Existing track details/artwork and client metadata support are a foundation; complete cross-source extraction/normalization and coverage.
- [ ] **MUSIC-09:** Add artist and album pages, multiple artist credits, artwork management, and bulk metadata editing.
- [x] **MUSIC-06:** Extend smart playlists to Telegram tracks with tag, metadata, rating and favorite rules. See 9c8011c, 73fe397.
- [ ] **MUSIC-07:** Extend minimum-play and other listening-history rules to discovered Telegram tracks (current code explicitly skips chat candidates for minimum_plays).
- [ ] **MUSIC-10:** Detect duplicate tracks through checksums and, later, optional audio fingerprinting.
- [ ] **MUSIC-11 (P1):** Add Go to Page controls to paginated Media Player track lists, preserving active playback and current filters; see the detailed feature request above.

### Playlist sharing and collaboration

- [x] **PLAYLIST-03:** Share playlists through revocable, optionally expiring links (74dacc0).
- [x] **PLAYLIST-04:** Private invitations, unlisted links, and opt-in public discovery within the verified RoxiFile user community (74dacc0). Guest listening is separately opt-in on public/unlisted collections (c65716e).
- [x] **PLAYLIST-05:** Separate listener, collaborator and owner permissions; controlled contribution/removal and revision-checked ordering (74dacc0).
- [ ] **PLAYLIST-06 (partial):** Follow/like, own-track reference clone and independent per-track copies of other contributors’ explicitly authorized file/chat tracks are implemented (74dacc0, ccc07f9). Bulk cross-owner clone into a complete private playlist remains pending.
- [ ] **PLAYLIST-07 (partial):** Telegram link sharing with title/description, and Open Graph image metadata for guest-enabled playlists (c65716e) are implemented; actual Telegram crawler preview and cache behavior require live validation.
- [x] **PLAYLIST-08:** Collaborative playlists spanning multiple authorized Telegram sources and contributors; track/source authorization checked for playback (74dacc0).
- [x] **PLAYLIST-01:** Playlist tags. See 9c8011c.
- [x] **PLAYLIST-02:** Shared descriptions, discovery and owner-managed JPEG artwork (c65716e).
- [x] **PLAYLIST-09:** Include authorized shared listening in personal play count and listening duration (b1823cf).
- [x] **PLAYLIST-10:** Publish a manual snapshot of current smart playlist results; no automatic publication of later matches (e4ea6f0).

Sharing a playlist must never expose a Telegram session, account credentials, private chat access, or encrypted file contents. Playlist visibility and track-level streaming authorization must be checked independently. Access revocation, expiry, and source removal must be enforced when serving tracks, not just when rendering the playlist.

### Music discovery and search

- [ ] **DISC-01 (partial):** Introduce a dedicated music home with Liked Songs, Recently Played, personal mixes, and newly synced tracks. Favorites/history views exist; finish the unified home and mixes.
- [ ] **DISC-04:** Browse by artist, album, genre, mood, activity, and Telegram source.
- [ ] **DISC-02 (partial):** Search the entire authorized music library by filename, title, artist, album, and tags. Existing file/library and paginated chat playlist search are not yet a canonical global cross-source search.
- [x] **DISC-03:** Discover music in authorized Telegram channels, groups and conversations, sync chat history and browse/play tracks. See d2522c6, 74aab33, 58b12e9.
- [ ] **DISC-05:** Add track radio and related tracks using metadata and listening preferences.
- [ ] **DISC-06:** Support Telegram deep links to original messages when the user can access them.

### Native embedding search

- [ ] **SEARCH-01:** Add first-class semantic search for files, tracks, playlists, and their searchable metadata using embeddings stored in PostgreSQL with pgvector.
- [ ] **SEARCH-02:** Generate embeddings locally through a configurable self-hosted embedding provider by default; optionally support external providers with explicit opt-in.
- [ ] **SEARCH-03:** Index filenames, descriptions, tags, folder paths, supported document text, OCR text, and artist/album metadata. Explore audio embeddings and image embeddings as optional later stages.
- [ ] **SEARCH-04:** Combine PostgreSQL full-text search, exact filters, and vector similarity into hybrid search with relevance ranking.
- [ ] **SEARCH-05:** Generate and refresh embeddings asynchronously, with model/version tracking, incremental indexing, retryable jobs, and re-indexing controls.
- [ ] **SEARCH-06:** Add vector indexes (such as HNSW) when justified by measured workload, and keep search paginated with predictable response times.
- [ ] **SEARCH-07:** Enforce ownership, source authorization, and sharing permissions throughout retrieval and ranking. Remove embeddings when the source is deleted or access is revoked.
- [ ] **SEARCH-08:** Preserve the client-side encryption boundary: do not decrypt protected contents on the server or send private metadata to external embedding services without explicit consent.

Example searches: "relaxing instrumental music for late-night coding" or "documents about project architecture". Results should come from the user's authorized library, not an external music catalog. The core file manager and keyword search must work without an embedding provider.

### REST API and API-first management

- [ ] **API-01:** Introduce a documented, versioned REST API (proposed prefix: `/api/v1`) for all supported application operations.
- [ ] **API-02:** Add scoped, revocable API tokens, per-resource authorization, rate limiting, audit logs, and consistent error responses.
- [ ] **API-03:** Support file and folder CRUD, uploads, downloads, copies, moves, bulk operations, trash, restoration, tags, metadata, smart folders, file versions, authorized sharing, file requests, quotas, and storage management as these features become available.
- [ ] **API-04:** Expose music tracks, artists, albums, playlists, playlist membership and ordering, favorites, ratings, playback history, discovery, sync, and authorized streaming.
- [ ] **API-05:** Support playlist sharing, collaboration, followers, search, semantic search, and recommendations as these features become available.
- [ ] **API-06:** Provide safe administrative endpoints for users, roles, settings, Telegram accounts, storage connections, proxy profiles, worker health, and transfer operations. Keep secrets write-only and never expose raw session data.
- [ ] **API-07:** Expose asynchronous operation IDs, progress, cancellation, retry, and status endpoints; support idempotency for retryable mutations.
- [ ] **API-08:** Provide pagination, filtering, sorting, stable resource identifiers, consistent response schemas, and HTTP Range streaming where appropriate.
- [ ] **API-09:** Publish an OpenAPI specification, interactive API documentation, and practical examples for curl, CLI tools, mobile clients, and integrations.
- [ ] **API-10:** Add authenticated webhooks for selected file, sharing, tagging, transfer, playlist, and synchronization events, with signature verification, retry policies, and delivery logs.
- [ ] **API-11:** Reuse the same domain actions and authorization policies across the web UI, REST API, Telegram bot, and future clients; avoid duplicating business logic.

The API should cover the full server-side feature set, not just read-only access. Browser-local features, such as offline storage, the equalizer, and visualizer settings, remain client-side; the API can expose authorized source data and transferable preferences without pretending to control another device's local storage.

### Telegram automation and integrations

- [ ] **TELEGRAM-01:** Telegram Music Inbox: forward or submit an authorized audio message to a bot and add it to the user's music library.
- [ ] **TELEGRAM-02:** Telegram Playlist Bot: search music, create playlists, add tracks, and share playlist links from Telegram.
- [ ] **TELEGRAM-03:** Scheduled and incremental channel synchronization with rate-limit handling, pause/resume, and retryable jobs.
- [ ] **TELEGRAM-04:** Import and export M3U/M3U8 playlists using authorized, resolvable tracks.
- [ ] **TELEGRAM-05:** Integrate external apps, scripts, and automation tools through the REST API and webhooks.

### Personalized recommendations and AI

- [ ] **AI-01:** Start with explainable, SQL-based weighted scoring using tags, genres, favorites, ratings, listening history, and recency.
- [ ] **AI-02:** Build Daily Mix, Discover Weekly, Similar Tracks, and Personal Radio from accessible music.
- [ ] **AI-03:** Add AI-assisted tagging for mood, genre, and activity, with user review and correction.
- [ ] **AI-04:** Generate playlists from natural-language prompts using native embedding search and metadata filters.
- [ ] **AI-05:** Explore optional audio analysis for BPM, energy, and acoustic similarity.
- [ ] **AI-06:** Keep AI providers optional; ensure ordinary browsing, playback, and management remain available without AI services.

### Social music experience

- [ ] **SOCIAL-01:** Opt-in music profiles, public playlists, following users, and playlist likes.
- [ ] **SOCIAL-02:** Privacy-controlled listening activity and currently playing status.
- [ ] **SOCIAL-03:** Collaborative playlists and synchronized listening rooms.
- [ ] **SOCIAL-04:** Explore community playlists and opt-in weekly music charts.
- [x] **LISTEN-01:** Per-user total listening time, total plays, unique tracks and per-track counts for both sources; cumulative idempotent events and offline queue. See ff63c0d. Past listening duration cannot be reconstructed.
- [ ] **LISTEN-02:** Completion/skip classification, granular privacy controls, time-period and source breakdowns.
- [ ] **SOCIAL-05:** Introduce RoxiFile Wrapped: monthly or yearly listening summaries, favorite artists, genres, tracks, and shareable statistics.

### RoxiFile Connect and offline experience

- [ ] **CONNECT-01:** Discover authenticated devices and remotely control playback using Reverb and Redis.
- [ ] **CONNECT-02:** Synchronize the queue, current track, seek position, repeat/shuffle state, and volume across supported devices.
- [ ] **CONNECT-03:** Transfer playback between devices, subject to source permissions and browser autoplay restrictions.
- [ ] **CONNECT-04:** Improve installable PWA support for mobile and desktop, including media controls.
- [ ] **CONNECT-05:** Add automatic offline mixes, user-defined storage budgets, and opt-in offline synchronization.
- [ ] **CONNECT-06:** Add a sleep timer and optional synchronized lyrics from authorized sources.

### Architecture and reliability

- [ ] **ARCH-01:** Evolve existing media tables toward a canonical track catalog with separate storage locations, artist/album relationships, tags, user preferences, playback events, and playlist memberships.
- [ ] **ARCH-02:** Introduce dedicated records for playlist shares, collaborators, followers, social relationships, and embeddings as required, preserving existing data through migrations.
- [ ] **ARCH-03:** Keep all API, search, sharing, and recommendation queries permission-aware and add indexes based on actual PostgreSQL query plans.
- [ ] **ARCH-04:** Retain Telegram as the media storage layer; avoid unnecessary copies, respect API limits, and bound transfer concurrency, caches, and temporary storage.
- [ ] **ARCH-05:** Add integration tests for access revocation, streaming, API authorization, sync recovery, and large libraries.

RoxiFile is intended for organizing, storing, sharing, and playing files and music that users are entitled to access and share, not for unrestricted redistribution. Telegram's terms, rate limits, source permissions, copyright, and the security of private and encrypted storage remain design constraints.

## New feature request template

Copy this block for a new request. Choose a unique stable ID, then add it to the appropriate roadmap area and prioritized queue when accepted.

```markdown
### AREA-NN — Short feature title (P1)

- [ ] Status: proposed / accepted / in progress / partial / implemented / validated
- Requested date: YYYY-MM-DD
- Problem / user value:
- Scope:
- Out of scope:
- Dependencies:
- Security / privacy considerations:
- Acceptance criteria:
- Implementation commits:
- Automated / manual validation:
- Remaining limitations:
```
