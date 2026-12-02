# Phase C — explicit encrypted file grants (isolated review candidate)

This implementation is an authorization and transport review candidate for the
experimental B2 protocol described in SHARING-TRUST.md, not an approved sharing
feature. The route middleware AND domain actions require APP_ENV=testing,
encrypted-sharing.test_candidate=true set in test code, and an isolated SQLite
in-memory database. The config defaults to false and has no environment toggle.
Real local, staging and production instances cannot activate the candidate
routes. Do not remove the gate or persist real encrypted sharing envelopes until
independent review and remediation. The schema migration creates empty tables
on real installations. Existing public shares, playlists and workspace encrypted
content exclusions are unchanged.

## Grant model and lifecycle

- One immutable UUID (chosen by the sender before signing), one file, one named
  verified recipient account, one recipient RSA device and one signed envelope.
  Multiple recipient devices need separate grants. No guests or public links.
- Creation requires the owner to be authenticated, verified, recently
  password-confirmed, and in the current account scope. Both contact cards
  must match current enrolled, unrevoked keys and active digests. Strict ES256
  validation uses OpenSSL with canonical compact JWS, verifies both self-signed
  cards and the sender's signature over the B2 file-key payload, and compares
  every scope field with server-known values. It does not establish independent
  out-of-band trust; the future UI must require both local pins. It does not
  decrypt the envelope. The wrapped key is opaque to the server.
- Grant storage includes both account scopes, device fingerprints/card digests,
  expiry, transfer limit/count, and a server-side snapshot hash of the file UUID,
  owner, file ID, Telegram connection/account and message/media locators,
  connection method/chat/encryption mode, byte size, checksum and ROXIF001
  header. A changed snapshot, deleted file, unavailable connection, invalid
  header or retired contact denies access. A server-side snapshot and
  expiry/limit are not fields in the B2 signed payload; do not treat the
  signature as an independently authenticated statement of these settings.
- Owner-only inventory exposes grant IDs, file IDs, recipient IDs/device
  identifiers and limits, not the envelope or snapshot hash. Explicit revocation
  is irreversible while the grant row exists, erases the stored signed envelope
  and outstanding challenges, and writes an event. Ordinary file/folder trash
  revokes affected grants transactionally, so restore does not reactivate them.
  Hard deletion cascades grant/challenge/event records; there is no permanent
  UUID tombstone or immutable audit trail after hard deletion.
- Recipient and sender must both remain verified and have active exact contact
  cards; replacing either card or revoking either device stops subsequent
  access. Temporary unavailability (e.g. disconnected connection) may clear
  without invalidating an otherwise unchanged grant. A replacement key requires
  a fresh grant and independent trust verification.

## Candidate HTTP contract

All routes use web authentication, CSRF for mutations, verified email,
five-minute password confirmation, per-operation throttles and the
X-Roxifile-Sharing-Scope account header. No route accepts owner-supplied
operation IDs, storage paths, or plaintext metadata.

- GET /encrypted-grants: owner's paginated inventory.
- POST /encrypted-grants: immutable grant creation. Fields: id, file_id,
  recipient_id, sender_card, recipient_card, sender_digest, recipient_digest,
  signed_envelope, expires_at (UTC second precision), download_limit.
- DELETE /encrypted-grants/{grant}: owner revocation.
- POST /encrypted-grants/{grant}/challenge/{operation}: recipient obtains a
  two-minute RSA-OAEP SHA-256 challenge encrypted to the exact enrolled device.
- POST /encrypted-grants/{grant}/access/{operation}: recipient submits
  challenge_id and proof. Operations are prepare, status, key, download.
  Each needs a fresh challenge; a proof for another action cannot be reused.

The challenge plaintext is a random 32-byte secret. The browser unwraps it as
a non-extractable HMAC-SHA256 key and signs the UTF-8 string:

`roxifile:encrypted-grant-proof:v1:{grantId}:{challengeId}:{operation}:{accountScope}:{recipientFingerprint}`

