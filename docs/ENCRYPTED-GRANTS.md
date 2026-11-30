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
