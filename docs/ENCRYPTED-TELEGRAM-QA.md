# Phase F.3 — real Telegram QA runbook

Status: **owner live encrypted roundtrip and isolated empty, small and multi-chunk live grant/copy roundtrips passed; controlled integrity failure/retry/replay/expiry passed; real TCP interruption/recovery not yet verified; independent review pending.**
This runbook does not enable the encrypted-sharing candidate or change the
production gate. A healthy worker is not proof of a successful file transfer.

## 1. Prepare disposable resources

Use the local development deployment, never production. Via normal registration,
verification and Connections UI, prepare two separate disposable RoxiFile users.
Create fresh empty MTProto (Roxi or Invite) connections, exactly named:

- RoxiFile F.3 QA Sender
- RoxiFile F.3 QA Recipient

Use different private Telegram destinations explicitly dedicated to QA; confirm
chat privacy and access on Telegram itself. Do not rename or repurpose a real
personal connection. Enable Contents + metadata encryption on each new, empty
connection via the normal UI. Use different test-only vault credentials, keep
recovery kits locally, and do not send passwords, recovery material or session
cookies in a command, log or chat. Verify that both accounts are independent,
their vaults unlock locally and the worker is running the intended code.
Restart the worker only when no unrelated transfer is in progress.

Run the read-only preflight:

```bash
php artisan telegram:encrypted-qa-preflight
```

Exit 0 means local prerequisites passed, not that remote chat privacy, actual
vault unlock, Telegram transport, or a fresh worker build were proven.
The command does not create resources or enqueue jobs. It requires one connection
per exact name, distinct owners/chats, a verified non-deleting owner, connected
MTProto, protected mode and a present vault envelope, an empty file inventory
(including trash), no other live connection with the same chat ID, and a fresh
connected worker heartbeat. It refuses production.

## 2. Generate and verify synthetic files

Run on the local client workstation, in a new private directory:

```bash
node tests/Live/telegram-fixtures.mjs generate /tmp/roxifile-f3-fixtures
```

The generator refuses an existing directory and writes uniquely named
fixtures (0, 73 and 1,048,593 bytes) and a SHA-256 manifest. The manifest is
a local QA artifact; do not upload it. The generator uses no network.

Using only the QA sender's File Manager, upload the three fixtures with
contents and metadata encryption. Wait for the actual worker operations to
complete; record operation IDs and status, not Telegram message contents or
credentials. Confirm the upload's opaque storage name and ciphertext size:
80, 153 and 1,048,689 bytes respectively. The remote file should not have
plaintext name, description, tags or media contents. Inspect only the newly
created QA items. Download and decrypt each via the UI into a separate
directory, preserving the original names. Verify authenticated plaintext:

```bash
node tests/Live/telegram-fixtures.mjs verify /tmp/roxifile-f3-fixtures /tmp/roxifile-f3-downloads
```

The verifier checks exact file sizes and SHA-256, rejects malformed manifests,
duplicate entries, non-regular files and changed downloaded bytes. It never
uploads or removes files. A local copy check is not live Telegram evidence.

## 3. Sharing/copy integration gate

Normal encrypted uploads/downloads are available separately from the encrypted
sharing candidate. The latter intentionally requires the isolated SQLite
in-memory testing boundary. The local development server cannot be switched
into live encrypted-sharing mode by naming connections or passing preflight.
The isolated browser/Laravel harness is implemented and can be run with:

```bash
tests/Live/run-encrypted-sharing-isolated.sh
```

The launcher creates a private temporary application root, copies source only,
uses installed dependencies, ignores the main environment and databases, and
creates fresh application keys, SQLite in-memory state, array sessions/cache,
and a synchronous in-process worker path. Chromium runs the actual sharing
client and Web Crypto with freshly generated device and vault keys. A
loopback-only test relay forwards allowlisted requests to Laravel's feature
test HTTP kernel over a private process pipe, using two synthetic authenticated
users and separate session identifiers. It does not expose a normal grant HTTP
server or replace the production middleware. The original gate is tested
before and after the integration run. Temporary state is discarded after the
run. The default transport simulates MTProto responses underneath the actual
RoxiTelegramStorageDriver; this covers the production driver and restricted QA
runtime without Telegram network calls. It is not an OS-level network sandbox
or real login/CSRF browser test.

### Optional real MTProto transport

The QA-only adapter is now wired to the same test and production storage
driver. It refuses to run without a separately authorized Telegram session.
Never copy the main session or authorize the main Roxi account for this test.