Only a hash of the expected proof is stored, with expiry and a session/current
password-hash binding. Proof consumption commits before the requested operation
and a second transaction rechecks both accounts, contact status, snapshot,
session/password binding, expiry and quota. Wrong or expired proofs for the
matching challenge are consumed. Wrong-operation/session challenges are denied
without consuming the intended challenge. The account rows are locked in
ascending ID order, then the grant and file/connection rows; owner revocation
and device/contact lifecycle operations serialize through the account locks.

## Transport, quota and audit

The candidate reuses the existing private Telegram preparation worker, dispatched
after commit and scoped to the source owner/file. Status exposes only readiness
and generic operation status. Key retrieval returns the signed envelope, ciphertext
length and checksum, not owner vault material, filename, metadata, or storage
credentials. Download verifies length, ROXIF001 header and SHA-256 checksum
through the same open private file descriptor before authorizing delivery,
charges one transfer atomically at acceptance, and returns an attachment with
generic filename, application/octet-stream, no-store, nosniff and sandbox CSP.
The descriptor is streamed and closed; the private staging file is assumed
immutable after worker completion. There is no direct stream token, Range,
plaintext preview or save-to-library path. Status/preparation/key retrieval do
not consume transfers; once exhausted, all recipient operations are denied.
An accepted transfer is charged even if the network fails afterward. Revocation
does not interrupt bytes already authorized for an in-flight response or erase
keys/data already received. Audit stores IDs, event type and timestamp only;
it records accepted operations, not key material or proof.

Candidate limits (not final product decisions): 64 MiB ciphertext maximum to
bound hash work under locks; expiry at most 30 days; 1–100 transfers; 200 active
and 1000 historical grants per owner; 10 pending challenges per grant; 2-minute
proof lifetime. Each device gets an independent transfer counter. Expired
challenges are pruned when issuing new ones.

## Remaining release gates

Independent protocol and authorization review (including challenge oracle,
session binding, device replacement, forward secrecy, canonical encoding,
signed policy/snapshot and replay semantics), production logging/redaction
review, PostgreSQL concurrent lock/quota/revocation tests, durable staging
immutability and multi-GB transfer performance, real Telegram worker integration,
browser E2E and failure/cancellation QA. No recipient discovery/dashboard,
protected metadata disclosure, sharing UI, offline sharing or guest/workspace/
playlist integrations in this phase. Do not claim production readiness from
SQLite/fake-worker and synthetic ciphertext tests.

## Phase D integration update

The isolated candidate now requires a signed presentation manifest and supports
optional encrypted metadata sidecar, account-only received inventory and a gated
protected copy upload. See [ENCRYPTED-GRANT-INTEGRATION.md](ENCRYPTED-GRANT-INTEGRATION.md)
for the updated contract; the original Phase C security gate remains unchanged.


## Phase F internal review

The isolated candidate gate now verifies the actual resolved SQLite PDO,
rejects database URL overrides and attached databases, and retains explicit
in-code opt-in. Direct grant source validation walks the full live directory
ancestry. Collection retirement erases associated delivery material and
challenges under collection/grant locks. Sensitive sharing API errors do
not flash request payloads, unexpected errors are redacted and error responses
carry no-store. This does not audit external telemetry, worker logs or deployed
reverse-proxy logs. See Phase F in ROADMAP.md for the release NO-GO decision
and outstanding independent review, dependency and live integration gates.


### F.3.8 — P0 internal security review (2026-12-02)

**Decision: NO-GO for public release.** This is an internal source review with
regression testing, not an independent penetration test or cryptographic audit.
The review covers account authorization, device/contact lifecycle, vault and
metadata compare-and-swap, signed delivery, proof consumption, quota, private
staging, exception disclosure and worker diagnostics. No verified cross-account
plaintext disclosure was found in the covered cases; absence of findings is not
proof of absence of vulnerabilities.

