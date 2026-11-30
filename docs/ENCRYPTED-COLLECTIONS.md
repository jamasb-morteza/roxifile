# Phase E — private encrypted collections (isolated review candidate)

The candidate extends the Phase D grant workflow, not the production public
folder, workspace or shared-playlist endpoints. All new routes require the
existing test-only gate (explicit opt-in, testing environment, SQLite memory
database), verified authentication, recent password confirmation, CSRF for
mutations, account scope and throttling. Production navigation is not enabled.
The ordinary sharing deny paths remain intact.

## Collection model

The three collection kinds are folder, workspace, and playlist. Folder and
workspace refer to a real, owned directory root. The owner explicitly registers
eligible encrypted descendants; the candidate does not auto-publish descendants
or issue keys for future files. The workspace variant is read/download
collaboration, not delegated upload/edit of someone else's encrypted vault.
The playlist variant is an ordered list of explicit encrypted file entries
from manual personal playlists (no smart rules or synced Telegram chat
playlists). The collection owner can add/remove verified named accounts
identified by the browser's independent trusted contact pins. The server
membership endpoint itself checks account identity and authorization, not
out-of-band trust. Folder/workspace have owner and reader roles. Playlist
additionally supports contributors who may register only their own files from
their own manual playlists. The playlist administrator cannot wrap another
contributor's key or create a grant on their behalf. Collection labels and
membership/entry ordering are server-visible; labels should not contain
confidential file metadata. File IDs and source playlist IDs are shown to
the contributor only. Other members see opaque entry IDs, position and
contributor ID, not file names, tags, vault data or storage locators.

## Grant binding and lifecycle

Every file delivery still requires a separate explicit Phase C/D signed grant
per exact recipient device. Membership or an entry alone creates no grant,
and adding another member/device/file creates no new key envelope automatically.
The Phase D ES256 presentation manifest uses a new domain
`roxifile:grant-presentation:experimental:2` for collection grants, with the
existing v1 fields followed by the exact array [collection UUID, entry UUID,
sender membership UUID, recipient membership UUID]. Direct grants continue
to use the v1 format and are deliberately independent of collection
membership. The server checks the exact signed context at creation. The
recipient verifies the signed context against the expected received row
before spending a download. No unsigned upgrade/downgrade is accepted.

Every challenge and every proof-gated key, prepare, status and download action
reauthorizes both accounts, both exact card digests, file snapshot, expiry,
quota, live collection, membership generations, contributor ownership and
current source eligibility. Folder ancestry is traversed by actual parent
IDs through the whole chain (cycle/depth/soft-delete/purging checks); a
materialized path prefix is not an authorization test. Playlist authorization
requires the current live owned manual source and actual file membership.
Collection membership, entry and collection revocations are serialized by
the collection row lock. A retired membership/entry is never reused.
Removing a contributor retires its entries. Rejoining or adding the same file
requires a new entry/member generation and newly signed grant. Normal file
and subtree moves conservatively retire affected folder/workspace entries,
even if they remain under the same root; manual source playlist removal or
conversion to smart retires affected entries. Hard deletion cascades source
entries; original grant context remains, so no fallback to a direct grant
occurs. Ordinary source trash retains the existing grant revocation path.

Revoked collection-context grants are denied on every future access and
excluded from received discovery on explicit collection/member/entry
retirement. Phase F locks the collection before grant delivery locks and
explicit retirement erases the associated signed envelopes, manifests,
sidecars and pending challenges, retaining grant tombstones and audit events.
Source-move or playlist membership changes retire entry generations; those
invalidated grant envelopes may remain until explicit grant retirement or
source deletion, and count toward caps. A pending proof issued before
membership removal cannot authorize a later delivery.
An already accepted stream or already downloaded key/plaintext cannot be
recalled. Unrelated direct grants are not revoked by collection removal.
Production concurrency and cleanup semantics need independent review.

## UI and playback

Candidate-only `/encrypted-collections/manage` provides bilingual creation,
membership, entry management, retirement and links to a contextual
`/encrypted-grants/manage` form. Sources are selected by owned IDs, not a
production picker. The grant form binds the current entry and filters trusted
recipient cards to collection members. Received grant inventory can be filtered
by collection/entry, with collection entries ordered by insertion position.
An entry without a device-specific grant cannot be opened. The existing
proof-gated browser client verifies the entire signed presentation and every
AES-GCM chunk before exposing any content. For collection audio with an
explicitly disclosed allowlisted audio MIME, a local Blob URL and native audio
controls permit manual playback after authenticated EOF. No automatic
background streaming, global Media Player queue, playback statistics,
autoplay or shared offline storage. URLs and decrypted state are cleared on
close, account change or unmount. Recipient-side independent library copy
remains the Phase D protected upload flow.

The server cannot inspect encrypted MIME; a playlist entry may represent
arbitrary protected bytes, and the recipient's browser supports audio preview
only when its authenticated disclosure is allowlisted. No server decrypt.
Limits: 100 historical collections per owner, 100 active/1000 historical
members and 200 active/2000 historical entries per collection, inherited
8 MiB presentation limit and grant quotas. Collection labels are intentionally
visible, not encrypted collaborative metadata. Member removal/re-add is
explicit; role changes require removing and adding a fresh membership.

## Release gates

This is a test-only integration candidate. Real existing Workspace/Shared
Playlist UI integration, recursive publication with explicit per-file
confirmation, multi-recipient batch grant UX, delegated encrypted workspace
uploads, protected collection labels, richer player/queue integration,
large-file streaming, shared offline copies and guest links are not enabled.
Independent protocol and access-control review, PostgreSQL concurrency
including cross-contributor/admin races, browser-to-live-Laravel and real
Telegram worker integration, Firefox/Safari, and penetration testing remain.
The browser integration test uses native Chromium crypto/IndexedDB with mocked
HTTP; Laravel uses isolated SQLite and fixture ciphertext. Neither is proof
of a production-ready protocol.