1. Use a disposable Telegram user with its own username, distinct from the
   main Roxi username. In that account create two new empty private broadcast
   channels (not groups), with the QA account as sole member and creator:

   - RoxiFile Sharing QA Sender
   - RoxiFile Sharing QA Recipient

2. From the project root, run the interactive setup in a private local terminal:

   ```bash
   php tests/Live/setup-qa-mtproto.php
   ```

   The setup uses a local, unauthenticated SOCKS5 proxy at
   `127.0.0.1:2080` by default (or a saved QA-specific port). Override it with
   `--socks5-port=PORT` when needed. It checks the proxy handshake before
   MTProto initialization, disables direct retry, and saves only the loopback
   port in the private QA configuration. Restart a stalled older setup with
   Ctrl+C and run the updated command; stored credentials are retained.

   Confirm encrypted local session storage and backups, enter the Telegram
   API ID/hash locally, and follow MadelineProto's login prompts. Do not send
   credentials, verification codes, or recovery material in chat or commit
   them. Setup stores the dedicated Memory-backend MadelineProto session and
   mode-0600 configuration under
   `~/.local/share/roxifile-sharing-qa/` (mode 0700). It reads the configured
   primary Telegram username only for a hash-based exclusion check; no
   production session, API credential, PostgreSQL, Redis, or worker is reused.
   Username exclusion supplements, not replaces, the operator's separate
   account confirmation. The QA account and both channel IDs are pinned.

3. When setup confirms both destinations, run:

   ```bash
   tests/Live/run-encrypted-sharing-isolated.sh --live
   ```

   To rerun a single fixture without repeating other remote transfers:

   ```bash
   tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=empty
   tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=small
   tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=multi-chunk
   ```

   The live runner uses sequential MTProto chunks, a one-media-socket
   configuration limit, and a 75-second local upload-await deadline, below the normal operation lease. The deadline
   cancels the caller's wait, not necessarily every in-flight MTProto file
   part; no sendMedia request is made without a completed upload result.
   Unknown send outcomes remain protected by the recovery journal.


   A missing session or unresolved journal fails closed before live transfer.
   Fresh Telegram checks require the pinned channels to have the exact QA
   titles, private broadcast type, creator access, no public username, no
   linked discussion, a single member and no prior file/content messages.
   The real-driver adapter restricts uploads to bounded ROXIF001 ciphertext
   with opaque names and tracks only messages created by the current run.
   It verifies the returned peer, message identity, name, size and ciphertext
   SHA-256, strips application URLs from captions, and verifies deletion of
   confirmed QA messages during cleanup. Unknown send results or failed
   cleanup retain a private `pending.json` journal and block further live
   runs. Review those specific messages manually in the QA account; do not
   delete the journal before resolving the outcome. The session itself is
   retained for reuse. The small-fixture live run passed after correcting the
   MadelineProto 8.7.0 peer-info and IPC transport incompatibilities. The
   QA adapter stages bounded ciphertext in a private mode-0600 temporary
   file, uploads via LocalFile, and deletes the temporary file afterward.
   The outer runner bounds execution. The production driver remains unchanged.

Once that environment is approved and available, repeat the synthetic uploads,
enroll and independently verify both device cards, create per-device grants,
perform key/prepare/status/download proof operations and verify authenticated
EOF before exposing plaintext. Test corrupted bytes, expiry, replay, revocation
and a retry without charging for a failed preparation. Save independent copies
in the QA recipient's fully protected vault and verify their decrypted fixtures
against the same manifest. Confirm the new ciphertext header, hash and protected
metadata are independent of the sender. Ensure no plaintext or private keys
are transmitted to Laravel, the worker, Telegram or logs.

Clean up only the test messages/files identified by this run's unique fixture
names and operation IDs, through the normal permanent-delete workflow. Verify
remote deletion and local operation cleanup. Do not bulk-delete chats, existing
connections, vaults, sessions or unrelated data. Record unresolved cleanup
separately; revocation does not recall already delivered content.

## Evidence so far

The Laravel roundtrip tests use valid test-generated ROXIF001 AES-GCM ciphertext
and encrypted metadata, including empty, small and multi-chunk files. They
exercise the real Laravel upload, job, storage driver and prepared download
logic, with mocked MadelineProto and in-process upload bridge. Tampered header,
body and truncated downloads fail before completion. The grant integration
test verifies corrupt preparations do not spend quota and a successful
re-preparation can be delivered. The existing browser tests cover crypto and
independent copy with mocked HTTP. These tests are not a real network roundtrip.