| Finding | Assessed risk | Remediation |
| --- | --- | --- |
| Device revocation left dependent delivery material and proofs in storage | Medium, defense in depth | Retire exact sender/recipient grants under the affected account lock, clear envelopes/manifests/sidecars and challenges; revoke contact cards and clear matching enrollment challenges |
| Contact rotation/disable left dependent grants | Medium, defense in depth | Retire the exact old digest atomically with card change; rollback on conflicts; never resurrect a retired grant |
| Received inventory could include legacy inactive contacts/devices or unverified/deleting sender | Medium | Require active exact device/card bindings on both sides and verified, non-deleting sender; access still reauthorizes independently |
| Loose PHP comparisons and incomplete prior-envelope validation | Medium, authenticated integrity | Canonical typed shape, strict byte/string comparisons independent of object ordering, exact previous wrap validation, preserve one-wrap-at-a-time updates |
| Loose protected metadata comparison | Medium, authenticated integrity | Strict canonical compare-and-swap, including numeric-looking base64 regression |
| Sharing management page exception disclosure / sensitive form flash | Medium | Generic unexpected errors on sharing surfaces, exception-class-only logging, no sensitive old input, no-store responses |
| Worker diagnostic credential disclosure | Conditional high if logs contain credentials | Redact URL userinfo, proxy credentials, authorization headers, quoted secrets and private paths; strip control characters; best-effort sanitization, not comprehensive telemetry protection |
| Local .env permissions (664) | Conditional high on shared hosts | Changed this workstation's file mode to 600; no contents changed |

Retirement works even while the encrypted-sharing candidate gate is closed.
Its internal action only removes access material; it cannot authorize delivery.
Account and grant locks serialize retirement with concurrent proof/charge
operations, and repeated retirement does not duplicate audit events.
Retirement does not revoke a key or plaintext already received, cached outside
the service, or present in backups.

#### Threat boundaries reviewed

- The public encrypted grant candidate remains disabled. The actual SQLite
  in-memory PDO gate, verified account, recent-password confirmation, session,
  CSRF, scope, and throttle checks are unchanged. Real PostgreSQL candidate
  exercise is confined to the isolated harness; the production gate rejects it.
- Delivery verifies exact ciphertext size, header and SHA-256, with a signed
  manifest and atomic transfer quota. Proof consumption is committed before
  reauthorization. The grant's key is a per-file key, not the vault master.
- Browser AES-GCM/HKDF and RSA-OAEP/SHA-256 proof/wrap flows, non-extractable
  device keys and strict ES256 parsing were reviewed. The experimental protocol,
  empty-label challenge versus context-bound key wrap separation, and possible
  cross-protocol/oracle behavior require independent cryptographic review.
- A malicious same-origin script/server, compromised device, previously obtained
  key/plaintext, or privileged storage writer is not defeated by these checks.
  There is no forward-secrecy or remote-erasure guarantee. Prepared ciphertext
  is assumed immutable during delivery.
- Stream capabilities are internal and owner-scoped; the download token has
  a bounded TTL. The upload capability is deterministic for operation/size and
  constrained by pending state/bridge mode. Additional domain separation,
  freshness and replay review are needed before production certification.

#### Verification

Full PHP regression: 827 tests, 818 passed, 9 skipped, 7367 assertions
after final canonical-shape refinements; targeted final regression: 72 tests,
1334 assertions. PostgreSQL: 20 primitive/action concurrency checks (including
real device retirement with waiting charge and rotation), and 32 isolated
HTTP feature tests / 1009 assertions. Production-like Chromium/HTTP grant
races passed: one final download accepted across seven requests with two
independent sessions/proofs. External transport for this race is synthetic.
Frontend cryptography: 28 tests passed. Targeted PHPStan (8 changed action,
request and runtime files), Pint and diff checks passed.
Composer and npm dependency audits returned no known advisories on this run;
no dependency was changed. That result is limited to registry advisory
coverage at audit time.

#### Remaining release blockers

