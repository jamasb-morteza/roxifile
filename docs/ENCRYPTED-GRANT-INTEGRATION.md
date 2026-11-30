# Phase D integration — isolated grant workflow (review candidate)

This is an integration candidate, not production sharing. The existing
RequireEncryptedGrantCandidate middleware and action-level guards still require
testing environment, explicit in-code opt-in, SQLite and an in-memory database.
No environment toggle or production navigation was added. The existing demo
remains available with synthetic data only.

## Signed presentation

Every newly created candidate grant requires a JWS ES256 presentation manifest.
The canonical compact JSON array uses protected header
`{"alg":"ES256","typ":"roxifile-grant-presentation+jws"}` and these ordered fields:

1. Domain `roxifile:grant-presentation:experimental:1`
2. Instance, grant UUID, owner ID, source connection ID, file ID, recipient ID,
   recipient RSA fingerprint, exact ROXIF001 content header, sender card digest,
   recipient card digest
3. Ciphertext byte size, lowercase SHA-256 checksum, UTC expiry in
   YYYY-MM-DDTHH:mm:ssZ, transfer limit
4. SHA-256 of the exact compact content-envelope ASCII string
5. Null (no disclosure) or [sidecar header, SHA-256 of decoded sidecar ciphertext,
   SHA-256 of the exact compact sidecar-envelope ASCII string].

Laravel verifies both registered card identities, both applicable B2 signatures,
canonical sidecar encoding/header/length, and this exact manifest against its
source and requested policy. The recipient verifies the manifest using an
independently pinned sender before requesting a transfer. This binds sidecar
presence and policy; it does not sign internal Telegram locator fields (the
server-side Phase C snapshot still checks them). The sidecar contains only
encrypted selected metadata and an opaque signed key envelope. Existing
candidate rows lacking a manifest fail closed. Revocation and source trash
erase manifest and sidecar along with the content envelope and challenges.

## Integrated page and authorization

Candidate-only route: /encrypted-grants/manage. In the test page the owner
provides the ID of an owned encrypted source file and selects the local own
signing card and independently pinned recipient card. The server's owner-only
source endpoint returns the exact current header, checksum, size, and the
owner's own vault envelope and metadata (encrypted when protected). The browser
unlocks the owner vault locally, decrypts metadata only if selected, wraps the
per-file key and optional ephemeral sidecar key, signs the manifest, and
submits only ciphertext metadata and signed envelopes. The client signs the
server's source checksum/header, not an independently downloaded copy; server
snapshot validation and recipient authenticated EOF remain mandatory.

The page also exposes paginated sent/received inventory, owner revoke, and
recipient open. The received account-only list contains IDs, public header,
fingerprints, digests and policy, never keys, cards, plaintext metadata or
sidecar. It is discovery, not an authorization guarantee; stale entries may
still appear and will be denied by the existing access boundary. The browser
uses account-scoped IndexedDB local cards, independent pins and the exact local
RSA private key. It requests distinct one-time proofs for key, preparation,
status and download, verifies the signed presentation before spending a
transfer, then validates checksum and every AES-GCM chunk before exposing
plaintext or preview. Polling is bounded. Each accepted download counts once;
after delivery, the final local guard rechecks current account and pins,
not a new server grant (the last transfer may have exhausted quota). No claim
of revoking bytes already delivered.

## Independent library copy

After authenticated EOF the recipient chooses their own connected
contents_and_metadata destination and enters its separate vault password.
The password is used locally. The helper encrypts file contents and selected
details under that destination key, generates a fresh opaque UUID filename,
and submits the normal protected upload shape to a gated library-copy endpoint.
No owner vault key, original storage identifier, private tags or plaintext
metadata is sent. The endpoint checks current recipient scope and ownership
under the existing reservation lock, requires protected metadata and ciphertext,
then delegates to UploadFile/worker bridge and returns operation status.
This is an independent ordinary upload, not a server-side copy of the source,
and does not assert server-verifiable provenance of the supplied plaintext.
Already acquired data can be saved even if the original grant later expires.
No promise of successful Telegram delivery from a 202 response. Cancellation
does not roll back a server upload already accepted; use ordinary upload
operation controls if needed.

## Evidence and remaining release gates

Laravel isolated tests verify mandatory manifest, policy tampering, removed/
modified sidecar, account-only listing, proof-gated key delivery, revoke
cleanup, owner-only source envelope, protected destination ownership, invalid
plaintext rejection, actual upload reservation and candidate route denial.
Browser tests use native Chromium Web Crypto and IndexedDB with an explicitly
mocked HTTP transport, verifying create, four operation proofs, authenticated
open, selective disclosure, independent encrypted multipart copy and rejection
of an old client after switching accounts. This is not a browser-to-live-Laravel
or real Telegram end-to-end test. Frontend manifest signatures are also
verified with independent Node/OpenSSL, with negative policy/sidecar tests.

The 8 MiB memory-only presentation cap and text-only preview from Phase D remain.
Production still needs independent security review, a reviewed wire profile,
PostgreSQL concurrency, full live test-server/worker and multi-browser UI QA,
large-file handling, lifecycle/recovery and production release approval.
No real user keys or files were used for tests. The isolated page uses a numeric
source ID rather than a File Manager picker; production navigation is absent.