On 2026-11-30, the dedicated sender and recipient passed local preflight with
distinct verified owners, private-destination configuration and protected
vault envelopes. The sender uploaded the three synthetic fixtures through the
normal UI. Upload operations 4, 6 and 5 and download operations 9, 8 and 7
completed on the real worker without retry. Ciphertext sizes were 80, 153 and
1,048,689 bytes; stored header, ciphertext digest and opaque name checks passed.
After fixing frontend download polling, the user downloaded all three through
the UI, and the fixture verifier confirmed exact original filenames, lengths
and SHA-256 digests (3/3, exit 0). This proves the normal owner roundtrip, not
encrypted delivery to another account. The three live fixtures are retained
for QA, and remote chat privacy still requires manual confirmation.

The isolated Chromium/Laravel test additionally verifies real device enrollment,
contact-card registration and local pinning, signed grant creation, one-time
operation proofs, recipient decryption, selective metadata disclosure,
independently encrypted recipient copy and its decrypted digest, quota,
revocation and gate denial. The synthetic MTProto transport exercises the actual Roxi storage driver,
two uploaded files and four completed worker operations; the new copy has
a different header, ciphertext hash and opaque storage name. Adapter tests
cover foreign chats/messages, plaintext rejection, unknown-send journaling,
remote cleanup and private destination checks. Isolated regression suite: 44 tests, 1400 assertions, zero failures. Missing-session and noninteractive-setup checks
refused execution (exit 1). The live grant/copy network roundtrip passed on 2026-11-30: 1 test, 291 assertions, zero failures in 23.559 seconds. Both private QA channels were verified before transfer; two uploads and two downloads completed, recipient plaintext digest and independent ciphertext checks passed, and confirmed remote messages were deleted. No pending journal remained. Only a small synthetic payload is wired to the grant harness.
Expanded live/isolated fixture coverage (2026-11-30):

- Empty (0 plaintext bytes / 80 ciphertext bytes) and small (73 / 153)
  grant/copy roundtrips passed against the dedicated Telegram channels.
- The multi-chunk (1,048,593 / 1,048,689) case passed all synthetic
  transport checks, but the live run timed out during upload.saveFilePart,
  before a remote message was sent. The initial three-fixture live run
  passed two of three cases (660 assertions); the targeted multi-chunk
  retry with one parallel part and a bounded local await failed cleanly
  (operation failed, no pending journal). The original attempt had left
  the operation uploading after its lease expired. The deadline is a QA
  mitigation, not a production worker lease fix or proof that the network
  timeout is resolved.
- The targeted small-fixture live run passed 1 test / 474 assertions
  (73.159 seconds), including a deliberate one-byte modification of the
  downloaded local staging file after verifying real Telegram bytes.
  The failed preparation released reserved bytes, removed its staging
  file and left quota at zero. A valid proof could not deliver unprepared
  content (409), and replay of the consumed proof was rejected (404).
  The browser retried with fresh challenges and the worker retrieved
  the unmodified remote document; digest, independent copy, quota and
  revocation assertions passed. A second signed grant expired after
  challenge issuance using only the isolated Laravel test clock; the
  still-valid challenge could not obtain the expired grant's key.
  The confirmed QA messages were deleted and no pending journal remained.
  This is controlled local corruption over real transport, not a real
  Telegram-side corruption or a deliberately interrupted network test.
- Final isolated regression after transport diagnostics: 46 tests / 2357 assertions, zero failures.
  All three fixture sizes and the fault scenarios for small and multi-chunk
  pass with synthetic transport. The remaining live multi-chunk case,
  genuine interrupted-transfer testing and independent review are open.

The production gate remains false. Release remains blocked.

The live integration uses two synthetic application users in one isolated test browser, and one dedicated Telegram storage identity. It is not a full real-user login, visual QA, separate-device test, independent penetration test, or validation of the production worker process. The candidate gate remains unchanged.

### MTProto/SOCKS5 transport investigation (2026-11-30)

The problem is still open; do not treat a successful SOCKS handshake as a
successful Telegram file transfer. The installed MadelineProto 8.7.0 upload
implementation uses fixed 512 KiB MTProto parts, regardless of the ROXIF001
encryption chunk size. Upload/download parallelism and the media socket
configuration limit are independent. The QA adapter now explicitly applies
and verifies the effective IPC connection, file and RPC settings; it requests
one media socket and one upload/download part at a time. This limit does not
prove that pre-existing IPC sockets have already been closed. The default
transport remains Abridged; direct fallback is disabled.