Independent cryptographic review and penetration test remain mandatory.
Require step-up authentication for vault rewrap and review its UX; the server
cannot prove that replacement wraps decrypt to the same master key. Review
ordinary owner vault-bearing pages for explicit no-store and exception
redaction, full script-source CSP and same-origin trust, ingress/TLS/secure
cookies, backup and expired-grant retention, external logging, abuse limits
(including incoming-grant fanout during revocation), immutable staging and
sustained/real-transport load. Review full collection/account lifecycle races.
The workstation is a local development environment (APP_DEBUG=true);
this was deliberately not changed, and must be disabled in production.
The primary services were not restarted. No production authorization gate,
deployment secrets, dependencies or schema were changed.


### F.3.9 — P0 security hardening and release preparation (2026-12-02)

**Production release remains NO-GO.** This step implements local hardening;
it is not an independent security audit or deployment certification.

- All connection encryption writes (first setup, password rewrap and
  recovery-key replacement) now require Fortify password/passkey confirmation
  within 300 seconds. A separate account-scoped password confirmation
  throttle allows six attempts per minute. Server authorization, CSRF,
  strict previous-envelope compare-and-swap and the upload-mode lock remain
  mandatory. The UI handles HTTP 423 in place, keeps only pending wrapped
  material, accepts account-password or passkey confirmation, and clears
  credentials on completion/reset. Vault password, recovery secret and
  plaintext master key never form part of either request. A five-minute
  confirmation is reusable in the current session, not a per-write MFA
  signature. The account-password path was tested in Chromium; the passkey
  UI reuses the installed confirmation mechanism, but a real authenticator
  was not tested in this review.
- Owner file and Telegram connection pages, protected metadata writes and
  encryption mutations have no-store and sensitive-error protection.
  Inertia entry documents and Inertia responses receive no-store and the
  existing response security baseline. Unexpected vault-route exceptions
  log exception class only and return generic errors. Appearance cookie
  values are restricted to the three supported themes and safely JSON-encoded.
- The built Inertia shell now supports a fresh per-request CSP nonce for
  Laravel Vite tags and the appearance script. It uses script-src with
  nonce, strict-dynamic and self fallback, script-src-attr none, default-src
  none, explicit resource directives and exact extra HTTP/WebSocket origins.
  Inline styles remain permitted for Vue UI compatibility; trusted scripts
  and a compromised same-origin server are still inside the trust boundary.
  Existing guest and ciphertext sandbox CSPs are preserved. Inertia SPA
  navigation cannot replace the entry document's CSP, so it is applied to
  the entire app shell, including login. HMR is not permitted in enforce
  mode. Report-only remains the production default until browser coverage
  is sufficient; it does not enforce the new script policy or send remote
  CSP reports.
- Reverb production defaults to the configured public application hostname
  instead of accepting arbitrary origins. Set REVERB_ALLOWED_ORIGINS to
  exact browser hostnames (Reverb checks host, not full URL). Local
  development retains the previous permissive default unless configured.
  Secure cookies default to true in production when not overridden;
  the example environment recommends secure, HttpOnly, SameSite=Lax
  cookies and encrypted session storage. Existing installations must plan
  session invalidation when changing session encryption settings.

#### Deployment configuration and preflight

