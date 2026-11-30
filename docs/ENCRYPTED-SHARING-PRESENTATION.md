# Phase D — protected metadata and sharing presentation (review candidate)

Phase D has a local cryptographic presentation foundation and a runnable
bilingual simulation, not production encrypted sharing. Settings → Encrypted
sharing demo uses a synthetic document, disposable fresh keys, an ephemeral
instance and two simulated trusted devices. It does not read the current user's
vault, contact pins, file list, Telegram storage or real grants. No upload,
server transfer, database persistence or production API call is made by the demo.
Its grant expiry and limits are local simulation state, not authorization.
The Phase C isolated-test-only middleware and existing encrypted-content deny
paths are unchanged.

## Selective protected metadata

Only explicitly selected name, MIME type and description are eligible.
Selection defaults to none. The allowlist rejects unknown fields, path
separators, control/bidi override characters in filenames, malformed MIME
types and oversized descriptions. Tags, media details, artwork references,
owner metadata envelopes, and connection master keys are excluded.

The experimental sidecar reuses ROXIF001 and B2 compact JWS instead of handing
out the metadata key: generate a fresh ephemeral HKDF master, encrypt a small
JSON record containing a domain string, grant ID, exact content header and
selected fields, then wrap only that sidecar's per-file key using the existing
signed distribution primitive with its distinct header. Both recipient and
sender card pins are checked. No metadata-sidecar network format or database
storage has been defined. The current prototype does not authenticate the
presence/absence of an optional sidecar or uniquely commit it in the content
envelope; an approved manifest must bind both content and sidecar, policy and
snapshot before network use. Neither a self-signed card nor a digest supplied
by the network alone is independent trust.

## Recipient workflow

The reusable browser helpers accept explicit expected grant scope, independently
verified card pins, recipient private CryptoKey, and a caller-provided current
account/trust/authorization guard. The sender helper accepts a current local
own-card and nonrevoked recipient pin and calls the guard before and after
wrapping. The receiving helper checks the ciphertext checksum, verifies B2
signature and scope, authenticates all AES-GCM chunks through EOF, validates
the optional sidecar, and checks the guard again before returning a Blob and
the selected fields. It rejects a wrong device or substituted scope, malformed
or tampered sidecar, truncated content and cancellation. The guard is a caller
obligation, not a substitute for Phase C server authorization.

This review candidate intentionally bounds plaintext in memory to 8 MiB and
sidecar plaintext to 16 KiB. No plaintext OPFS staging, download, object URL
or preview occurs before authenticated EOF. Plaintext remains in browser memory
while open; JavaScript cannot guarantee physical zeroization of Blob/string
copies. Existing encryption staging may temporarily write ciphertext to OPFS;
normal completion/cancellation disposes it, abrupt browser termination may
leave encrypted staging data. No guarantee of DRM or remote recall.

Preview is deliberately inert UTF-8 text only, up to 64 KiB and only for an
explicitly disclosed text/plain MIME. The Vue template renders it as text,
never HTML. All other types fall back to download. Demo downloads use a fixed
safe filename and an application/octet-stream Blob. Object URLs are revoked
when the preview closes, demo resets, account scope changes or page unmounts.
Cancellation aborts in-flight work; generation/account checks discard stale
results. The independent-copy helper encrypts an authenticated Blob using the
recipient's separately unlocked destination vault and scope. It stages only
ciphertext and requires a final guard check before returning. The demo creates
a fresh destination vault and verifies a decrypt round trip, then disposes the
copy. No real copy is committed to a library or uploaded.

## Integration follow-up

The later isolated Phase D integration adds a signed manifest and gated sidecar
transport, actual grant API client/page and protected library upload reservation.
See [integration contract](ENCRYPTED-GRANT-INTEGRATION.md). The original local demo
and its threat boundaries below remain unchanged. The following release gates
are not all satisfied by the integrated candidate.

## Remaining work

- Independently review the protocol, including explicit manifest binding of
  sidecar presence and content, authenticated policy/snapshot and lifecycle.
- Wire a reviewed metadata sidecar to the isolated Phase C contract, implement
  recipient discovery/dashboard, real account-scoped local pin selection,
  owner vault unlock and recipient proof-of-possession for every operation.
  The future real UI must not treat this demo's in-memory grants as authority.
- Implement actual independent library upload with destination vault unlock,
  re-encrypted metadata and ciphertext, reservation/worker authorization,
  cancellation and full authenticated EOF; add larger-file staging without
  persistent plaintext, safe richer previews, and user-facing transfer limits.
- Cross-user browser UI/Telegram worker integration, Firefox/Safari, real
  PostgreSQL concurrency, recovery/rotation and independent security review
  remain release gates. No production encrypted sharing activation.