Measured evidence:

- SOCKS5 negotiation and TCP CONNECT to the two observed Telegram DC
  endpoints on port 443 succeeded 4/4 times (CONNECT 36–42 ms). This is
  only a connectivity check, not an end-to-end payload test.
- During the failing Abridged upload, a QA socket sent 525,307 bytes and
  TCP acknowledged 525,308 bytes (including the connection accounting
  offset), but only 12 bytes had been received. The local proxy socket
  accepted the data, with no meaningful MTProto reply on that socket.
  The log contained repeated media/DC reconnects and
  `Timeout while waiting for upload.saveFilePart`. The client-to-local
  proxy TCP ACK does not prove that the bytes reached Telegram.
- The effective IPC profile with a single media socket, sequential parts
  and Abridged framing still failed the 1,048,689-byte ciphertext upload
  (1 test / 70 assertions; 81.997 s). The bounded await left the operation
  failed rather than uploading. No sendMedia result or pending journal.
- Intermediate framing was tried through the same SOCKS5, with no direct
  fallback. It failed earlier at fullGetSelf (60.494 s,
  Amp CancelledException), so there is no comparable multipart result.
  Abridged remains the default. The alternative is diagnostic only.
  A subsequent read-only attempt to reinitialize the existing QA IPC with
  the default profile failed with Revolt EventLoop UncaughtThrowable;
  restoration of a healthy live connection is not verified. No transfer
  was performed and no pending journal remained.
- 46 synthetic regression tests / 2357 assertions passed, including
  assertions for the SOCKS-only profile and both framing configurations.

To rerun the standard profile:

```bash
tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=multi-chunk
```

For an explicit framing comparison only:

```bash
ROXI_QA_FRAMING=intermediate tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=multi-chunk
```

Do not remove the security gate, change vendor code, reduce the encrypted
fixture size and claim a multipart pass, or change the shared proxy's
settings blindly. The present evidence points toward the proxy/upstream
media path or MTProto connection handling, but does not establish which
component drops or delays the data. Upstream proxy logs and an independently
authorized second SOCKS5 route are needed to distinguish these causes.
The primary application worker, account and proxy configuration were not
changed.

### Proxy replacement retest (2026-11-30)

The operator replaced the SOCKS5 upstream while keeping the loopback
endpoint at port 2080. The unchanged Abridged QA profile and multi-chunk
fixture were rerun. Source upload acknowledged all three MTProto parts
(33.33%, 66.67%, 100%); both the initial download and the fresh-proof retry
reached 100%. The deliberately corrupted local staging file was rejected.
The scenario progressed through recipient grant decryption to independent
copy upload, which again encountered upload.saveFilePart timeouts and
failed at the bounded upload deadline. Result: 1 test, 314 assertions,
1 failure, 99.008 seconds. Confirmed QA messages were cleaned up and no
pending recovery journal remained. This is partial live progress, not a
full multi-chunk pass. The proxy change improved the observed source
transfer, but intermittent upload failures remain. No production settings
or candidate gate changes were made by the retest.

### Multi-chunk repeat and experimental TCP interruption (2026-11-30)

The second unchanged multi-chunk run through the replacement proxy passed:
1 test / 474 assertions, zero failures, 81.375 seconds. Source upload,
recipient decryption, controlled integrity rejection, fresh-proof retry,
independent recipient copy, revocation and expiry all passed. Confirmed
remote messages were removed and the recovery journal was absent. This
demonstrates a successful full live multipart roundtrip, not sustained
proxy reliability.

The opt-in `--fixture=interrupted-download` experiment adds a private
loopback relay to the dedicated QA session. It is designed to abort its
own TCP connections during the first download and reopen the path after
two seconds; it does not stop or reconfigure the shared proxy.
The initial live experiment failed (1 test / 180 assertions, 16.778
seconds): no interruption/recovery was observed by the relay. Existing
MadelineProto IPC connections may have bypassed the newly configured relay;
the exact cause has not been confirmed. The test correctly refused to
count the unobserved interruption as a pass. Cleanup succeeded and no
recovery journal remained. This experiment is a work in progress, not
evidence of real network interruption recovery.

Before repeating it, establish a fresh dedicated QA transport through the
relay and verify actual forwarded traffic. Do not restart the primary
worker or shared proxy. The encrypted-sharing release gate stays closed.