Example production configuration (replace hostnames and ports with the
actual trusted deployment values; do not copy this into a local development
environment unreviewed):

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://roxifile.example.com
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
SESSION_ENCRYPT=true
TRUSTED_PROXIES=127.0.0.1,::1
REVERB_SERVER_HOST=127.0.0.1
REVERB_ALLOWED_ORIGINS=roxifile.example.com
ROXI_CSP_MODE=report-only
ROXI_CSP_CONNECT_ORIGINS=wss://roxifile.example.com
```

Test the actual browser flows against report-only CSP, then explicitly set
ROXI_CSP_MODE=enforce. Use `php artisan security:preflight` before deployment.
This command reports configuration checks without printing credentials,
mutating the database, restarting services or opening the release gate.
It checks production/debug settings, HTTPS URL, app-key presence, cookie
and session flags, trusted proxies, built assets, CSP enforcement, loopback
stream bridge, explicit Reverb origin hosts, closed candidate gate and
private environment-file permissions. A successful result does not verify
actual TLS certificates, firewall/listeners, origin reachability, backup
retention, external logs or independent audit.

On the workstation the preflight deliberately failed six of fifteen
checks: production environment, disabled debug, explicitly secure cookies,
session encryption, enforced CSP and explicit Reverb origins. Nine passed.
No live .env contents or services were changed; the frontend was rebuilt.
The workstation is still a development installation.

#### Evidence

- Full PHPUnit: 835 tests, 826 passed, 9 skipped, 7443 assertions, exit 0.
  Final targeted security regression after preflight refactoring: 45 tests,
  373 assertions, exit 0. Targeted PHPStan and Pint passed.
- Browser Vault password and recovery rewrap test passed: 423 handling,
  incorrect account password, successful confirmation, recovery-file
  retention and exact decryption of existing encrypted bytes.
- Production frontend build and direct vue-tsc type check passed.
- Isolated real-service grant-race run: actual built Laravel login page
  mounted in Chromium with enforced CSP; parser-inserted non-nonced script
  and inline event handler did not run (probes are added only to a private
  source copy). The initial privileged DevTools-based inline probe was not
  a valid parser-injection test; the final test verifies both injected
  markup and policy header. Real Octane/PostgreSQL/Redis/Reverb/browser
  grant races passed with one accepted final download across seven
  requests/two independent sessions, two uploads/two downloads completed,
  cleanup and persistence checks passed. Telegram transport was synthetic.
  This is not a full CSP regression of all app pages, preview, offline
  shell, media playback, real passkeys or Safari.

Independent cryptographic review, external penetration test, deployment TLS
and reverse-proxy review, CSP enforcement across every user flow, backup/log
policy, stale-grant retention and remaining lifecycle/load tests are still
release gates. No production authorization gate was relaxed.


### F.3.10 — P0 browser compatibility and bounded built-UI validation (2026-12-02)

**Release gate remains closed.** All 257 existing frontend tests passed,
zero failures or skips, with Chromium, Firefox and WebKitGTK enabled.
Coverage includes Vault setup/recovery UI and account step-up fallback,
protected metadata, authenticated media streaming, preview layout at
desktop/mobile sizes, playback resume, offline download integrity,
independent protected copies and grant proofs. Firefox verified a
34,603,009-byte OPFS snapshot with SHA-256. These existing tests mostly
mount components or synthetic fixtures; they are not all full production
UI/CSP tests.

The static offline entry document was outside Laravel middleware. It
now carries its own built-document CSP meta policy (self-only scripts,
no inline event handlers, no default external resources; explicit
same-origin, blob media/frame/worker and compatible inline styles).
The Service Worker shell revision was bumped to offline-security-v3
without changing the existing account storage or cache namespace.
Meta CSP cannot enforce frame-ancestors; this is a script/resource
hardening step, not a complete static-host header policy.

Run the new built-shell regression after building:

```bash
npm run build
CHROME_BIN=/usr/bin/chromium FIREFOX_BIN=/usr/bin/firefox \
  WEBKIT_BIN=/usr/lib/webkit2gtk-4.1/MiniBrowser \
  node --test tests/frontend/offlineShellCsp.browser.test.mjs
python3 tests/Live/run-production-like.py --grant-race
```

All three engine-specific built offline shell tests passed. Each served
only compiled public assets from a private loopback HTTP server, mounted
the actual offline entry document with a fresh browser profile, and
verified that parser-inserted inline script and handler probes did not
execute. No live accounts or keys were used. Four targeted offline
regression tests also passed after the shell change.

The extended grant-race launcher additionally exercised the real
authenticated built Chromium UI under enforced CSP: file listing,
advanced filters, 390px file manager layout, media library, storage
connection management/Vault dialog, offline settings and passkey
management page. It installed the actual Service Worker and verified
the cached offline entry carried CSP. The first per-tab offline
emulation did not disconnect the Service Worker's own network request;
the final fixture stops only its disposable Octane process and verifies
the Media route really mounts the cached offline shell without the web
server. The isolated browser/HTTP/PostgreSQL/Redis/Reverb fixture passed
in 15.46 seconds, two completed uploads and downloads each, two private
upload completion events, one accepted final download across seven
requests/two independent sessions, persisted invariants and cleanup.
The MTProto boundary is synthetic in this race. No main service was
stopped or restarted.

The built shell reuses the successful main checkout's compiled assets;
a private rebuild stalled, so the existing CSP allowlist restricts
socket access and the dedicated QA client tests real private Reverb
separately. This does not certify the compiled application's Reverb
configuration for deployment. No dependencies or production .env
contents changed; SSR is disabled only in the disposable QA copy.

Remaining: actual WebAuthn registration/confirmation with an
authenticator (only passkey UI and previous Fortify password-confirmation
tests are verified here); full authenticated built UI and active
media/preview under CSP in Firefox/WebKitGTK, actual Safari/iOS, wider
visual/accessibility coverage, deployment TLS and CSP/Realtime
configuration. CSP enforcement on the main installation and the
public encrypted-sharing gate remain unchanged. The independent
cryptographic review and penetration test remain required.


### F.3.11 — P0 deployment security and bounded backup/recovery drill (2026-12-02)

**Release remains NO-GO.** See the [production runbook](RUNBOOK.md#10-encrypted-backup-and-disaster-recovery-p0)
for asset inventory, encrypted off-host backup, independent key escrow,
quarantined restore, revocation rollback, ambiguous sends and retention.

The isolated --backup-recovery mode passed three runs. Final run used
real PostgreSQL, Redis, Octane, Reverb and Chromium with synthetic
Telegram transport, then drained the worker and restored both a real
application dump (63 tables plus sequences) and a one-table synthetic
session-state dump into separate new databases in the private cluster.
GPG AES-256 encrypted the two custom dumps; a different key encrypted
APP_KEY and ROXIFILE_OFFLINE_INSTANCE_ID. Total encrypted archive size
35,960 bytes; final backup/restore/checks 5.19s, whole launcher 22.81s.
Wrong passphrase, tampered archive and wrong identity-bundle key were
rejected before restore. Exact table/sequence digests, restored encrypted
credentials, scope, wrapped vaults and file metadata matched; revoked
grant/anchor remained revoked and wrong APP_KEY failed. No source
mutation during restore, no live Telegram account or real content
backup, no plaintext dump file, successful sandbox cleaned. This does
not validate decrypting all actual user files or restore of real
Madeline authorization state, and timings are not production RTO.

On the workstation, LUKS-backed Btrfs mounts covered the project and
observed PostgreSQL path, and local TLS succeeded with the explicit
localhost certificate (SAN localhost/127.0.0.1, verify result 0, HTTP
200). This is not a public CA/ingress or remote-storage verification.
PostgreSQL, Redis, Octane, Reverb, bridge and Caddy admin observed
listening locally; ports 80/443 and MariaDB were also listening on non-loopback; their firewall, ownership and exposure were not verified or changed. Current preflight remains
9/15 due to the six known development settings. No existing off-host
backup target, independent encryption-key escrow or successful
production restore evidence was established.

Restricted two owned directories (storage/logs and storage/app/private)
to 0700 and nine existing owned regular log/state files to 0600; no log
contents deleted. Four private file-channel permission tests passed
even with a permissive umask. Full PHPUnit passed: 839 tests, 830 passed,
9 skipped, 7455 assertions, exit 0. Default production logging uses rotating
daily files and warning level; current explicit local LOG_STACK=single
and LOG_LEVEL=debug are unchanged. Service processes use umask 0077.
A bounded scan of existing local logs identified four auth_key-like
query matches in laravel.log requiring operator review; values were not
printed, and validity/exposure is not established. External logs,
journald retention and credential rotation are not certified.

Caddy templates redact request URI and sensitive headers, deny framing
of static offline shell and remove the extra public cleartext 8010
example site. Private real-service Caddy log probe passed with synthetic
path/query/header secrets absent, method/status/timing retained; static
framing header verified and production template adapted successfully.
Local active service configurations were not reloaded. Any actual
deployment must adopt the new templates and independently verify
ingress, backup custody, retention and restore procedures. No gate
relaxation or production database/secret changes.
