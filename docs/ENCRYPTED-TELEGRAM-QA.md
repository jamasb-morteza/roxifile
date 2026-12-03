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

### F.3.5 — Dedicated IPC relay verification (2026-12-01)

The QA adapter now verifies its pinned account and exact dedicated session
path before restarting only that MadelineProto IPC daemon. It requires real
bidirectional relay traffic before starting a fixture. The opt-in relay
supports one-shot upload or download interruption after forwarding 64 KiB,
a two-second blackout, and evidence of recovered traffic on a new connection.

Local relay tests (no Telegram, no credentials) passed in both directions:

```bash
python3 tests/Live/qa-tcp-fault-relay-test.py
```

Live interrupted-download attempt: bidirectional relay traffic verified,
but the initial source upload timed out before the planned interruption
could be armed. PHPUnit reported 1 test / 70 assertions / 1 error in
120.623 seconds. Restoration of the original QA connection profile was
attempted, but the reconnect verification also timed out. No pending
recovery journal remained. The shared proxy and main worker were not
restarted. Do not treat this result as proof of live network recovery.

Rerun the opt-in fixtures only after confirming the dedicated QA session
can connect successfully:

```bash
tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=interrupted-download
tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=interrupted-upload
```

Live interruption/recovery, application-level retry after a genuine
terminal network failure, and independent security review remain open.

### F.3.5 — Stream upload recovery coverage (2026-12-01)

A repeat of interrupted-download verified relay traffic but failed before
arming the download fault: source upload timed out, followed by an IPC
endpoint error on restoration (1 test / 70 assertions / 1 error,
107.489 seconds). A separate interrupted-upload run cut TCP after 75,729
forwarded bytes and recorded the operation as failed with a network error
(1 test / 70 assertions / 1 failure, 14.484 seconds). Both recovery
journals were absent after cleanup.

Before the staged-upload retry implementation below, the production upload
path used worker_bridge, not a retained upload staging file. Its generic operation retry endpoint correctly rejects a
consumed stream (422). Recovery requires a fresh upload request with the
original ciphertext from the browser. The isolated test now exercises
this contract, verifies that the failed operation never began sendMedia,
has no remote message ID or temporary reservation, then resubmits the
same ciphertext once. It checks matching SHA-256, one successfully
uploaded source, a separate failed history row, and the complete grant
and independent-copy roundtrip. Unknown send outcomes remain nonretryable.
No production upload retention, retry endpoint, worker or gate was changed.

The synthetic transport regression passed 47 tests / 2875 assertions,
including the new stream resubmission case. A one-shot TCP fault is not
rearmed on a subsequent upload; a fresh connection with recovered traffic
is required before message publication. Genuine live transfer recovery
still requires a successful end-to-end run.

Live stream resubmission retest: actual TCP cut after 73,746 forwarded bytes,
with 74,956 bytes of renewed upstream traffic recorded by the relay. The
first upload failed before message publication, and the original operation
retry was rejected as expected. The browser resubmitted the encrypted
source, but this upload also timed out. PHPUnit reported 1 test / 104
assertions / 1 error, including an IPC restoration error. The launcher
also reported a temporary-directory cleanup error. The private pending
journal was absent; restoration and complete local cleanup are not
verified. This proves network interruption and renewed relay traffic,
not successful live transfer recovery.

### F.3.5 — Production transfer retry policy (2026-12-01)

Encrypted uploads now retain a quota-accounted, private ciphertext source
before dispatching the existing Telegram operation job. The source is
verified by size and SHA-256 at staging and before each new attempt; the
same operation, file and random_id are reused. The browser does not need
to retain or resubmit the body once accepted. This restarts the upload
attempt from the retained bytes; durable resume at an individual Telegram
part offset is not implemented. Prepared downloads retry the same
operation, discard failed partial preparations and verify ciphertext
before publication. Sharing grants still charge only authorized delivery.

Configuration (defaults):

```dotenv
TELEGRAM_UPLOAD_RETRY_MODE=encrypted
TELEGRAM_MAX_ATTEMPTS=5
TELEGRAM_TRANSFER_ATTEMPT_TIMEOUT_SECONDS=900
TELEGRAM_MAX_TEMP_USER_BYTES=2147483648
```

The mode is encrypted (default), all (explicit opt-in to staging
unencrypted uploads as well), or stream (legacy diskless bridge).
For the worker-managed Roxi runtime the attempt timeout bounds the
MTProto upload/download payload calls; it is not a guarantee of
cancellation of all personal-session IPC calls or of publication RPCs.
Retries use delays of 5, 10, 20 and 40 seconds with at most five total
attempts by default, respecting longer Telegram FloodWait delays.
Authorization/integrity errors are not retried. Uncertain message
publication remains needs_review, never an automatic resend. Successful
operations release temporary space; terminal failures retain a retryable
source for the existing one-hour cleanup grace period. Uncertain outcomes
require reconciliation. The shared private storage must be available to
the web process and worker, with adequate capacity and protected backups.

Regression: 55 targeted PHP tests / 493 assertions; full PHP suite
791 passed / 7096 assertions, 9 skipped; isolated browser and encrypted
sharing suite 53 tests / 3520 assertions. Tested repeated transient
failures, attempt exhaustion, exact staged bytes, backoff, quota,
tampering, unknown publication, and staged upload/download retries
through the real driver with synthetic MTProto failures. The isolated
sync harness delivers the same queued job at its eligible retry time;
live QA uses at most three attempts to bound the experiment. No production
Redis scheduling test or live staged recovery pass is implied by these
results. The encrypted-sharing release gate remains closed.

Live staged-upload retest: actual TCP cut after 65,554 forwarded bytes;
74,858 bytes of renewed traffic were recorded. The same upload operation
was delivered again after 5 seconds and 10 seconds, with its source,
checksum, file identity, random_id and temporary reservation preserved.
All three attempts exhausted the QA-specific retry budget with MTProto
timeouts before message publication. PHPUnit reported 1 test / 99
assertions / 1 error; the launcher exited 2 after 279.54 seconds. The
original QA transport restoration encountered an IPC endpoint error.
The remote pending journal remained absent. Automatic retry against
a real transport failure was exercised, but successful live recovery
and restoration are not yet verified.

### F.3.5 — Redis scheduling and personal transfer deadlines (2026-12-01)

A dedicated private Redis process (Unix socket, no TCP listener or
persistence) and the actual TelegramQueueConsumer now verify upload and
download retry scheduling. The test advances the application clock to
check delayed eligibility, rather than waiting for wall-clock backoff.
Telegram faults are synthetic. It checks retained bytes, the same
operation/file/random_id, one successful message publication, exact
download bytes, staging cleanup and empty queues. No deployed Redis or
worker is contacted. The personal-driver fake-session tests also verify
timeout retry, retained bytes, identity and cleanup. The configured
transfer deadline is now passed to non-IPC personal payload calls and
checked in personal upload read callbacks and before publication.
Full hard cancellation of IPC calls is still an open compatibility issue.

The isolated live QA adapter now experimentally passes native cancellation
to upload/download calls rather than merely abandoning a local Future.
MadelineProto 8.7's WrappedCancellation emits a PHP 8.5 deprecated
string-increment diagnostic; the QA-only serial transfer helper filters
only that diagnostic and restores the previous handler on exit. The
initial native attempt failed on this diagnostic; the subsequent upload
experiment exhausted all three deadlines before publication (1 test, 99
assertions, 1 failure, exit 1, 250.05 seconds). Bidirectional relay traffic
was observed but did not reach the 64 KiB deliberate-cut threshold. The
pending journal was absent after the run. This does not demonstrate live
TCP interruption/recovery or prove the upstream proxy is the sole cause.
The interrupted-download run also exhausted three initial upload attempts
(1 test, 99 assertions, 1 failure, exit 1, 248.63 seconds); it never
reached the download fault. No vendor files, shared proxy, primary worker
or production gate changed.

Regression: isolated Redis integration 1 test / 39 assertions; personal
storage-driver suite 11 tests / 72 assertions; targeted suite 46 tests /
523 assertions; full PHP suite 794 passed / 7153 assertions, 9 skipped,
exit 0; isolated browser/crypto regression 54 tests / 3559 assertions,
exit 0. Real live recovery and full personal IPC deadline remain open.

### F.3.5 IPC deadline and deployed worker follow-up (2026-12-02)

MadelineProto 8.7's remote Cancellation wrapper cannot reliably serialize
callbacks or subscriptions on PHP 8.5. The application now serializes only
an absolute monotonic deadline; each process creates its own native
TimeoutCancellation. Only upload/progress callbacks are wrapped by the
vendor IPC transport. Personal IPC uploads and downloads use this adapter;
non-IPC calls retain native cancellation. Source-stream reads also respect
cancellation. An IPC response has a five-second acknowledgement grace
period; expired deadlines are classified locally even when the vendor
exception serialization loses the original timeout cause. This adapter
uses internal MadelineProto 8.7 IPC APIs and requires regression checks on
dependency upgrades. The Unix-socket regression exercises real vendor
Client/Wrapper serialization and remote cancellation against a local
test peer, not a real personal Telegram account. No vendor files or
dependencies changed.

The dedicated QA session now allows 120 seconds for background RPC drops
(previously 25), while the payload attempt deadline remains 75 seconds.
This prevents background update RPCs from prematurely ending the earlier
transfer attempt. An initial live serializable-deadline upload test cut TCP
after 65,554 bytes and observed 74,915 recovered bytes, but a background
updates.getChannelDifference timeout terminated IPC and transport restoration
failed. No pending journal remained. The subsequent live interrupted-download
fixture passed: TCP cut after 67,718 download bytes, 67,495 bytes over a new
connection, retry after five seconds, 1 test / 494 assertions, exit 0
(207.528 seconds PHPUnit time). The full fixture verified content and cleanup.

The deployed user Telegram worker had reached systemd start-limit-hit after
DC4 connection failures. Reset and startup succeeded; Redis PING, Horizon,
worker heartbeat, session_loaded and roxi_connected were verified. A delayed
no-op TelegramOperationJob for an already completed download was pending
for five seconds then completed via the real worker, without changing
the operation's status, attempts or updated_at. No actual user file was
transferred. A local systemd drop-in and service template now disable the
restart limit and use a 30-second restart interval. The shared proxy and
encrypted-sharing release gate were not modified. Four SOCKS5 CONNECT
checks passed; they do not prove sustained MTProto reliability.

Regression: 40 targeted tests / 521 assertions; full PHP suite 808 tests
(799 passed, 9 skipped), 7189 assertions, exit 0; targeted PHPStan and Pint
passed; isolated browser/crypto regression 54 tests / 3559 assertions,
exit 0. The worker was then restarted while the queue and active transfer
counts were zero; the new process reported a fresh heartbeat,
roxi_connected=true and session_loaded=true. Full live personal-session
transfer, independent route comparison and security review remain separate
checks.

Final interrupted-upload retest: the deliberate TCP cut occurred after
65,554 upload bytes; 78,035 bytes were observed over a new connection.
The same staged source operation retried after five seconds, completed,
and advanced to recipient download and the controlled integrity fault.
The independent copy upload subsequently timed out twice, retried after
five and nine seconds, and the browser bridge closed before its final
response (Broken pipe, 1 test / 376 assertions / 1 error, exit 2,
376.779 seconds PHPUnit time). The dedicated IPC was restored and no
pending journal remained. This demonstrates source upload recovery, but
not a passing full interrupted-upload fixture or sustained route reliability.
Do not close the overall F.3.5 gate on this evidence alone.


### F.3.5 full source/copy and personal IPC follow-up (2026-12-02)

The previous Browser Bridge Broken pipe was caused by the live browser's
360-second budget expiring while the isolated synchronous driver was still
delivering bounded retries. The live client now has 900 seconds, the
browser driver 930 seconds (monotonic clock), and the single-fixture
launcher 1200 seconds including session bootstrap and remote cleanup.
The synthetic client remains at 90 seconds. Production attempt deadlines,
retry policy and encrypted-sharing release gates are unchanged.

The live interrupted-upload fixture reached PHPUnit success (1 test /
494 assertions, 212.351 seconds), including the independent recipient
copy, exact plaintext/ciphertext verification and remote cleanup.
The actual cut was after 65,550 upload bytes and 78,503 bytes were
observed over a new connection; the source operation retried after
five seconds. The launcher script was edited while this invocation
was running; a subsequent invalid invocation failed the isolation guard
and the overall command returned exit 2. The first PHPUnit result and
journal cleanup were confirmed, but a clean launcher exit still requires
a stable rerun.

The explicitly selected disposable-account personal fixtures exercise the
real PersonalTelegramStorageDriver, runtime manager, session client,
operation processor, leases and jobs. Only the session factory boundary
is substituted to reuse the previously authorized pinned QA Memory
session; no production PostgreSQL or Redis is used. They publish one
synthetic AES-GCM ROXIF001 document to the dedicated QA account's own
Saved Messages, verify its exact account, message ID, filename, size
and SHA-256, and clean only that document. The fault relay targets one
direction; same-operation retries preserve the staged ciphertext and
random_id. No existing Saved Messages are enumerated or downloaded.

```bash
tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=personal-interrupted-upload
tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=personal-interrupted-download
```

A personal write-ahead journal is created before publication. Unknown
sends remain blocked for manual review. For a known personal QA message,
the explicit recovery-only fixture validates the private journal and
pinned account and confirms the precise message identity before any
delete; it never guesses a message ID or clears unknown outcomes:

```bash
tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=personal-cleanup
```

Live personal interrupted upload cut at 65,550 bytes and recovered
69,754 bytes over a new connection; the operation retried after five
seconds and completed, then the actual Personal driver downloaded bytes
with matching SHA-256. Initial final cleanup assertion failed because
Telegram returned a messageService/messageActionHistoryClear tombstone
instead of messageEmpty (45 assertions, 1 failure, exit 1). The personal
client now recognizes only actual documents in the authenticated
account's Saved Messages, not service markers, empty documents, text
messages or other peers. Recovery verified that exact history-clear
marker and removed the QA journal (1 test / 3 assertions, exit 0).
Targeted Personal regressions: 20 tests / 81 assertions; full PHP
817 tests (808 passed, 9 skipped), 7198 assertions, exit 0.
Targeted PHPStan and two browser-budget unit tests passed.

The independent SOCKS route comparison is still open: no other
authorized local SOCKS endpoint was found and privileged proxy process
inspection is unavailable from the remote tool. Successful transfers
on one path do not guarantee sustained provider reliability.

Live personal interrupted-download rerun with the corrected Saved Messages
lookup passed (1 test / 46 assertions, exit 0, 138.302 seconds PHPUnit time).
The actual TCP cut was after 66,801 download bytes; 66,930 bytes were observed
on a new connection. The same operation retried after five seconds,
completed with matching SHA-256 and verified deletion of the exact QA
document. No production database, real user files or release gate changed.
Final isolated browser/crypto regression: 54 passed / 3559 assertions,
2 explicit live-only skips, exit 0.

Stable-launcher interrupted-upload rerun passed in full (1 test / 494
assertions, exit 0, 185.067 seconds PHPUnit time). TCP cut after 73,746
upload bytes; 78,083 recovered over a new connection. Same-operation retry
after five seconds, independent copy, controlled integrity failure,
subsequent download and remote cleanup all passed.

Final personal interrupted-upload rerun with the corrected lookup passed
(1 test / 46 assertions, exit 0, 129.844 seconds PHPUnit time). TCP cut
after 73,746 upload bytes; 69,656 bytes recovered on a new connection.
Same-operation retry after five seconds, upload/download SHA-256 match
and exact remote document deletion all passed. Both stable-launcher
reruns exited zero, with no pending QA journal. The four live directional
fixtures (sharing upload/download and personal upload/download) now have
passing exit-zero results. This verifies recovery on the tested route,
not sustained upstream reliability or full production persistence and
security release readiness. The idle local worker was restarted after
the lookup change; queue and active transfers were zero before restart,
and the new worker heartbeat, connection and session were healthy.


## Additional release validation (2026-12-02)

The explicit `--fixture=large` case uses 3,145,745 plaintext bytes (four
encryption chunks). QA-only ciphertext and bridge limits are bounded;
production size and attempt limits are unchanged. The real upload over
the existing SOCKS route exhausted all three 75-second QA attempts before
publication (1 test / 99 assertions / 1 failure, exit 1). No pending
publication journal remained. This is a failed live large-file case, not
evidence that the longer production attempt deadline must also fail.
The isolated synthetic suite, including this larger case, passed 55
tests / 3854 assertions with two explicit live-only skips (exit 0).

Firefox grant integration and local 34,603,009-byte streaming checksum
passed. WebKitGTK grant integration passed with an isolated D-Bus session
and browser profile; it uses synthetic HTTP responses, not Telegram.
Run `WEBKIT_BIN=/usr/lib/webkit2gtk-4.1/MiniBrowser node --test tests/frontend/encryptedSharingWebKit.browser.test.mjs`
on a suitable Linux desktop. Actual Safari/macOS/iOS and deployed
authenticated end-to-end testing remain separate gates.

Read-only proxy metadata shows only the existing authorized loopback
SOCKS5 route at port 2080. Upstream privileged logs and an independently
authorized alternate route remain unavailable. No public/random proxy
or direct fallback was used.

Deployment hardening: explicit trusted reverse proxy IP/CIDR allowlist
(default loopback, configure TRUSTED_PROXIES for remote ingress) replaces
wildcard trust; sensitive sharing pages/APIs/errors receive no-store,
no-referrer, nosniff, anti-framing headers and a limited CSP preserving
existing sandbox policies. This is not a full script-source CSP or
independent penetration test. Composer locked and npm production audit
reported no known vulnerability advisories. PHP regression before final
response-header changes: 810 passed / 7202 assertions, 9 skipped; final
targeted grant/device/contact/proxy tests: 31 passed / 898 assertions.


### Large live fixture retest and reversible SOCKS comparison (2026-12-02)

The previous large fixture had the same 75-second deadline as the small
fixture, despite containing seven Telegram upload parts. Keep the 75-second
interruption/small fixture budget and use 180 seconds for the bounded large
fixture, with matching RPC, synchronous test lease, browser and launcher
budgets. The production 900-second default and production retry/lease
configuration are unchanged. QA logs monotonic elapsed time and the
MadelineProto progress callbacks after Telegram confirms each part; a
successful TCP write alone is not counted as acknowledged upload progress.

The repeated real four-encryption-chunk fixture passed on the configured
SOCKS5 route (3,145,745 plaintext bytes, 3,145,873 ciphertext bytes,
seven Telegram parts per upload). All seven source parts were confirmed in
87.0 seconds; all seven independent-copy parts in 95.1 seconds. Both
completed on their first attempts, exceeding the former 75-second QA
deadline. The complete browser/Laravel/Telegram test including decryption,
checksum verification and remote cleanup passed (1 test / 299 assertions,
220.964 seconds PHPUnit time, exit 0). This establishes the prior QA
deadline as too short for the observed transfer, not a guarantee of
unlimited file sizes or sustained upstream reliability.

For comparison, supply the port of a second independently authorized
local SOCKS5 listener; the launcher never discovers or chooses public
proxies or falls back to direct access:

```bash
ROXI_QA_COMPARE_PROXY_PORT=2081 tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=large
```

Replace 2081 with the actual authorized alternate port. An explicit small
or multi-chunk fixture is also supported. The identical configured port,
invalid ports, synthetic mode and interruption runs are rejected.
The dedicated QA identity is verified on the original route, the
alternate profile is applied and verified after a QA-only IPC restart,
and the original route is restored in finally. Neither the QA config
file nor the application's shared proxy is rewritten. A real small
fixture through a temporary loopback pass-through to the **same upstream**
passed 479 assertions (21.066 seconds, exit 0), including expected integrity
fault/retry, independent copy, remote cleanup and verified restoration.
The temporary listener was closed; no pending QA journal remains.
A restart-related IPC worker exception was logged during restoration, but
the replacement daemon started and the original profile was verified.
This smoke test does not constitute a second independent route. No such
route was configured, and privileged upstream logs were unavailable.

Final targeted regressions: eight QA adapter tests / 46 assertions,
three browser-budget tests, Pint and launcher syntax/invalid-mode checks
passed. Full PHP regression was not rerun because these changes are
confined to the QA harness. Local Octane and the main Telegram worker
remained active and were not restarted. Production encrypted-sharing
release gate remains closed.


### Authenticated remote SOCKS5 endpoint comparison (2026-12-02)

The separately authorized second SOCKS5 endpoint accepted RFC 1929
authentication and Telegram DC4 CONNECT (0.14 seconds). A temporary
loopback relay forwarded SOCKS CONNECT through that authenticated remote
endpoint, without direct fallback. Credentials were read from a private
0600 temporary file and immediately unlinked; no credentials, address or
password were added to the repository or application database.

The same live large fixture (3,145,745 plaintext bytes, 3,145,873
ciphertext bytes) passed 299 assertions with exit 0 on both endpoints:

| Measurement | Original configured endpoint | Alternate authenticated endpoint |
| --- | ---: | ---: |
| Source upload, seven confirmed parts | 87.0 s | 165.2 s |
| Independent copy, seven confirmed parts | 95.1 s | 156.2 s |
| Full PHPUnit roundtrip | 220.964 s | 408.180 s |

Both alternate uploads completed on the first attempt within the same
180-second payload deadline. Final asynchronous progress callbacks
reported 100% just after the attempt-end log; the complete fixture
verified the actual published documents, exact downloads and cleanup.
The relay counted 21 successful CONNECT tunnels, 8,467,890 upstream bytes,
6,325,950 downstream bytes and 110 connection-handler exceptions. The
last counter includes EOF/timeouts and handshake termination; it is not
a count of failed application file operations. Provider-side causes were
not established. The comparison is one observation across different
SOCKS endpoints, not verification of physical upstream independence or
long-term reliability.

The dedicated QA IPC restarted onto the original configured port, with
restoration verified; a restart-related daemon exception was logged as
in earlier runs. Journal absent, temporary relay closed and script
removed. Main worker and Octane remained active. No production proxy
configuration or release-gate changes were made. The independent
security review, production E2E and stress testing remain open.


## Production-like real-service QA (2026-12-02)

Run from the checkout as an unprivileged user, with the installed
FrankenPHP binary, built assets, Chromium, PostgreSQL tools and Redis:

```bash
python3 tests/Live/run-production-like.py
python3 tests/Live/run-production-like.py --live
python3 tests/Live/run-production-like.py --live --interrupt-upload
```

The default uses synthetic MTProto responses; both live options require
the already pinned, dedicated private QA identity and two destinations.
The launcher copies source and built assets into a private disposable root;
it does not copy the deployment .env or storage. PostgreSQL and Redis
use separate private Unix sockets (no TCP); Octane and Reverb bind
loopback on distinct ephemeral ports. The disposable copy alone enables
the review candidate after validating the exact PostgreSQL database,
role, data directory and socket, Redis socket and disabled public port,
runtime paths and application config. The main gate is unchanged.

Chromium runs the existing real browser crypto scenario using native
HTTP via a local Vite proxy to Octane, not a feature-test HTTP kernel.
Fortify authenticates two fresh synthetic users with separate credentials
and password confirmation; actual cookies/CSRF headers are used. Redis
holds sessions, cache and queued jobs; a separate QA worker invokes the
real TelegramQueueConsumer and heartbeats/refreshes leases. Private
Reverb subscriptions use actual authenticated broadcast authorization
and reject the other user's private channel. Upload completion events
are required; prepared downloads follow the product polling contract.
No production worker is repurposed. The bounded QA runtime still allows
only the two pinned destination channels and exact run-created messages.

Initial synthetic attempt exposed a missing copy completion event in
the harness; the WebSocket parser was corrected for empty event payloads,
and subsequent synthetic passes received all required events. A separate
launcher attempt failed closed due to Python's temporary directory
suffix containing underscores; switched to mktemp matching the existing
QA root guard. Final guard hardening initially rejected FrankenPHP's
public-directory working directory; restricted it to the private root
or its public directory and reran successfully.

Live multi-chunk interrupted upload: real TCP cut after 73,746 bytes,
70,213 bytes recovered on a new connection. First payload attempt timed
out at 75 seconds before publication; same operation was retried by the
actual delayed Redis job and completed all three parts in 46.8 seconds.
All four PostgreSQL operations completed (source upload attempts 2,
recipient download 1, independent copy upload 1, copy download 1).
Browser passed selective disclosure, original/copy plaintext digests,
independent ciphertext, download limit and revocation. It received 13
private file-operation events including both upload completions. Final
database checks verified two devices/cards/files, distinct ciphertext
checksums, four completed operations, exhausted and retired grant,
no remaining challenges, and matching downloaded ciphertext digests.
Remote cleanup and original route restoration verified. Launcher exit 0
(190.35 seconds). A deliberate IPC restart generated the known
restart-related exception, followed by successful reconnection.
Final synthetic real-service run after isolation hardening passed in
16.03 seconds (6 private events, 2 completions, 4 completed operations).
The legacy isolated suite passed 57 tests / 3884 assertions, 2 skipped.

Successful runs stop disposable services and remove their private root.
Failures retain private diagnostics; known remote messages are cleaned
only after the worker drains; ambiguous publications remain journaled.
This is isolated production-like HTTP integration with a real
Telegram transport, not a deployed production instance: it uses the
QA-only gate substitution, a restricted runtime and queue-consumer loop,
synthetic users, loopback HTTP, and a scripted browser crypto scenario
rather than the finished Vue pages. Full deployed lifecycle, TLS/ingress,
larger real-service files, concurrency/load, visual UI QA, Safari and
independent security testing are still required. Do not enable the
production sharing gate based on this result.


## FILE-10A — Native pipeline feasibility

The selected direction is native Laravel tus ingress, not a separate
tusd process. The reviewed Laravel tus package streams its input but
uses physical file size for offsets and a separate append without an
atomic offset/append writer lock. It is not adopted. No dependencies
or production routes were changed.

The new PipelinedUploadSpool is an inactive local single-host primitive:
private 0700 directory, 0600 files, bounded 4 MiB append, exclusive
writer lock, independently published committed offset, fsync of payload
and checkpoint, truncate uncommitted tail on next writer, and 512 KiB
cancellable cooperative reads. It is not a production quota or
authorization implementation, nor a proof of power-loss durability
(the directory rename is not separately fsynced). The spool retains all
bytes, not a rolling buffer; cleanup/backpressure/PG coordination are
later integration work.

Run the bounded isolated live experiments sequentially (requires the
existing pinned dedicated QA account; never use the primary account):

```bash
tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=pipeline
tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=pipeline-parts
tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=pipeline-restart
vendor/bin/phpunit tests/Unit/PipelinedUploadSpoolTest.php \
  tests/Live/QaPipelinePartCheckpointTest.php \
  tests/Unit/Telegram/MadelineProtoIpcTransferTest.php
```

All live tests use the dedicated SOCKS5 route, one media socket and
one parallel upload chunk. Only random synthetic bytes are transmitted;
no user data or sendMedia/chat message is sent. Temporary uploaded
parts and uploadMedia references are subject to Telegram retention.
Local test sources/checkpoints are removed by the launcher.

### A.2 high-level IPC overlap

The earlier test had an arrow-closure capture bug: the inner callback
completed the acknowledgement future but the outer first-ACK variable
remained null. Return the actual ACK observation via DeferredFuture,
not a captured mutable variable. Also correct the ftruncate offset
type guard (PHPStan passes). Final live test passed 1/6 assertions:
1,048,593 total bytes, three parts, first ACK 33.333% at 34.4 seconds
while only 524,288 bytes committed; final two parts committed only
after ACK, all parts completed at 73.04 seconds. PHPUnit elapsed
74.161s, launcher exit 0. The spool's local SHA-256 matched source.
This is real Telegram transport and actual high-level uploadFromCallable
IPC, not browser/tus HTTP or end-to-end remote content verification of
this particular fixture.

### A.3 low-level stable part identifiers

MadelineProto's high-level uploadFromCallable generates a new file_id
for each invocation and exposes aggregate progress, not durable
individual part indices. It is suitable for overlapping transfer and
full-attempt restart, but not stable cross-attempt checkpointing.
A QA-only local checkpoint binds an integer file ID to account and
logical DC, file length, part index and exact acknowledged SHA-256.
Requests use 512 KiB nonfinal parts and the exact short final part,
saveFilePart through 10 MiB and saveBigFilePart above it (known total
parts). Both paths use the existing IPC client with the serializable
deadline. The FILE_RELATED flag may select a media DC; the QA caller
pins the logical DC and does not explicitly retry FileRedirect. The
actual media connection and cross-account/DC failover are not certified.

The small-file experiment reopens the checkpoint and replays part 0
with the same bytes and file ID, sends the final 17 bytes, then uses
messages.uploadMedia (not sendMedia) and downloads the reassembled
524,305-byte document to check SHA-256. The big-file experiment uses
a declared 10 MiB + 17 byte length (21 parts), checks only part 0 and
its identical replay; it does not upload/finalize all 21 parts.
The separate restart fixture ACKs part 0, reopens the private checkpoint
after restarting only the pinned QA IPC daemon, verifies the same
account and logical DC, skips retransmission of part 0, ACKs part 1
and verifies the reassembled remote SHA-256. Passed 1/14 assertions,
21.237 seconds PHPUnit, launcher exit 0. Part 0 ACK 14.74s and part 1
ACK 0.76s. No chat messages or production state changed.

The initial replay fixture passed 1/17 assertions (84.472s PHPUnit):
small ACKs 21.92/9.48/0.8s, big ACKs 28.2/16.89s. Its launcher was
edited while executing and exited 127 after PHPUnit success; rerun
against the final launcher passed 1/17 assertions, 48.727s PHPUnit,
49.57s launcher, exit 0. Final small ACKs: 10.54/15.98/0.45s;
big ACKs: 12.63/5.67s. Targeted non-network tests for spool, checkpoint and existing IPC adapter passed 13 tests,
51 assertions; targeted PHPStan, Pint and diff checks passed. Full PHPUnit regression passed 848 tests (839 passed, 9 skipped), 7,486 assertions.

For production, checkpoint only after Bool true, retain source and
immutable per-part digests, fence workers with operation leases, pin
session/DC/attempt generation, and use monotonic counters rather than
assuming a progress percentage identifies a part. Telegram part
retention is finite; replay missing/expired parts or restart a new
upload generation from retained bytes if affinity cannot be proven.
Do not assume the proof guarantees zero retransmission after an arbitrary
restart. Finalize only after full ingress and digest verification,
all parts acknowledged/reconciled, and existing random_id/uncertain-send
protection. Full worker crash with PostgreSQL checkpoints, actual
expiry, proxy/DC migration, full large-file finalization, and
controlled throughput/resource benchmark remain required. No public
feature gate was opened.


### A.4 controlled pipeline benchmark

Run the opt-in controlled benchmark (no network, application DB, or
account credentials required):

```bash
ROXI_QA_PIPELINE_BENCHMARK=1 vendor/bin/phpunit tests/Live/QaPipelineBenchmarkTest.php
```

This runs both sequential and pipelined transfers against the real
private spool, with bounded synthetic source files and independent
producer/consumer delays. The synthetic transport acknowledges only
after its simulated service delay. The source and reconstructed output
SHA-256 are checked on every run. Results include first ACK, ingress
completion, total elapsed time, exact peak committed-but-unacknowledged
backlog, optional producer wait, allocated PHP memory, sampled process
RSS and retained/allocated payload bytes. Timing comparisons are
observations, not brittle speed assertions. Six cases, 12 trials,
470 assertions, exit 0 (48.034s PHPUnit) on the first run.

The first run used /tmp (tmpfs). The rate targets below are MiB/s,
not measured WAN or Telegram throughput:

| Source / rates (in/out) | Chunk and initial buffer | Backlog cap | Sequential (s) | Pipeline (s) | Reduction |
| --- | --- | --- | ---: | ---: | ---: |
| 16 MiB / 16/16 | 512 KiB | none | 2.219 | 1.180 | 46.82% |
| 16 MiB / 16/16 | 4 MiB | none | 2.151 | 1.390 | 35.38% |
| 32 MiB / 32/8 | 512 KiB | none | 5.435 | 4.412 | 18.82% |
| 32 MiB / 32/8 | 512 KiB | 8 MiB | 5.432 | 4.373 | 19.50% |
| 32 MiB / 8/32 | 512 KiB | none | 5.425 | 4.185 | 22.86% |
| 64 MiB / 32/32 | 4 MiB | none | 5.003 | 2.950 | 41.04% |

For the balanced 16 MiB case, first simulated ACK was 0.071s with
512 KiB chunks vs 0.300s with 4 MiB chunks. The smaller chunk also had
a lower observed PHP allocation peak (28.5 MiB vs 36.5 MiB).
PHP memory_get_peak_usage(true) is the allocator footprint, not actual
payload-only memory; RSS is sampled at 50ms and includes shared pages.
On the 64 MiB trial the allocator peaked at 36.5 MiB and RSS at
65.7 MiB, while all 64 MiB remained in spool. Input fixture files are
separate test artifacts, not included in spool occupancy.

Slow Telegram with the same 32 MiB input accumulated 24.5 MiB of
unacknowledged backlog without a cap. An 8 MiB synthetic admission
watermark reduced this to 8 MiB (67.35%) and delayed ingress by about
2.2s without a material total-time penalty in this run. Both retained
all 32 MiB in their spool. This is a prototype of backpressure on
unacknowledged bytes, not a way to shrink retained disk usage; it
does not exercise HTTP retries or proxy buffering.

The second run used a mode-0700 disposable directory under the user's
cache on the actual Btrfs/LUKS filesystem (outside application storage).
All 12 trials passed, 470 assertions, 51.385s PHPUnit:

| Scenario (same order/rates as above) | Sequential (s) | Pipeline (s) | Reduction |
| --- | ---: | ---: | ---: |
| 16 MiB balanced, 512 KiB | 2.595 | 1.374 | 47.05% |
| 16 MiB balanced, 4 MiB | 2.408 | 1.526 | 36.63% |
| 32 MiB slow Telegram | 6.093 | 4.407 | 27.67% |
| 32 MiB slow Telegram, capped | 5.839 | 4.300 | 26.36% |
| 32 MiB slow ingress | 5.766 | 4.704 | 18.42% |
| 64 MiB balanced | 5.241 | 3.120 | 40.47% |

Btrfs backlog was 20.5 MiB uncapped and 8 MiB capped; both still
retained 32 MiB. All 64 MiB of the larger spool were allocated and
retained; allocator peak remained 36.5 MiB. The reported allocated
bytes are filesystem stat blocks, not device-level physical writes
(including copy-on-write, metadata or filesystem overhead). No shared
disk was filled or existing data modified. The test removes its source
and spool after each trial. The local filesystem had approximately
44 GiB free before this bounded experiment.

### A.4 real Telegram comparison

```bash
tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=pipeline-benchmark
```

A single paired experiment, 3,145,745 identical random bytes, seven
parts, same pinned QA personal session and loopback SOCKS5 path, one
configured vendor upload parallel chunk. The producer commits 512 KiB
chunks at a controlled 64 KiB/s target (last 17 bytes separately).
Sequential starts IPC only after all ingress; pipelined starts at
time zero, waits for committed ranges and proceeds independently of
the producer. Both trials use fresh temporary upload IDs. Timings
exclude session setup, publication and download; the input was held
in memory in this bounded live experiment. No sendMedia or uploadMedia
is performed. All seven part acknowledgements and local SHA-256
were verified for each run. Actual remote reassembly was independently
verified in the preceding A.3 experiment, not repeated here.

| Metric | Sequential | Pipelined |
| --- | ---: | ---: |
| Ingress (s) | 48.009 | 48.006 |
| First Telegram ACK (s) | 57.859 | 13.939 |
| Committed bytes at first ACK | 3,145,745 | 524,288 |
| All parts acknowledged (s) | 146.352 | 63.173 |
| PHP allocator peak | 53.5 MiB | 53.5 MiB |
| Sampled caller RSS peak | 85.53 MiB | 86.09 MiB |
| Retained payload bytes | 3,145,745 | 3,145,745 |
| Allocated payload bytes (tmpfs) | 3,149,824 | 3,149,824 |

Observed time reduction 56.83% (83.179 seconds). This is **not**
a causal throughput estimate: sequential remote transport alone took
98.343s after ingress, and the two sequentially scheduled trials
experienced different Telegram/proxy service times. For fixed
independent rates, ideal overlap alone saves at most 50% of the sum
of the two transfer times; startup/buffer costs reduce that bound.
The credible controlled range across the two filesystem runs is
18.42–47.05%; actual results depend on both links. Repeated randomized
AB/BA WAN trials, more sizes and multi-transfer tests are still needed
before claiming production speed or resource capacity.
PHPUnit passed 1 test / 11 assertions, 210.016s; launcher exit 0,
212.31s. The caller RSS sample excludes the IPC daemon, kernel buffers,
Octane, database and Redis. Spool is on tmpfs in this live fixture;
the separate Btrfs experiment covers local file allocation/fsync only.

Design decisions for FILE-10B/C:
- Start with one available full 512 KiB Telegram part (or a shorter
  entire final file), rather than requiring 4 MiB before forwarding.
  Default browser chunk proposal 1 MiB; tune in the 512 KiB–4 MiB
  range in actual HTTP benchmarks. Maximum initial ingress chunk 4 MiB.
- Retain all committed bytes until durable finalization or explicit
  retirement. Reserve declared length (ciphertext length when protected)
  against per-user/global quotas before accepting any bytes.
- Keep an independently measured exact acknowledged-byte backlog for
  low-level parts, not the physical file size or aggregate progress.
  An 8 MiB per-transfer watermark is an opt-in tuning candidate, not
  a hard production default: when Telegram is offline, a user may
  prefer completing browser upload into a fully reserved spool.
  For pressure responses preserve offset and use a bounded retry delay,
  not a long request holding an Octane worker or database lock.
- Keep Telegram part size 512 KiB and one in-flight acknowledged-part
  slot initially on the tested proxy. Tune concurrency separately; the
  vendor high-level upload_parallel setting controls pending writes,
  and is not proof of a bound on all unacknowledged RPCs.
- Retain native high-level IPC for baseline/full-attempt fallback.
  The low-level coordinator must persist per-part ACKs, bind account,
  logical and actual route/DC/generation, and fence leases; expiry or
  redirect cannot silently reuse the old checkpoint.
- Enforce cancellation and admission independently of any long wait.
  FILE-10B must define atomic DB/spool reconciliation and immutable
  committed bytes; FILE-10C/D must reconcile expired parts and preserve
  stable publication random_id and uncertain-send handling.

Neither the synthetic benchmark nor the live bounded transport trial
exercises the eventual HTTP ingress stack, multi-user production load,
full big-file finalization, Telegram temporary part expiry, storage
power loss or real encrypted-browser resume. No new dependency,
production route or release flag has been enabled.


## FILE-10B — Native tus ingress candidate

The first native Laravel ingress implementation is available as an
inactive candidate. No tusd, PHP package, frontend dependency or
Telegram publication is introduced. Existing multipart upload remains
the working default. The workstation migration was applied after
regressions passed and no active/queued operations were observed;
both flags remain false. Local services were restarted, TLS health
returned 200 with explicit certificate verification, Horizon reported
running and all four services active.

### API and configuration

Same-origin authenticated web routes retain the existing session
authentication and CSRF middleware. A future client must supply
its XSRF header on state-changing requests. OPTIONS at the collection
and resource returns supported version/extension/maximum. POST
creates a reservation using Tus-Resumable: 1.0.0, Upload-Length
(positive known byte length) and Upload-Metadata (canonical
base64 values for connection_id, filename and optional directory_id).
POST body must be empty; unsupported deferred length/concatenation
are rejected. Location is relative to the application. HEAD returns
Upload-Offset, Upload-Length, Upload-Metadata and Upload-Expires.
PATCH takes Upload-Offset and application/offset+octet-stream,
limits the request to 4 MiB and responds 204 with the committed
offset. A stale offset returns 409. DELETE retires the reservation
and deletes only the associated private spool. Successful responses
are private/no-store; exceptions on this surface are reduced to
empty protocol error responses. Unsupported version is 412,
oversize 413, wrong PATCH media type 415, exhausted global
capacity 507. Expired/retiring resources are 410 until removed,
then 404. Absolute expiration is set at creation.

```dotenv
ROXI_TUS_ENABLED=false
ROXI_TUS_ALLOW_PLAINTEXT=false
ROXI_TUS_MAX_GLOBAL_BYTES=4294967296
ROXI_TUS_MIN_FREE_BYTES=67108864
ROXI_TUS_TTL_HOURS=24
```

These settings are intentionally not a production launch configuration.
The candidate only admits unencrypted non-Bot connected destinations
and rejects protected connections even if enabled. No server
decryption is introduced. Protected metadata can exceed normal
HTTP header limits, so the protected-upload registration contract
must be designed separately before enabling it. Full-file hashing,
zero-length uploads, optional checksum/concatenation/deferred-length
extensions, and tus-js-client UI integration are not implemented
in this step.

### Durable state and reservation design

Migration creates resumable_uploads and a singleton capacity-lock
table. Creation serializes the native global cap and uses the
existing user lock and capacity action; full declared length counts
against the existing user storage, active-operation and temporary
space budgets, including legacy uploads. Global cap covers native
reservations only; the free-space check is conservative and not
a physical OS reservation or a guarantee against concurrent external
disk consumption. User/connection ownership and connected state,
non-Bot method, destination account/chat identity and optional folder
ownership are checked before each HEAD/PATCH. Reservation preserves
the existing permanent connection encryption lock. Connection deletion
is blocked while a native reservation exists. Account/destination
records are not cascading FKs: the reservation must remain to
account for private bytes until cleanup. Expired/deleted-owner/deleted-
connection reservations are retired by files:cleanup-resumable-uploads
(scheduled every five minutes); explicit termination remains possible
after destination changes. Mark retiring in a committed transaction
before deletion; keep reservation on cleanup failure, release only
after safe deletion. Scheduler deployment and filesystem monitoring
remain operator responsibilities.

Storage uses a server-generated UUID directory under the private
local disk, 0700 directories, 0600 payload and checkpoint. The app
reads a bounded PATCH body before taking DB locks. A DB transaction
locks the user, reservation and destination, then the spool writer
uses an exclusive file lock. Payload/checkpoint files and directory
entries are fsynced before offset publication in PostgreSQL.
PostgreSQL is the authoritative client-visible offset. If a DB
transaction fails after spool checkpoint publication, the next
writer at the DB offset truncates the uncommitted tail and replaces
it; missing committed bytes fail closed rather than returning a
smaller offset. A process crash while creating the initial spool
may leave an incomplete private directory; it fails closed and is
eligible for explicit termination/expiry, not silently rebuilt.
No power-loss certification or distributed filesystem support.
The PoC read() trusts its local checkpoint; FILE-10C must introduce
a DB-committed range reader and durable worker fencing before use
with this ingress, since an ahead-of-DB local checkpoint is not
safe to forward.

Caddy templates bound tus request bodies to 4 MiB and remove
Upload-Metadata and response Location from access logs in addition
to existing sensitive fields. The installed Caddy/FrankenPHP binary
adapted the configuration successfully. Application limit is
verified by feature tests; real wire buffering, edge responses,
timeouts, external reverse-proxy and Caddy logging of these exact
new requests still require integration validation.

### Verification

```bash
vendor/bin/phpunit tests/Feature/Files/TusIngressTest.php \
  tests/Unit/PipelinedUploadSpoolTest.php tests/Feature/Files/UploadFlowTest.php
tests/Concurrency/run-postgres.sh --http
tests/Concurrency/run-postgres.sh
```

Targeted 37 tests/226 assertions, full suite 860 total (851 passed,
9 skipped)/7613 assertions, exit 0. Targeted PHPStan and Pint passed.
Isolated PostgreSQL HTTP kernel: 44 tests/1136 assertions, exit 0.
This is application HTTP kernel, not real HTTP over sockets.
Independent PostgreSQL processes contended on actual DB locks
(pg_blocking_pids checked): global admission gave one 201 and one
507; same-offset append one 204 and one 409, exact resumed SHA-256
and reservation retirement. All 22 concurrency checks passed.
The real HTTP Octane harness addition was blocked by the remote
execution tool and the incomplete launcher edits were removed.
No unverified harness is checked in. Real tus wire/client and
browser retry validation, protected source admission, worker
pipeline/finalization, and full release QA are still open. Neither
candidate flag nor encrypted-sharing release gate was opened.


## FILE-10B.2 — Protected ingress and wire validation

This supersedes B.1's plaintext-only restriction and blocked local HTTP
harness. Candidate remains disabled. No Telegram sends, worker integration,
browser UI, or project dependency changes in this phase.

### Registration contract

For protected connections, authenticate and POST JSON to
`/files/tus/register` with the existing CSRF header. Body cap 128 KiB,
strict top-level keys, no query parameters. Required fields:

- length (complete ciphertext length), connection_id, filename;
  optional directory_id.
- encryption_header (canonical base64 of the 64-byte ROXIF001 public
  header), expected_sha256 (lowercase hex digest of the complete
  ciphertext).
- For contents_and_metadata, filename is an opaque identifier and
  protected_metadata is required (version/salt/iv/ciphertext, existing
  envelope shape and canonical base64). Plaintext MIME and extra
  plaintext metadata fields are rejected. For contents-only, protected
  metadata is rejected and plaintext_mime is optional.

Return 201 and a relative Location at the existing tus resource.
Use tus-js-client uploadUrl with the same retained ciphertext and
no fallback creation endpoint for this registered upload. HEAD
does not echo the JSON descriptor. Full declared ciphertext length
counts against the shared quota. The separate JSON registration is a
RoxiFile application contract, not a tus creation extension.

The common encrypted format inspector now also accepts a public header
and declared length (existing legacy upload validation retained).
Header/version, connection binding, length and format are validated
before reservation. Each PATCH that overlaps the header must match
the corresponding declared bytes before storage; the stored committed
prefix is checked on reopening. Connection identity and encryption mode
are revalidated on every HEAD/PATCH. No server decryption and no keys
or vault passwords are accepted by the API.

The final PATCH computes SHA-256 over the full retained source for
both plain and protected uploads. Protected completion requires the
expected digest. A final mismatch returns 460 and the database does
not advance the offset or mark the upload received; the ahead-of-DB
tail can be replaced at the same offset. If an earlier committed
chunk is already wrong, cancel and start a fresh upload; no arbitrary
rewind. The hash is synchronous under the admission/row transaction
for the existing bounded file limit; measure final-request latency
and lock contention with larger files later. Upfront protected
registration assumes the client can hash the already staged ciphertext
before starting ingress. It does not prove authenticity or that an
untrusted sender encrypted its body: AES-GCM and metadata authentication
remain exclusively client-side.

OPTIONS now advertises checksum, sha1 and sha256. Optional
Upload-Checksum verifies each complete PATCH before touching storage;
invalid algorithm/encoding returns 400, mismatch 460. No checksum
trailers. Empty ordinary file admission remains unsupported; zero-byte
encrypted plaintext is allowed because ROXIF001 ciphertext is 80 bytes.
No concatenation/deferred length/creation-with-upload support.

New additive migration adds encryption_mode, encryption_header,
expected_sha256, checksum, protected_metadata and plaintext_mime
to resumable_uploads. Existing reservations default to none. The
additional environment flag ROXI_TUS_ALLOW_ENCRYPTED=false permits
independent policy control for existing encrypted destinations when
enabled later. ROXI_TUS_ENABLED and ROXI_TUS_ALLOW_PLAINTEXT remain
false. The migration and new setting were applied locally while no
active transfer or reservation was present. All four services were
restarted; HTTPS health 200 (certificate verification 0) and Horizon
running. The legacy upload path is unchanged.

### Real wire QA

```bash
PYTHONDONTWRITEBYTECODE=1 python3 tests/Live/run-production-like.py --tus-ingress
```

This opt-in harness refuses live Telegram and the other QA modes.
It reuses the guarded disposable application copy, private
socket-only PostgreSQL/Redis, and loopback Octane/FrankenPHP/Caddy
with four workers. No Telegram worker is started. The official
tus-js-client@4.3.1 and its dependencies are installed only inside
the disposable root, lifecycle scripts disabled (registry access
required); no repo manifest, lockfile or node_modules change.
Synthetic accounts are seeded only after isolation checks. Login
and CSRF use real Fortify session cookies. Node WebCrypto uses
the actual contentsEncryption.ts library, not synthetic encryption.

Final run exit 0 (13.65s launcher). A 1,048,593-byte random
plaintext produced 1,048,689 bytes of ciphertext, and the real
encrypted metadata had 36,552 base64 characters. Registration
returned 201. First official client HEAD/PATCH accepted 524,288
bytes, then paused. A separate raw HTTP request declared another
524,288-byte PATCH, sent only 65,536 bytes and closed the TCP socket.
HEAD still returned 524,288. The private Octane server was stopped
via its guarded state/admin address and restarted; HEAD retained
the same committed offset. A fresh login and new tus-js-client
process sent HEAD then PATCH at offsets 524,288 and 1,048,576
(524,288 and 113 bytes); no replay of the first committed chunk.
Exact spool bytes and full database SHA-256 matched; authenticated
client decrypted the actual spool ciphertext and stored database
metadata successfully. Termination removed the spool/reservation.
No file or operation rows were created.

Wire checks: missing CSRF 419, foreign registration and HEAD 404,
wrong per-chunk checksum 460 (offset unchanged), 4 MiB + 1 byte
PATCH 413 (offset unchanged), 4 MiB accepted and final one-byte
PATCH successful. The Caddy templates also redact X-Xsrf-Token,
X-Csrf-Token and Upload-Checksum. Nineteen marked real access-log
records from both private web instances preserved status/timing
but did not expose URI, sensitive headers or response Location.
This verifies those access records, not all external logs.
All successful private QA directories were removed.

Endpoint tests: 17 / 203 assertions. Full PHP regression:
865 tests (856 passed, 9 skipped), 7,689 assertions, exit 0.
Private PostgreSQL HTTP kernel: 49 / 1,212 assertions, exit 0.
All 22 independent PostgreSQL concurrency checks passed. Targeted
PHPStan, Pint, JS/Python syntax and diff checks passed.

This is actual Node tus client/HTTP wire and local server restart,
not browser UI/OPFS resume, TLS/external reverse proxy testing or
a complete slow-client/timeouts benchmark. Those are release gates.
The mandatory full-source digest and header checks do not make
the local checkpoint safe for forwarding before the DB commits.
FILE-10C must fence a reader on the authoritative DB offset and
validated full protected header, maintain durable Telegram part
checkpoints and prevent retirement/cleanup racing active workers.
FILE-10D must finalize and convert reservations atomically without
duplicate publication. All three native tus flags remain disabled.


### Data-center and IPC diagnostic (2026-12-02)

The previous FILE-10C live attempt timed out in the QA setup
`fullGetSelf()` before any pipeline part was sent. Local IPC calls
were responding in milliseconds; the SOCKS5 handshake and TCP CONNECT
were successful. This is a remote MTProto response failure, not a
demonstrated local IPC connection failure.

The three legacy environment entries MTPROTO_SERVER_ADDRESS,
MTPROTO_SERVER_DC and MTPROTO_PUBLIC_KEY had no runtime consumers in
the repository. This describes the prior state; the later
experimental native media pin is documented below and is disabled by default. Removed their placeholder assignments from .env.example;
existing local .env values are preserved for reference/external tools.
MadelineProto initializes a fresh production connection at DC2 but
negotiates account/DC migration and uses persisted session state.
Do not override the DC or Telegram public keys with app-registration
metadata. The production Roxi and isolated QA sessions are independent.

Read-only IPC diagnostics on the existing main session (no API
constructor, settings update or restart) and the dedicated pinned QA
session used the same SOCKS5 127.0.0.1:2080, no direct fallback.
Both reported current DC4. Explicit help.getNearestDc calls returned:

| Session | Requested DC | Responding DC | Seconds |
| --- | ---: | ---: | ---: |
| Main | 2 | 2 | 8.088 |
| Main | 4 | 4 | 0.513 |
| QA | 2 | 2 | 2.812 |
| QA | 4 | 4 | 0.771 |

Main returned nearest_dc=4 from both explicit requests. A separate
USER_RELATED call (the vendor routes via its stored authorizedDc)
returned this_dc=4 for main (1.526s) and QA (0.667s). This verifies
the responding authorized route, not a direct read of the IPC
server's internal loginState object. Main current DC remained 4.

A disposable QA-only 4 KiB random part sent to media DC -2 returned
FileRedirect after 5.851s; a repeat explicitly confirmed redirect
target -4. An independent temporary part to -4 received Bool true
after 1.976s. No document/message was created and no main-account
upload was attempted. These observations are single samples, not
a network benchmark or proof of a permanent fix to the earlier outage.
The previous timeout's exact proxy/network cause remains unproven.

For native worker part forwarding, distinguish the vendor's current
DC from the authorized DC; the high-level upload implementation
starts from loginState.authorizedDc and prefers the corresponding
media DC when available. Do not silently force DC2 or reuse a
checkpoint across a redirected route. Future route resolution and
generation recovery must retain this distinction. Telegram documents
DC migrations and DC-local temporary parts at
https://core.telegram.org/api/datacenter .

The guarded FILE-10C fixture was repeated after these diagnostics:
`tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=pipeline-worker`.
QA preflight passed. The actual candidate worker acknowledged the
first committed 512 KiB before the final ingress bytes were supplied
(52.5s), preserved its file ID/checkpoint across coordinator recreation,
acknowledged both parts and verified remote reassembly SHA-256.
PHPUnit 1 test / 18 assertions, 66.580s; launcher 67.45s, exit 0.
The fixture uses isolated DB state and a dedicated real personal IPC
session, not the deployed primary worker. No sendMedia publication.
This establishes recovery of connectivity in the observed run, not the
permanent stability of the proxy. The candidate migration, local
deployment and commit remain separate from this diagnostic.


## FILE-10C — Temporary part coordinator

Native tus ingress and Telegram forwarding are now connected behind
independently disabled gates. The coordinator is part of the existing
TelegramQueueConsumer, not a second owner or a job per PATCH. The
consumer checks the normal Redis queue first, then polls the durable
DB every 0.5s when there is capacity and no native part RPC active.
It shares the existing worker concurrency limit. One bounded
temporary part RPC per turn, no DB transaction across network I/O.
If ingress has not supplied a complete part, no slot waits for bytes.
Queue saturation can delay native forwarding; multi-user fairness and
large-transfer throughput require release benchmarking.

The additive migration stores acknowledged bytes, Telegram state,
file ID, authenticated self ID, media DC, HMAC route fingerprint,
generation creation time, ordered SHA-256 digests, pending digest,
lease token/expiry, available-at, attempts and sanitized error kind.
Use a random positive 64-bit file ID once per generation, 512 KiB
parts and known total parts with saveBigFilePart above 10 MiB.
Admission also bounds the source to 4,000 parts. Start once one full
part is committed, or for a fully received short file; there is no
independent initial-buffer tuning yet. Read only the DB-authorized
offset under the row lock, with the full protected header validated.
The local spool checkpoint ahead of PostgreSQL is never consumed.

The worker claims a DB lease for the configured deadline plus 30s,
commits the immutable pending part identity/digest before its RPC,
and advances the exact ACK cursor only on Bool true with the current
lease and destination still valid. No network yield inside these
transactions. A stale token or expired lease cannot acknowledge a
part. Lost worker ownership invalidates the process-local coordinator;
the lease expires before a new owner may claim it. Retiring uploads
retain source and reservation while a lease is live. A lost ACK can
retry the same file ID, index and digest after backoff; unknown or
permanent errors stop rather than guessing. The generation age cap
is one hour, not a guaranteed Telegram retention period. A route
change or FileRedirect fails closed; route_redirected is recorded
without changing file ID or advancing acknowledged bytes. Recovery
with a new generation or expired part replay is FILE-10D.

The native Roxi transport reads the installed MadelineProto
loginState.authorizedDc and requires a corresponding media DC.
Personal IPC uses a deadline-bound help.getNearestDc with USER_RELATED
routing (vendor chooses authorizedDc) and uses the responding this_dc,
not nearest_dc or getDataCenterId/currentDatacenter. This adds a
read-only network RPC for each part on personal sessions, deliberately
favoring correctness over throughput initially. No silent redirect
or fallback to another route. The route fingerprint includes session
identity, proxy and transport settings without persisting credentials.
This checks logical affinity/configuration, not physical proxy egress
identity. Internal MadelineProto interfaces are version-sensitive
(8.7.0 tested); revalidate on upgrades. Only existing authenticated
worker-owned sessions are used. Personal session bootstrap and native
DC discovery can still encounter network stalls; release stress and
crash testing remain necessary.

Owner-authorized tus responses expose Roxi-Telegram-Offset and
Roxi-Telegram-State, independent of Upload-Offset. These are polling
headers, not Reverb progress or a completed-file API. Optional
backpressure limits committed-minus-acknowledged bytes (minimum
effective cap 4 MiB), returns 503 Retry-After: 3 before advancing
offset, and does not shrink the fully reserved/retained source.
Default zero permits ingress to finish while Telegram is offline.

```dotenv
ROXI_TUS_FORWARD_ENABLED=false
ROXI_TUS_PART_TIMEOUT_SECONDS=90
ROXI_TUS_MAX_PART_ATTEMPTS=5
ROXI_TUS_BACKLOG_BYTES=0
```

Local additive migration batch 39 applied after no active operations,
no queued Telegram jobs and no reservations were confirmed. Existing
.env DC/proxy/credentials retained; the four new settings were added,
all native candidate flags remain false. All four services restarted,
TLS /up 200 verification 0, Horizon running, cleanup command
succeeded, .env mode 0600. No worktree or dependencies added.

Verification: targeted tus and IPC 33 tests / 353 assertions;
full PHPUnit 878 total (869 passed, 9 skipped), 7,815 assertions,
exit 0; isolated PostgreSQL HTTP kernel 60 / 1,330 assertions and
23 independent DB checks, exit 0. Two concurrent workers obtained
only one lease, stale results and duplicate offsets were fenced.
Targeted PHPStan and Pint passed. Tests include source corruption,
route redirect/change, lost ACK, replay, invalidated ownership,
retirement, big-file part shape and backlog. The earlier real
candidate test passed before the authorized-route correction; the
final repeat with corrected route also passed:

```bash
tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=pipeline-worker
```

Actual personal QA IPC/worker coordinator, first 512 KiB ACK at
78.98s while ingress still receiving, remaining 17 bytes committed
afterward, same file ID across coordinator recreation, ordered digests
and remote reassembled ciphertext SHA-256 equal. PHPUnit 1/18
assertions, 95.036s, launcher 95.79s, exit 0. Test uses private SQLite
state, real Telegram personal session and existing consumer, no
deployed worker process restart or real main-account upload. Only
messages.uploadMedia and download for verification, no sendMedia
publication, File/FileOperation creation or release on completion.
QA sandbox removed and no pending message journal. The network was
slow; the prior outage is not permanently resolved or causally
attributed to one proxy/DC issue. Big-file complete reassembly,
system-account native transport live QA, real PostgreSQL/worker
crash/restart, expiry recovery, final digest/part revalidation,
idempotent publication, atomic reservation conversion, cleanup and
UI remain FILE-10D–F gates. No production flag opened.


## FILE-10D.1 — Worker crash recovery

The native part coordinator already reclaimed abandoned DB leases.
Corrected a deadline window: the monotonic attempt deadline now
starts when the claim is created, not when its consumer fiber
eventually begins execution. It travels with the process-local claim;
the persisted DB lease retains the existing extra 30-second grace.
An already expired claim cannot initiate a transport call. Repeated
abandoned claims consume the bounded attempt budget; exhaustion
retains source, reservation and pending checkpoint rather than
discarding bytes. No schema or environment setting change.

```bash
PYTHONDONTWRITEBYTECODE=1 python3 tests/Live/run-production-like.py --tus-recovery
```

Opt-in isolated real-service harness: actual PostgreSQL/Redis,
Octane HTTP, session/CSRF, existing TelegramQueueConsumer,
real WorkerLock and native forwarding action. Only temporary
part transport substituted with a private disk-backed remote store
and fsynced call journal. Actual client WebCrypto generated
1,048,689 ciphertext bytes and encrypted metadata. No real Telegram
traffic, session, sendMedia or main application resources.
The first worker acknowledged part 0; after the destination accepted
part 1 but before the DB ACK, the launcher SIGKILLed its exact child
process. DB cursor retained 524,288 bytes, same file ID, pending
digest, one attempt, live lease. A premature replacement was denied
by the Redis worker lock. Authenticated browser finished the final
ingress chunk while worker down; foreign HEAD/DELETE denied.
Real cache TTL (5s fixture) and DB lease (10s timeout + 30s grace)
expired naturally; no forced lock release, timestamp edit or simulated
time. Replacement initially did not replay the still-leased part.
After expiry it replayed part 1 with identical ID/index/digest and
sent final part 2. Journal [0,1,1,2], exactly 3 unique remote parts,
different worker PIDs, zero replay of acknowledged part 0.
Final DB cursor/digests and SHA-256 matched; reconstructed ciphertext
and protected metadata authenticated by actual client crypto.
Spool retained until explicit owner termination, reservation removed,
no File/FileOperation rows. Worker drained normally; successful
private sandbox removed. Final recovery scenario 44.348s, full
launcher 59.75s exit 0. First harness attempt failed during rapid
HEAD polling; slowing polling below the actual route throttle
resolved the harness failure, without changing application limits.
This is a real process crash with synthetic transport, not real
Telegram's retention or replay guarantee. Live failure/restart and
generation recovery remain D.2/D.6. Prior live C evidence remains valid.

Targeted 30 tests/346 assertions; complete PHPUnit 880 tests
(871 passed, 9 skipped), 7,840 assertions; isolated PostgreSQL HTTP
kernel 62 tests/1,355 assertions; 23 independent PostgreSQL checks;
targeted PHPStan and Pint passed. Local worker restarted after
idle/disabled gates verified, other services remain active,
HTTPS health 200 with certificate verification, Horizon running.
All candidate gates remain disabled. No new dependency or migration.


## FILE-10D.2 — Generation recovery

The native part coordinator now replays retained source into a
new temporary Telegram generation when the current generation
exceeds its conservative age limit, its verified authorized media
DC or route fingerprint changes, or a typed FileRedirect or
FILE_PART_<number>_MISSING is received. Other RPC errors, including
FILE_PARTS_INVALID, are not treated as expiry. A normal transient
network failure still retries the same ID/index/digest. A changed
authenticated self ID, unauthorized destination, invalid redirect
or corrupted source fails closed. No server-side decryption.

Additive migration stores telegram_generation (starts at 1),
telegram_source_digests, telegram_authorized_media_dc,
telegram_redirect_dc, telegram_recovery_reason and
telegram_generation_reason. The independent source digest ledger
preserves acknowledged and uncertain part hashes across generation
rotations. Existing C-era checkpoint digests are imported on first
use; consistency checks reject mismatches. Under the currently
valid DB lease, destination authorization and verified account,
the worker allocates a different random 64-bit file ID, resets only
Telegram ACK cursor/current-generation digests and preserves the
entire ingress offset, ciphertext, quota reservation and source
ledger. Previously seen ranges must match their original digest
before each replay. The new state and pending digest are committed
before the RPC. Old temporary parts are abandoned to Telegram's
retention policy, never combined with new generation parts.

A valid server redirect is recorded with backoff; the old
checkpoint survives until the next authorized attempt. The
redirect target is used only if the previous authorized DC and
route fingerprint still match, then pinned for that generation.
If the route changed again, resolve from the newly verified
authorized DC instead. Limit explicit production DC IDs to
nonzero +/-1..5 and require native DC availability. Personal IPC
uses the existing authenticated route and explicit RPC target.
The route fingerprint checks settings/session name and self ID,
not physical egress or an independent auth-key fingerprint.
Session-key replacement or Telegram-side retention loss without
an explicit error cannot be reliably detected here; D.3 must
reconcile missing parts before publication. No automatic proxy
selection/failover or forced DC2.

```dotenv
ROXI_TUS_GENERATION_MAX_AGE_SECONDS=3600
ROXI_TUS_MAX_GENERATION_RESTARTS=2
```

Bounds: age 60..3600 seconds, restart count 0..5. These are local
conservative policy limits, not guarantees of Telegram retention.
Default allows initial generation plus two replacements, with the
existing per-part attempt cap. Exhaustion retains the source and
reservation in failed state until explicit retirement/expiry.
Completely acknowledged but aged parts_ready rows can be replayed;
an abandoned lease at the start of this replay remains reclaimable.
In the candidate before finalization exists, long-lived ready
rows may consume the generation budget; all feature flags remain
disabled. The owner-authorized HEAD/PATCH adds
Roxi-Telegram-Generation (integer); Telegram progress may reset
on generation change, but Upload-Offset never rewinds.

```bash
PYTHONDONTWRITEBYTECODE=1 python3 tests/Live/run-production-like.py --tus-generation
PYTHONDONTWRITEBYTECODE=1 python3 tests/Live/run-production-like.py --tus-recovery
```

Real disposable PostgreSQL, Redis, Octane HTTP, auth/CSRF, existing
TelegramQueueConsumer and WorkerLock with synthetic disk-backed
temporary part RPC boundary. Real client WebCrypto generated
1,048,689 ciphertext bytes and encrypted metadata. First part
accepted in old generation at DC -4; second part receives synthetic
FileRedirect(-2). Before backoff ends, old file ID/ACK retained.
Client finishes ingress; new generation sends parts 0,1,2 at DC -2
under one different file ID. Accepted journal [0,0,1,2] and
DCs [-4,-2,-2,-2]. Both source and current-generation ordered
digests match; HEAD reports generation 2 and complete unchanged
ingress offset; reconstructed ciphertext matches exact source and
client AES-GCM/metadata authentication succeeds. Foreign retirement
denied, explicit owner cleanup succeeds, no File/FileOperation
rows. Scenario 9.602s, launcher 34.21s exit 0. No Telegram requests
or changes to actual proxy/DC. D.1 regression separately passed
with unchanged ID, [0,1,1,2], 45.139s scenario / 49.75s launcher.
Successful private sandboxes removed by launcher.

Feature suite 35 tests/415 assertions: route change, redirect,
missing part versus invalid part count, ready-generation age and
abandoned claim, bounded restart, mutated earlier part, changed
self identity and invalid redirect. Full PHPUnit 885 total
(876 passed, 9 skipped), 7,909 assertions; PostgreSQL HTTP kernel
67/1,424 and 23 independent concurrency checks; targeted PHPStan
and Pint passed. Local migration batch 40 applied when no active
operations, queue or reservations; both new settings written to
.env (0600), existing DC/proxy/credentials retained. All four
services restarted, TLS health 200 verification 0 and Horizon
running. All four candidate flags remain false. Actual Telegram
generation expiry, reconnect/redirect replay and sendMedia
publication/uncertain-send reconciliation remain later D.3–D.6 QA.


## FILE-10D.3/D.4 — Fenced publication and duplicate prevention

Native tus publication is an independently disabled candidate
in the existing Telegram worker's single native RPC slot.
No new queue, service or session owner. Claim after complete
ingress and ACK cursor, with a durable DB lease and bounded
monotonic attempt budget. Same ownership/destination checks
as part forwarding. Verify full committed source in 512 KiB
reads, immutable source ledger and current-generation ordered
part digests, complete SHA-256 (including expected encrypted
digest), exact file length and EOF. MD5 is only the Telegram
inputFile protocol field; SHA-256 is the source integrity check.
For inputFileBig use exact total parts and no MD5. Plain source
MIME is detected from the file; protected content is always
application/octet-stream with client metadata preserved.

Use messages.uploadMedia first at the pinned generation's
logical DC (FILE_RELATED, no hidden redirect), verify returned
document ID/access hash/reference/length. This materializes a
temporary document, not a chat message. Changed/aged generation,
explicit missing part or valid redirect before send returns
to the existing bounded generation recovery path; retain
random_id across generations. Other errors fail or use the
existing bounded transient retry/backoff. A remote document
reference can be abandoned before publication.

Before messages.sendMedia with inputMediaDocument, commit
publication_started_at, preflight document ID, MIME, and stable
random_id under the revalidated lease/destination. Random ID
allocated once per reservation under row lock and unique DB
constraint. Caption is a fixed opaque RoxiFile transfer UUID
marker, not plaintext protected metadata. The publication RPC
uses the authenticated route and existing personal IPC or native
Roxi session. No application-level sendMedia retry after the
durable marker, even on timeout or rejection: the server outcome
may be uncertain. A crash between marker commit and actual send
can conservatively require review even if nothing was published.
The vendor may internally retransmit a request with the same
random_id; no claim of network-level exactly-once delivery.

Direct full message result, or read-only reconciliation via
messages.getMessages/channels.getMessages and messages.search:
match exact outgoing peer, caption marker, preflight document ID
and length. updateShortSentMessage/updateMessageID is a hint, not
proof; persist a single candidate ID and verify with direct lookup,
then search when no match. A unique matching result is required;
zero/multiple matches never authorize resending. Bounded attempts
transition to needs_review. Search indexing and visibility are
not proof that no message exists. Auth/destination changes prevent
unsafe registration. The marker/source reservation is retained
even after TTL/owner termination attempts; account final deletion
is blocked while a publication checkpoint remains. No automatic
manual-review resolution interface in this phase.

Registration in one transaction under user/reservation/destination
locks: existing unique files.uuid equals upload UUID, reject a
preexisting file or matching recorded remote message, create one
Uploaded File and one Completed FileOperation, and record their
publication checkpoint. An ambiguous DB commit is recovered by the
persisted row; a stale token cannot commit. No second registration
after published state. This is idempotence per accepted reservation,
not content deduplication across separately created uploads. Existing
file metadata conventions for client encryption are retained.
The logical user quota counts a pending reservation OR its registered
file, never both. Physical temporary reservation, spool, active count
and publication evidence remain until D.5; successful reservations
cannot yet be retired by the candidate DELETE/expiry path.
The local verification scan holds DB locks and runs synchronous I/O;
large-file lock latency and throughput require F-phase validation.

Eight additive publication fields: unique publication_random_id,
publication_started_at, publication_document_id,
publication_candidate_message_id, publication_message_id,
publication_file_id, publication_mime and publication_attempts.
New ROXI_TUS_PUBLICATION_ENABLED=false is independent of ingress,
forwarding and encryption-mode gates. All five gates remain false.

```bash
PYTHONDONTWRITEBYTECODE=1 python3 tests/Live/run-production-like.py --tus-publication
```

Actual private PostgreSQL, Redis, Octane HTTP/auth/CSRF, existing
TelegramQueueConsumer and WorkerLock; synthetic disk-backed
temporary part and publication RPC boundary. Real client WebCrypto
generates 1,048,689 ciphertext bytes and encrypted metadata. All
three parts acknowledged. Synthetic uploadMedia checks MD5 of
assembled source, returns document reference. Synthetic sendMedia
verifies the durable marker/random ID and fsyncs exactly one remote
message before acknowledging. Parent SIGKILLs the exact isolated
worker process in that window. DB contains marker and random ID but
zero File/FileOperation rows. Owner DELETE denied, foreign HEAD
denied, premature replacement denied by real worker lock. Natural
lease expiry with no timestamp edits; replacement performs only
messages.search, same marker/document and random ID. Durable
registration produces one File and one FileOperation; journal
exactly [messages.uploadMedia, messages.sendMedia, messages.search]
from different process IDs. Additional polling produces no RPC or
row duplicate. Spool remains identical, client AES-GCM/metadata
verification succeeds. Final scenario 46.673s; launcher 51.05s
exit 0; prior run also passed. Private QA roots removed. No real
Telegram message was sent; real MTProto publication semantics,
actual server deduplication, real search visibility and failure
windows are D.6 gates, including native system account transport.

Feature tests 42/567 assertions, including corrupt source, 21-part
inputFileBig shape, missing-part generation replay, stable ID,
short-response direct lookup after lost reply, ambiguous search,
retention and logical/temporary quota separation. Full PHPUnit
892 total (883 passed, 9 skipped), 8,061 assertions, exit 0.
Private PostgreSQL HTTP kernel 74/1,576; 24 independent DB
concurrency checks including competing publication claims and
stable random ID after abandoned lease. Targeted PHPStan and
Pint passed. Local migration batch 41 applied with idle queue,
no active operations/reservations, .env mode 0600, all five
gates false. All four services restarted, HTTPS health 200
verification 0, Horizon running. No dependency or worktree
created. D.5 cleanup/retirement and D.6 real Telegram QA remain.


## FILE-10D.5 — Quota and spool cleanup

The existing five-minute files:cleanup-resumable-uploads sweep
now selects successfully published reservations immediately rather
than waiting for upload TTL. The durable publication checkpoint
written atomically with File and FileOperation is the authority;
require published state, complete ingress/ACK and confirmed
publication identifiers. No remote RPC is performed by cleanup.
The owner may also DELETE a confirmed reservation to retire its
receipt immediately without deleting its registered file or Telegram
message. A foreign owner still receives 404.

Under the reservation row lock (owner lock first when applicable),
respect any active forwarding/publication lease. Validate the private
directory and every entry before unlinking; only known spool entries,
regular owner-owned mode-0600 files with a single link, no symlinks,
and a canonical owner-owned mode-0700 directory. Remove entries and
directory, fsync its parent, then commit the quota release. Retry
partial deletion or an already absent directory and fsync the parent
even when a prior process died after unlink/rmdir but before DB
commit. An unsafe entry or I/O error retains the reservation and
returns cleanup failure; do not touch unrelated content.

Reuse the existing state column: cleaned is a terminal published
receipt. It preserves publication identity and original offsets
for owner-authorized HEAD independently of the removed spool;
Roxi-Spool-Released: 1 distinguishes disk release from published
state. Nonempty PATCH rejected, empty PATCH idempotent. Drop source
part ledgers and redundant protected metadata/header from receipt;
registered File preserves them. Original tus metadata remains
owner-scoped. The receipt TTL starts at successful retirement and
uses existing ROXI_TUS_TTL_HOURS (default 24h, clamped 1..168h).
Subsequent cleanup does not extend it. Cleaned receipts count
neither toward global spool reservation, user temporary bytes nor
active transfer count. The registered File still consumes normal
logical quota. Receipt expiry/explicit termination does not delete
the File or completed operation. Cleaned receipts do not block
connection removal; the existing file-removal confirmation remains.

Unpublished/expired/orphaned reservations retain existing retirement
and lease fencing. An uncertain write-ahead publication marker is
never deleted by expiry/DELETE. Account cleanup waits for all native
reservations to retire/reconcile before removing registered files,
accounts or session credentials. During an explicit account deletion
request only read-only reconciliation of an already-started
publication may use the otherwise reauthorized disabled connection;
no new upload or send is authorized. A known message can be
registered and then purged by the existing account cleanup workflow.
For needs_review, an operator can request another bounded search/lookup
cycle with the existing gates enabled:

```bash
php artisan files:reconcile-resumable-upload <upload-uuid>
```

Only eligible needs_review rows with intact write-ahead identity,
no active lease, no existing registered file, full ingress/ACK and
the corresponding enabled flags are accepted. Retain original
random_id, document, destination and send marker. The command
does not send a message or reset a published reservation; an
unconfirmed outcome returns to needs_review and keeps evidence.
No automatic discard of ambiguous remote state or force-release
command. Destination/auth changes still fail closed; manual
investigation may be required indefinitely if no unique message
can be verified. No claim of secure physical erasure on SSD/Btrfs
snapshots; this is unlink and durable quota accounting.

```bash
PYTHONDONTWRITEBYTECODE=1 python3 tests/Live/run-production-like.py --tus-cleanup
```

Disposable PostgreSQL, Redis, Octane HTTP/auth/CSRF, existing
TelegramQueueConsumer and WorkerLock; synthetic disk-backed
Telegram RPC boundary. Real WebCrypto produced 1,048,689 bytes
of ciphertext. Real SIGKILL after synthetic remote publication
and before DB registration; cleanup during uncertainty retains
source and original random ID. Natural worker lock/DB lease
expiry, read-only search and exactly one File/FileOperation.
Fixture global/temp quota equals source size and active limit 1:
admission denied before cleanup. Symlink obstruction rejected
without changing source or sentinel; deliberate partial unlink
models interrupted disk retirement. Two independent simultaneous
PHP cleanup command processes succeed under real PostgreSQL locks.
HEAD reports published and released, nonempty PATCH/foreign
HEAD/DELETE denied, receipt drops source ledger/metadata while
File preserves exact checksum, encrypted header and protected
metadata. Client AES-GCM verification succeeds before cleanup.
New equal-sized upload admitted, proving quota reuse; retiring
the new empty reservation and confirmed receipt leaves original
registered file and completed operation unchanged. Journal still
one sendMedia, one search, no duplicate. Scenario 49.944s,
launcher 57.21s exit 0; private sandbox removed. Actual Telegram
send/reconciliation behavior and actual disk power-loss/ENOSPC
are not tested here; D.6/F gates remain.

Targeted TusIngress/AccountCleanup 50 tests/707 assertions; full
PHPUnit 898 total (889 passed, 9 skipped), 8,179 assertions,
exit 0; isolated PostgreSQL HTTP kernel 80/1,694 and 24
independent concurrency checks; targeted PHPStan/Pint passed.
No schema change or new environment value. Local feature gates
remain false. Idle operations/queue/reservations, no pending
account deletions/invites verified before restart. Four existing
services restarted, TLS health 200 verification 0 and Horizon
running. The documented Laravel scheduler was missing locally:
added user systemd roxifile-scheduler.service adapted to existing
mise PHP, working directory and roxifile.target; enabled and
active. This also activates the previously defined non-tus
maintenance schedules. Manual cleanup command exit 0; schedule:list
shows five-minute cleanup. The local unit is not a repo file.

## FILE-10D.6 — Live publication and reconciliation QA (bounded)

The dedicated Saved Messages fixture now exercises the actual native
part coordinator, real personal MadelineProto IPC, real uploadMedia
and sendMedia, stable publication checkpoint, read-only reconciliation
after IPC restart, exact ciphertext download and authenticated
plaintext recovery, reservation retirement and exact remote deletion.
The fixture is isolated in a private source copy with SQLite memory
state, not the deployed primary account or real-service PostgreSQL.
It pins the disposable QA account, checks the primary username hash,
holds the existing exclusive QA lock and writes a private durable
external recovery journal before the RPC. The journal captures a
message-ID hint for cleanup independently of the application. No
production gate or credential is changed.

Three diagnostic runs exposed real protocol mismatches. FILE_RELATED
on messages.uploadMedia caused MadelineProto to switch the positive
logical DC to its media cluster, rejected by Telegram as
MTPROTO_CLUSTER_INVALID. Use the positive generation DC without
FILE_RELATED for materialization; this nonpublishing RPC may follow
vendor DC migration. Actual temporary-part RPCs retain FILE_RELATED.
Publication and read-only lookups use USER_RELATED. A successful
sendMedia response then exposed that Telegram Saved Messages returns
the exact message with out=false. Accept that exception only when
the returned peer equals the destination AND the verified positive
Telegram self ID; an explicit foreign sender is rejected. Other
destinations still require out=true. Always verify exact caption,
document ID and byte length. An empty/nonmatching search can now
fall back to the latest 100 messages of the same authenticated
destination, with the same exact matching rules; zero or multiple
matches cannot authorize resend or registration. Bounded history
is not proof of absence. Tests cover history fallback and exact
self-peer acceptance versus explicit foreign sender.

```bash
tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=pipeline-publication
```

Final unmodified-route live run: ciphertext 524,305 bytes (two
parts, first full 512 KiB ACK before final ingress at 60.65s).
Real uploadMedia succeeded and real sendMedia returned. QA deliberately
discarded that response at the application RPC boundary after saving
an independent cleanup hint, without mutating application publication
state. Restarted the actual dedicated IPC daemon, recreated coordinator
and reconciled via real messages.search (one exact marker, out=false).
One application sendMedia call, one matching remote message in the
recent history, one local File and one completed FileOperation with
stable random_id; no resend. Downloaded exact ciphertext and verified
AES-GCM plaintext, ran actual spool cleanup, confirmed cleaned receipt,
removed receipt without removing file record, then deleted only the
verified disposable message and confirmed absence. PHPUnit 1/55
assertions, 83.634s; launcher 84.36s exit 0. No pending journal or
private app copy left. This is a real IPC restart and simulated lost
application response, not an actual app-worker SIGKILL with real
Telegram. Previous D.1/D.4/D.5 real-service tests used synthetic RPC
boundaries for that crash window. Actual server-side part expiry,
system-account native transport, large-file live finalization and
real app-worker crash after remote acceptance remain outstanding.

Targeted 55 tests/732 assertions; full PHP 900 total (891 passed,
9 skipped), 8,194 assertions; private PG HTTP kernel 82/1,709 and
24 independent concurrency checks; targeted PHPStan/Pint passed.


### Actual TCP interruption — unresolved

```bash
tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=pipeline-publication-interrupted
```

The same native pipeline fixture uses the existing run-scoped
SOCKS5 relay (upload direction), with the original proxy service
untouched. Bidirectional traffic verified; relay cut after 73,908
forwarded upstream bytes, three connections at cut and one new
connection observed. No recovered-payload threshold was reached.
First 512 KiB ACK remained zero; coordinator recorded sanitized
unknown error. PHPUnit 1 test / 4 assertions, failed at 306.482s,
launcher 308.73s exit 1. No sendMedia or pending publication
journal. Finally restored original QA transport and restarted its
dedicated IPC; disposable app/relay state removed. Exact causal
exception at the coordinator boundary was not captured; do not
infer a confirmed proxy or server defect. Investigate sanitized
exception type/chain and cancellation/reconnect semantics before
classifying another retry or adding automatic IPC restart. D.6
remains open; real IPC restart success above does not establish
real process-crash or network recovery. No main-account traffic
or proxy configuration changes were made by either fixture.


### Actual TCP interruption — controlled reconnect verified

MadelineProto 8.7.0 Ipc/ExitFailure reconstructs a remote
Amp CancelledException with the original previous exception
replaced by the synthetic Client backtrace. Reproduced using the
installed vendor serializer and confirmed against the earlier
QA daemon log, which showed a remote transfer timeout despite
the local coordinator recording unknown. The native IPC RPC
boundary now rechecks its original absolute monotonic deadline
when catching CancelledException. Locally proven expiry is
normalized to CancelledException with TimeoutException, so the
existing bounded retry classifier persists retrying. An unexpired
ordinary cancellation remains non-retryable, and non-cancellation
errors are not replaced by a late timeout. Successful responses
are also rejected after the deadline. No vendor patch, broader
error-text matching or dependency change. Application diagnostics
contain only upload UUID, publication flag, classified kind,
bounded exception class chain and deadline-expiry boolean;
no raw exception message, trace, RPC arguments or session paths.
A logging failure must not prevent persistence of retry state.

```bash
tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=pipeline-publication-interrupted
```

Dedicated verified personal QA account, existing one-shot
loopback SOCKS5 relay, 90-second per-part deadline for this
fixture. Actual TCP interruption at 65,716 forwarded upstream
bytes. Application recorded timeout with CancelledException ->
TimeoutException, deadline_expired=true, ACK cursor zero,
committed ingress 512 KiB, pending SHA-256 and file ID intact,
lease released. Only after durable retry state and worker drain
did the QA harness explicitly restart the verified dedicated IPC
daemon, keeping the same proxy relay and authenticated identity.
Six total relay connections, recovered threshold observed at
79,597 forwarded bytes. First complete part acknowledged at
153.41s before final ingress, using the original file ID, digest
and generation 1. No browser retransmission or generation
rotation. Final 17 bytes acknowledged; actual uploadMedia and
sendMedia succeeded. Discarded the real response at the
application boundary, restarted dedicated IPC and reconciled
by real search, never issuing a second application sendMedia.
One matching message, one local file and completed operation,
exact 524,305-byte ciphertext, matching decrypted plaintext,
successful spool/receipt retirement and verified remote message
deletion. Original QA transport restored, pending journal absent
and private application/relay root removed. PHPUnit 1/67
assertions, 180.919s; launcher 181.62s exit 0.

The controlled restart is an explicit QA-only operation after
the single disposable session's work drains. Production native
coordinator now correctly retries timeout failures with the
existing backoff and stable checkpoints. It does NOT automatically
restart shared personal IPC daemons: music Response bodies can
continue streaming asynchronously after the initiating operation
returns, and other queued operations may also own outstanding RPCs.
Implement exclusive session activity tracking through actual
stream completion and worker ownership before autonomous
restart; keep uncertain publication reconciliation read-only.
No guarantee of autonomous recovery from a wedged daemon yet.
Actual real-service worker process crash plus Telegram publication,
remote part expiry, proxy route changes and larger live
finalization remain D.6 gates. Candidate flags remain false.

Targeted PHP 70 tests/787 assertions; full PHPUnit 903 total
(894 passed, 9 skipped), 8,202 assertions. PHPStan and Pint passed.


### Automatic exclusive personal-session reconnect

The independently disabled candidate flag is
ROXI_TUS_AUTO_RECONNECT_ENABLED=false. All existing native ingress,
forwarding, encryption and publication gates stay false. When enabled
in a worker process, each owner-scoped personal session has independent
activity state. Login, revoke, verification, upload/download/delete,
music discovery/copy and part/publication calls enter/leave the same
state. Native and legacy bounded IPC adapters retain activity until the
actual asynchronous call finishes, even when their caller times out.
When enabled, personal music range responses use the existing vendor
range/header calculation with a tracked pipe producer; HTTP response
disposal closes the source but does not release activity until the
download producer returns. With the new flag off the existing
downloadToResponse path remains unchanged. This assumes config is
fixed for a worker's lifetime.

Only temporary-part transport failures classified as network/timeout
request automatic restart. On the next eligible part attempt, acquire
exclusive process-local activity when no same-session operation or
detached future remains and refresh the current Roxi worker lock.
While draining, the coordinator records session_busy, releases the
part lease and retries after five seconds, refunding only that fenced
claim's attempt increment. The upload TTL and quota still apply.
New same-session operations cannot start during the exclusive restart.
Other sessions are independent. Require matching session path,
authorized non-bot self identity and existing IPC startup state;
request restart and wait for a different vendor startup ID. Verify
the live self via users.getUsers, authorization state and unchanged
proxy/framing/transport fingerprint before releasing exclusivity.
Use the remaining monotonic attempt deadline and track any outstanding
verification future. No automatic proxy change, direct fallback,
logout, new login, or session-file deletion. Thirty-second cooldown
between restarts; any failed restart/verification quarantines that
session in the current worker, until a controlled worker restart.
A legacy/publication network failure with uncertain completion inhibits
future automatic restarts for that session for the worker lifetime.
Publication/reconciliation does not request automatic restart or
retry sendMedia; previous write-ahead send safeguards are unchanged.

```bash
tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=pipeline-publication-interrupted
```

Actual dedicated QA account and real loopback TCP fault relay,
application worker consumer and in-memory isolated database.
The fixture maps only the verified disposable QA session to the
production factory restart method and acquires an isolated WorkerLock.
TCP cut after 65,716 bytes, original timeout classification preserved,
durable pending digest/file ID, released lease and zero ACK cursor.
The new application reconnect path, not the QA manual restart,
restarted the IPC daemon, verified a fresh startup ID/live account
and original route. One automatic restart, 8 relay connections,
80,391 recovered bytes at threshold; first part ACK at 130.83s
before remaining ingress. Original file ID, pending SHA-256 and
generation 1 retained. Completed both parts, real uploadMedia and
sendMedia. Deliberately discarded publication response and separately
used the existing explicit QA IPC restart for read-only reconciliation.
Exactly one real matching message, one local File and FileOperation;
524,305 bytes exact ciphertext and authenticated plaintext recovered,
spool/receipt retirement and verified remote message deletion passed.
Original QA route restored, no pending journal, private sandbox
removed. PHPUnit 1/69 assertions, 151.943s; launcher (including
preceding unit tests) 158.32s exit 0.

Unit coverage: same/different session concurrency, cooldown, exclusive
activity through detached futures, quarantine, uncertain legacy
inhibition, actual pipe producer completion after body disposal,
range headers/bytes and timeout-detached native RPC. Feature coverage:
four consecutive busy deferrals preserve a two-attempt budget and
durable file ID/digest/offset; second actual network attempt succeeds.
Targeted final 119/1,362 assertions; full PHPUnit 911 total
(902 passed, 9 skipped), 8,272 assertions before the final
default-off legacy music path selection; targeted regression
rerun after that selection. Isolated PostgreSQL HTTP 83/1,751 and
24 independent concurrency checks; PHPStan/Pint passed.

Limitations: activity state is process-local, not an inventory of
remote IPC calls left by a crashed prior worker or external clients.
A never-settling detached RPC intentionally blocks automatic restart
rather than guessing it is safe; it may require operator intervention.
No forced interruption of streams to make progress. This run proves
autonomous reconnect of a drained dedicated personal session; the
concurrent producer tests are synthetic and not a real browser
playing a song during the fault. Cross-process IPC ownership/fencing,
live concurrent music/transfer QA, actual expired parts, route change,
native system account and larger live finalization remain release
gates. D.6 is not complete.


### Cross-process personal IPC fencing (same host)

MadelineProto 8.7 AbstractServer::clientLoop queues independent
clientRequest callbacks; losing a client connection does not establish
that queued daemon work ended. Therefore Redis worker lease expiry,
worker PID death and client-side timeout alone do not authorize a
daemon restart or ownership handoff.

PersonalSessionFence keeps an exclusive, nonblocking OS flock on
the canonical owner-scoped session sibling .roxi-owner.lock for the
cooperating application process lifetime, not a TTL. Open with
close-on-exec; never unlink or replace a live lock. Private owner-only
directory and regular 0600 single-link marker/lock files; reject
symlinks, hardlinks, invalid state and mismatched file identity.
The static owner registry prevents a replacement container binding
from releasing/reacquiring the same process's lock. Each transition
from zero to one active operation atomically writes active to
.roxi-activity, fsyncs file, renames, and fsyncs parent before RPC
admission. Only after all tracked operations/futures settle, with no
uncertain transport/restart outcome, atomically commit clean.
Unknown legacy timeout/cancellation or channel failure inhibits
reconnect and preserves active across clean or unclean worker exit.
An I/O error cannot authorize new RPC; failed retirement quarantines
the affected process-local session. No credentials in markers.

A clean marker from a cooperating owner permits live daemon handoff
after that application's OS lock is released. Missing/active marker
requires evidence that the actual vendor SessionPaths lock is free
(nonblocking exclusive flock on the existing validated vendor lock),
or that no session directory/legacy flat session exists. The vendor
uses the same flock primitive and keeps it for the full session.
No process signal, unlink, forced takeover, logout or proxy change.
An existing session with absent/unsafe vendor lock fails closed.
If an old daemon still holds its lock, defer all fresh session RPCs
and restart, even if the old worker has died. Once the daemon really
releases it, normal verified connection and checkpoint recovery can
proceed. This is deliberately not automatic killing of a dirty live
daemon. The original write-ahead send marker still determines
read-only reconciliation rather than resend.

The candidate flag ROXI_TUS_AUTO_RECONNECT_ENABLED remains false.
First adoption requires the old worker/clients drained and old
personal daemon stopped; previously adopted sessions continue to
use the fence and tracked music producer even with auto-reconnect
disabled. Runtime config is fixed for the worker lifetime. All
cooperating processes must run the same fencing-aware code and
share the same canonical private local filesystem, APP_KEY, session
paths and user. This does not fence external MadelineProto clients,
older binaries, other hosts/independent filesystems or malicious
same-UID modification. Do not copy/restore/reset/delete a fence
while any related process is alive. File descriptors are retained
until process exit (one per adopted session); monitor descriptor
limits and marker fsync overhead before broad deployment.

Both temporary-part and publication claims that fail before any
RPC with PersonalSessionBusy refund only their fenced attempt
increment and defer five seconds. Already-started publication
retains random ID/document/send marker; no new sendMedia. Other
operations keep existing error/retry contracts.

Independent real PHP subprocess tests: old owner plus a separate
simulated full-daemon vendor lock holder; SIGKILL of the old worker
while detached activity retained; second worker denied while both
live and after worker death, permitted only after daemon lock
release. Clean process exit permits reuse of a still-running daemon;
untracked existing daemon blocked at adoption, unknown outcomes
retained across graceful exit, other session unaffected, corrupt/
symlink/hardlink inputs denied. Adoption remains discoverable when
only owner lock exists. These process tests exercise actual kernel
locks and disk markers, not real Telegram RPC inside the killed
worker. Feature test verifies one send, unsuccessful read-only
reconciliation, four busy deferrals without consuming remaining
attempt budget, stable random/document identity and final search
registration. Initial assertion assumed send consumed reconciliation
budget; corrected to match existing reset at write-ahead marker.

Re-executed the live interrupted dedicated-account publication
fixture with the new application fence. Asserted actual vendor
lock held on the verified physical QA session; logical app session
remains mapped by the preexisting QA-only factory to that dedicated
session, not a real cross-process handoff of the physical QA daemon.
Observed TCP cut at 73,908 bytes, automatic exclusive reconnect
and recovery threshold 80,350 bytes, first ACK at 127.8s before
remaining ingress; real sendMedia response deliberately discarded,
explicit QA IPC restart for read-only search, exact ciphertext,
decrypted plaintext and spool cleanup verified; exact remote fixture
deletion verified. Durable active marker retained after uncertain
publication response. Remote Desktop Commander disconnected before
the final PHPUnit/launcher exit status was retrieved. After device
reconnected, private QA sandbox and pending journal were absent;
no claim of a fully observed exit code or successful final transport
verification. Do not conflate this live regression with the
independent-process simulated daemon crash test.

Full PHPUnit 918 total (909 passed/9 skipped), 8,356 assertions
before final adoption-detection refinement; final targeted 94/1,240,
PHPStan/Pint passed. Isolated PostgreSQL HTTP 84/1,800 and 24
concurrency checks. No schema or environment changes. D.6 remains
open, particularly actual application-worker SIGKILL after Telegram
acceptance, controlled recovery of surviving dirty real daemon,
concurrent browser playback, expired parts, route change,
system-account and larger finalization. All candidate gates off.

### FILE-10D.6 — Live worker crash recovery (clean handoff, 2026-12-02)

- Run `tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=pipeline-crash` for the low-level independent-process checkpoint fixture: 1 test, 12 assertions, 46.22 seconds, exit 0. Finalization uses the positive logical DC.
- Run `python tests/Live/run-production-like.py --tus-live-recovery` for the private real-service fixture: 179.29 seconds, exit 0. Real Telegram accepted part 1 before the application DB ACK; SIGKILL, natural Redis and PostgreSQL lease expiry, and a replacement worker recovered the same file ID. RPC sequence 0,1,1,2, three distinct parts, 1,048,689 ciphertext bytes, exact downloaded SHA-256, client decryption and cleanup verified. The session handoff was clean at the RPC boundary.
- HEAD polling respects Retry-After and a bounded retry budget; production throttles are unchanged.
- This is temporary-part recovery and uploadMedia verification, not a real sendMedia publication crash or proof of dirty-daemon recovery. Concurrent music, proxy changes, expiry and large live transfers remain open. No production flags or services changed.

### FILE-10D.6.3 — Automatic dirty IPC recovery candidate (2026-12-02)

- Controlled dirty handoff: private real-service \`--tus-dirty-recovery\`, exit 0 (186.86s). The old real vendor lock stayed held after worker SIGKILL; no replay, unchanged pending checkpoint, refunded deferral attempt, explicit operator shutdown, then same-ID replay and exact ciphertext/client decryption. This corrected the earlier clean fixture's session-path mapping.
- Automatic candidate: \`python tests/Live/run-production-like.py --tus-auto-dirty-recovery\`, exit 0 (184.21s). Actual vendor lock on the dedicated QA session, automatic shutdown without operator action, natural Redis and PostgreSQL lease expiry, sequence 0,1,1,2, 1,048,689 ciphertext bytes, same ID, SHA-256, client decryption and cleanup. The injection is after remote part acceptance but before activity release and DB ACK, not a proven RPC interrupted in flight. No real sendMedia publication.
- Security review: independent default-off flag; only temporary part path with expected personal identity and deadline; existing dirty marker and exclusive owner flock; UNIX socket only; read-only authorization/identity/settings verification; bounded IPC exchange; graceful vendor shutdown, vendor lock release, fresh API identity/route verification before transfer; quarantine on uncertain outcome. No force kill, lock removal, marker reset, proxy bypass, or system-daemon restart. Existing same-host cooperative trust boundary and pinned vendor serialization protocol remain; uncooperative same-UID clients and multi-host deployments are unsupported.
- Post-review tests: fencing/activity 17 tests / 91 assertions; Telegram unit suite 39 / 156, exit 0. Added independent owner contention, untracked daemon rejection, exclusive activity and failed shutdown postcondition/quarantine tests. Post-hardening real-service rerun passed (184.72s, exit 0): automatic_shutdown=true, operator_shutdown=false, same-ID sequence 0,1,1,2, 1,048,689 ciphertext bytes, SHA-256, client decryption and cleanup verified. D.6.3 bounded candidate complete.
- Production remains default-off; no production service or environment changed. Real concurrent browser music, in-flight RPC interruption, publication, proxy change, expiration and large-transfer QA remain open.

### FILE-10D.6.4 — Concurrent music and native upload (2026-12-02)

- `python tests/Live/run-production-like.py --tus-concurrent-music`: 244.97s, exit 0. Real Telegram audio Range producer retained activity during a second real part ACK, deferred a synthetic reconnect request, and survived recovery via a new verified Range after worker SIGKILL. Same-ID sequence 0,1,1,2, 1,048,689 ciphertext bytes, exact SHA-256, client decryption, natural fencing and cleanup. The initial audio range was intentionally not drained; uninterrupted full audio is not established.

### FILE-10D.6.4.1 — Chromium live music recovery (2026-12-02)

- `python tests/Live/run-production-like.py --tus-browser-music`: 247.03s, exit 0 (scenario 242.61s). The real Vue MediaPlayback component played real Telegram WAV audio through a token-protected loopback QA bridge, paused, sought, resumed, and explicitly reselected the track in the same page after worker replacement. Explicit Chromium fetches verified HTTP 206, Content-Range, 65,536 bytes and SHA-256 from both actual worker processes. No runtime exceptions; expected connection reset at crash. The browser test and native upload recovery both passed; upload ingress driven by the authenticated Python HTTP client, not the browser upload UI. No claim of automatic player retry or seamless playback, full production page routing, or visual review. Two separate bridge ports avoid rebinding a killed worker's inherited listener. All production flags remain unchanged.
- Four separate Chromium regression tests passed (29.22s): media resume, preview layout, playlist context and authenticated encrypted MediaSource streaming. Initial browser fixture failures were fixed (incorrect branch, bridge port conflict, and overly strict status assertion for open-ended Range).
- Screenshots captured before crash, after crash and after replay. Successful run's screenshots were deleted by normal cleanup; prior third-run screenshots remain in its private diagnostic root. The runner now retains only three screenshots in a new private temporary directory on successful browser runs (retention change not yet rerun live). Human review remains open.

### FILE-10D.6.5 — Proxy recovery and explicit owner retry (2026-12-02)

- D.6.5.1: `--fixture=pipeline-worker-interrupted`, 126.98s, 31 assertions, exit 0. Real TCP cut after 65,716 upload bytes; timeout, durable pending digest and file ID, released lease, one automatic IPC restart, same generation and remote SHA-256 verified. Initial baseline did not arm a fault; initial armed fixture stopped after first timeout; corrected fixture polls the real retry schedule.
- D.6.5.2: `--fixture=pipeline-worker-route-change`, 48.44s, 25 assertions, exit 0. Changed real loopback SOCKS5 endpoint from isolated relay to its authorized upstream between parts; verified identity/route, new generation/file ID, retained ingress/source digest and remote SHA-256. Not independent providers or a route switch during an active RPC.
- D.6.5.3: `--fixture=pipeline-worker-repeated`, 232.33s, 52 assertions, exit 0. Two actual TCP cuts, two timeout checkpoints, 5s/10s scheduled backoffs, two automatic IPC restarts, same file ID/generation/digest, reset attempt counter and remote SHA-256.
- D.6.5.4: `--fixture=pipeline-worker-outage`, 211.91s, 64 assertions, exit 0. Two-attempt QA budget exhausted; repeated worker ticks did not restart terminal transfer; explicit owner action reset the attempt budget without modifying ingress, pending digest, identity or expiry; final remote SHA-256 verified. Actual cuts were separated by reconnection, not continuous multi-hour blackout. Production default budget remains five. All fixtures use disposable QA session and temporary uploadMedia, not sendMedia publication.
- New authenticated, throttled POST /files/tus/{upload}/retry (Tus-Resumable: 1.0.0, empty body) permits only eligible failed temporary-part transfers, validates ownership/destination/spool, rejects active leases and publication state; does not extend expiry. HTTP feature test 20 assertions passed; live fixture calls action directly. UI integration and full production-like HTTP retry remain open. No production flags changed.

### FILE-10D.6.6 — Local generation expiration (2026-12-02)

- `--fixture=pipeline-worker-expiry`: 83.36s, 33 assertions, exit 0. Fully received source and real ACKs; naturally elapsed minimum 60-second local generation age without editing timestamps. New file ID/generation, unchanged route, identity, ingress offset, source and ACK digests, checksum and reservation expiry. Actual remote reassembly and downloaded SHA-256 verified; no publication. This does not establish actual server-side Telegram part expiration.

### FILE-10D.6.8 — Internal security hardening (2026-12-02)

- Retry POST now uses the same bounded empty-body reader as tus creation; oversized/malformed Content-Length may be rejected earlier by Laravel with 413. Reserved publication random ID is retained on eligible temporary-part retry; any actual send marker, document, candidate message, MIME or confirmed receipt blocks retry. Existing ownership, destination, expiration, lease and spool checks remain mandatory.
- New negative HTTP cases cover body, publication state, expired reservation, disabled flags, changed destination and truncated source. Real independent PostgreSQL processes verify competing owner retries, subsequent competing worker claim, preserved random ID, lease fencing and deferred retirement. This uses synthetic transport/state fixtures, not a new live publication test.
- Targeted PHPUnit: 94 tests, 997 assertions; private PostgreSQL 18.7 HTTP kernel: 87 tests, 1,850 assertions; independent PostgreSQL process checks: 25 passed. Combined launcher exit 0 (56.55s). Pint and diff checks passed.
- Internal candidate validation only. Independent penetration review, real publication crash, actual remote expiry, system-account transport and outstanding large-file tests remain release gates. No production flag or worker change.

### FILE-10D.6.7 — 50 MiB sequential live result (2026-12-02)

- Dedicated personal account, one media socket, sequential part RPCs, 100 ACKs, generation 1. Ingress 5.619s; first ACK 21.160s (all ingress already committed); forwarding 1,188.302s / 44,121 B/s; download and verification 107.035s. SHA-256, decrypted plaintext hash, spool cleanup passed; 274 assertions, exit 0. Peak PHP allocation 74,448,896 B; sampled caller RSS 111,677,440 B, not daemon RSS.
- 100 MiB, live large-file backpressure, daemon RSS and concurrent playback at large scale remain pending.

### FILE-10D.6.9 — Sequential performance profiling (2026-12-02)

- Paired fixture: `tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=pipeline-ab`. Identical 2 MiB ciphertext, same dedicated personal IPC session and proxy, one media socket, configured upload parallelism 1, sequentially run legacy high-level upload and durable native worker; no sendMedia. Both remote document downloads verified by SHA-256; native ciphertext decrypted and reservation retired. First run: legacy 27.666s / 75,801 B/s, native 53.909s / 38,902 B/s; 40 assertions, exit 0. Second profiled run: legacy 45.048s / 46,554 B/s, native 62.449s / 33,582 B/s; 40 assertions, exit 0. Network variability is material; legacy transfer timer excludes verification, native timer includes ingress and scheduling.
- Second run native transport measurements over four parts: payload RPC including IPC/ACK 60,283.10 ms; authorized DC RPC 1,717.51 ms; durable prepare 22.99 ms; initial authorization 10.50 ms; ACK checkpoint 30.28 ms. Payload RPC accounts for about 96.5% of the total native forwarding time. This does not isolate upstream network, vendor internal send/ACK or proxy effects.
- Installed MadelineProto Files.php uploadFromCallable waits for methodCallAsyncWrite promises (socket send completion), then waits for response futures separately. Upload parallelism 1 does NOT guarantee one outstanding ACK. Native durable worker intentionally awaits ACK and commits the checkpoint before another part. High-level legacy is therefore not a strict one-in-flight-ACK comparator. Do not remove the authoritative DC check, source verification or publication fencing to optimize small overheads. Do not claim proxy fault from two trials.
- Opt-in `ROXI_TUS_PROFILE_PARTS=false` by default, records numeric durations and outcome only, no identifiers or arguments. Small safe SQL optimization: carry owner ID from locked claim, verify against the row under existing locks; avoids repeated owner discovery. Targeted SQLite 96 tests/1,018 assertions and all 25 PostgreSQL independent process checks pass after the change. The profiled second live run was copied before SQL optimization; no speedup claimed. Parallel parts were deferred at the time of this measurement; subsequently promoted to P0 by the owner on 2026-12-02 (FILE-10G).


### FILE-10G — Parallel and media socket benchmark evidence

- 2 MiB intermediate-framing A/B: legacy 29.175s (71,882 B/s), sequential candidate 82.523s (25,413 B/s); 40 assertions, exit 0, original transport restored.
- 2 MiB abridged, one media socket, parallel window 4: paired legacy 44.201s (47,446 B/s), candidate 43.082s (48,678 B/s), SHA-256/decryption/cleanup verified (42 assertions, exit 0).
- 10 MiB / one media socket / parallel widths 1, 2, 4, 8 respectively: 213.703s / 49,067 B/s; 210.518s / 49,809 B/s; 237.260s / 44,195 B/s; 210.963s / 49,704 B/s. All four passed 77 assertions each; launcher exit 0. First contiguous ACK 38.363s, 17.244s, 12.078s, 9.625s. No clear throughput gain.
- 10 MiB / width 4 / media socket limits 1, 2, 4, 8 respectively: 237.260s / 44,195 B/s; 161.453s / 64,946 B/s; 194.960s / 53,784 B/s; 89.684s / 116,919 B/s. All four round trips verified. Each condition measured once, not actual socket utilization; reboot interrupted the initial matrix after the limit-2 result. Limit 4/8 reruns completed the PHPUnit tests and restored the QA transport, but the prior tee shell did not exit promptly. Do not equate configured maximum to actual open sockets or attribute all speed variation to that setting.
- 50 MiB / width 4 / limit 8: PHPUnit failed with timeout after 997.906s, 212 assertions, runner exit 1, no 2 MiB ACK progress report; QA transport restored. Owner subsequently reported VPN disconnection during this test. No contemporaneous network probe was recorded, so causality cannot be independently established; retry after verifying network. Prior sequential 50 MiB success remains the baseline.

### FILE-10G — Proxy packet diagnostics (2026-12-03)

See [Proxy diagnostics](PROXY-DIAGNOSTICS.md) for panel, CLI, authenticated JSON API, interpretation and limitations.
The large-file isolated fixture logs QA NETWORK PROBE before the transfer, during a 60s contiguous-ACK stall (at most once per 120s), and after failure. The probe uses the selected disposable QA route, not the primary account, and does not change retry policy. On terminal forwarding failure the fixture also logs partial progress, attempts and sampled daemon statistics without identifiers.
Live dedicated SOCKS5 tests: first three nonce-matched responses, RTT 477–726ms, mean 566ms, 126 B sent / 303 B received. Final extended result: proxy TCP 0ms (rounded), DC 2 tunnel 35ms, HTTPS 302 / 2515ms, RTT 292/381/545ms (mean 406ms), 3/3 responses, same byte counts. These are small unauthenticated application round trips, not media-DC, authenticated session, bandwidth or packet-loss measurements. Targeted PHP 29 tests / 310 assertions; settings source tests 5 passed; Vue type check passed. Integrated large-file rerun and real browser deployment still pending.


### FILE-10D.6.10 — Actual publication process crash preparation (2026-12-03)

- New explicit isolated launcher: `python tests/Live/run-production-like.py --tus-live-publication`. Do not overlap another dedicated-account live fixture or proceed with unresolved pending.json. Uses actual PostgreSQL, Redis, Octane and worker-owned disposable personal IPC; after real sendMedia response, external fsynced cleanup receipt and SIGKILL barrier precede local publication registration. Replacement must wait for actual ownership leases, recover the dirty daemon, and use only read-only reconciliation; no sendMedia replay. Exact remote identity, marker, document, bytes, client decryption and deletion must be verified before success. This scenario is implemented but NOT yet run against Telegram.
- Synthetic RPC counterpart `--tus-cleanup`: launcher exit 0, 71.50s, scenario 56.791s, real worker SIGKILL, three RPC calls (uploadMedia, sendMedia, search), exactly one message/file/operation, stable random ID, authenticated ciphertext, retained spool, concurrent cleanup and quota reuse. This is not actual Telegram publication evidence.
- Tightened Saved Messages reconciliation to reject explicit foreign sender regardless of outgoing flag. Journal now rejects conflicting message hints, wrong account/document/random ID and missing fields. Targeted SQLite publication/lease/cleanup and journal suite: 20 tests / 316 assertions, exit 0.
- Earlier same-day PostgreSQL 18.7 regression: 25 process-level concurrency checks and 91 HTTP tests / 1,916 assertions, exit 0, before this final sender-match tightening.

### FILE-10D.6.7 — Large generation budget and fixture preparation (2026-12-03)

- Existing sequential 100/200 MiB fixtures retained; explicitly gated `pipeline-100-parallel-4` and `pipeline-200-parallel-4` now supported with media socket limit 1/2/4/8 and default abridged route. Large fixtures sample dedicated IPC RSS and established SOCKS TCP connections; the QA log reports per-generation remaining time, required rate and observed contiguous-ACK rate, and resets progress reporting when generation changes. Estimate only; no automatic abort, no production timeout/lease/age changes. Outer QA launcher cap 7,800s allows existing bounded forwarding, verification and setup/cleanup budgets.
- One-hour local generation ceiling requires at least 29,128 B/s (28.45 KiB/s) for 100 MiB and 58,255 B/s (56.89 KiB/s) for 200 MiB, excluding publication margin and any replay. A route delivering about 30 KiB/s cannot finish a fresh 200 MiB generation within that policy. Run on a suitable route rather than extending policy without evidence.
- Runtime/journal unit tests: 14 / 90 assertions, exit 0; shell syntax, Pint and diff checks passed. New large fixture options and telemetry have not yet been exercised in a live run. The already-running 50 MiB fixture uses its earlier isolated snapshot, not these new changes.


### FILE-10D.6 — Regression and network-aware benchmark checkpoint (2026-12-03)

- Latest post-hardening private PostgreSQL HTTP suite: 91 tests / 1,916 assertions, 34.400s PHPUnit, 36.28s launcher, exit 0. SQLite TUS/journal/runtime suite: 73 tests / 997 assertions, 14.22s launcher, exit 0. No new independent penetration review.
- 50 MiB width-4/socket-limit-8 run remains active at last observation: 44,040,192 of 52,428,800 bytes contiguous ACK (84%). Preflight proxy listener and MTProto tunnel reachable; HTTPS timed out; three valid MTProto responses, average RTT 2,740ms. Stall observed at the 32 MiB reported checkpoint: listener/tunnel reachable (0/25ms), HTTPS timeout, 0/3 MTProto responses (126 application-frame bytes sent, 0 received; response_timeout). Subsequent progress reached 42 MiB. This supports a network/application-response stall on the probe endpoint, not proof of VPN failure or media-DC causality. No final throughput, verification or cleanup result yet. Private persistent log: network-aware-50mib.49WyYycL.log.
- D.6.10 live publication fixture additionally records actual RPC timestamps and verifies the original DB lease and immutable source checkpoint survive SIGKILL, no read-only reconciliation RPC is issued before natural lease expiration, and no send RPC is repeated. Live execution remains blocked by the active dedicated-account fixture. Do not start overlapping live tests.


### FILE-10G.4.2 — 50 MiB network-aware rerun, completed transfer (2026-12-03)

- Width 4, media socket limit 8, abridged; generation 1; 100 contiguous ACKs. Ingress 5.715s, first ACK 31.537s, forward 2234.673s (23,462 B/s), PHP peak 78,643,200 B, caller RSS 117,223,424 B; 2,235 IPC samples, daemon RSS peak 81,838,080 B, established proxy TCP peak 6. Three stall snapshots had zero nonce-matched responses while TCP tunnel remained available; progress recovered without changing retry policy.
- Download/verification 125.713s, SHA-256, client AES-GCM decryption and spool/ledger cleanup true. Original transport restored. PHPUnit OK (1 test, 280 assertions), 39:55.908. **Outer launcher exit 2**: shell reported unexpected EOF after PHPUnit completion, possibly because the launcher was edited while it was executing. Current shell passes bash -n, no pending journal and QA flock is free. Do not treat this as a clean end-to-end launcher pass or a stable speed gain. Repeat in healthy conditions; do not edit an executing launcher.
- Sequential baseline 44,121 B/s vs this 23,462 B/s under different network conditions: not a controlled comparison.

### FILE-10G.4.1 — Multi-layer proxy diagnostics and retained history (2026-12-03)

- Candidate adds five TLS-verified HTTPS destinations, fixed same-route DNS-over-HTTPS, best-effort local kernel gateway ICMP and host-wide TCP counter deltas. History persists sanitized results for extended panel/API/CLI probes, 100 per scope with pagination of 20; QA snapshots are timestamped in their isolated logs. See PROXY-DIAGNOSTICS.md. No proxy credentials, DNS answer addresses, HTTP bodies or user IP stored. The upstream VPN endpoint behind a local SOCKS5 listener is unknown; gateway/counters are advisory. No scheduled probing enabled.
- Actual dedicated SOCKS5 standalone snapshot at 10:18:29 UTC: all five HTTPS destinations responded, MTProto 3/3, avg RTT 640ms, duration 5803ms. Final full layered snapshot at 10:22:31 UTC: 4/5 HTTPS, Bot API timeout; Telegram Web 4944ms/200, Google 4628ms/204, Cloudflare 2757ms/404, IP 2458ms/301; MTProto 2/3 avg RTT 2416ms; DoH 2501ms/200 one A answer; local gateway 2/2 avg 11.959ms; host-wide 90 retransmitted and 2289 output segments during 15231ms. Private JSONL: network-diagnostics-multilayer.jsonl. Existing completed QA run used the older isolated source snapshot. No production deployment/migration applied.
- Final targeted SQLite diagnostics suite 12 tests / 123 assertions; frontend static checks 7/7 and vue-tsc exit 0. Final private PostgreSQL HTTP suite after gateway/DNS layers and PostgreSQL retention lock: 98 tests / 2,025 assertions, exit 0 (28.19s launcher).


### FILE-10D.6.10 — Live attempt and proxy UI regression (2026-12-03)

- Live publication process-crash fixture started on the dedicated QA account; isolated PostgreSQL, Redis, Reverb, Octane and initial worker ready. First attempt ended before publication at the first committed ACK readiness deadline; worker diagnostics included timeout and session_busy. Launcher exit 1. No sendMedia crash/reconciliation result, no pending cleanup journal, and QA session flock free afterward. Private log: live-publication.zt1jtKnm.log.
- Subsequent standalone multilayer probe at 10:32:19 UTC: five HTTPS destinations reachable, MTProto 3/3 with mean RTT 673ms, gateway 2/2 (2.167ms), DoH timeout, host-wide TCP delta 123 retransmitted segments / 1,589 output segments. Recorded in private network-diagnostics-multilayer.jsonl. Recovered probe responses do not prove authenticated media transport health.
- One repeat live publication attempt started after explicit journal/lock checks, PID 143695; log live-publication-retry.cORgORGb.log. Outcome pending. Do not start overlapping live tests.
- Chromium UI fixture initially exposed LTR inheritance inside the portal popover in Persian. Added an explicit direction prop to CardInfoPopover and passed the localization direction from Proxies.vue. Real Chromium regression with synthetic HTTP responses passed after correction: probe submission and CSRF, per-destination rows, DNS/gateway/TCP, history expansion and pagination, history fetch error, 320/390/1280px overflow checks, Persian RTL. One browser test, 7 frontend source regressions and vue-tsc passed (combined exit 0). Browser fixture does not test the live Laravel HTTP application, and actual production deployment remains pending.


### FILE-10D.6.10 — Second live attempt and fixture guard correction (2026-12-03)

- Retry reached the first committed ACK and transferred all three parts under the same file ID. Real uploadMedia returned a document. The sendMedia wrapper logged an attempted call before its QA journal guard; the guard expected a UUID filename but the isolated client fixture registers exactly opaque- followed by 32 a characters. No journal was created, and the guard precedes the actual RPC; do not interpret this log as remote send acceptance. Subsequent read-only reconciliation could not find a message; the outer fixture hit the publication barrier deadline (exit 1). The session flock was free and pending.json absent afterward. Log: live-publication-retry.cORgORGb.log.
- Fixed QA-only journal filename check to the exact fixture name; arbitrary filenames still rejected. Moved send-call logging after successful journal creation, added an explicit failure marker so the Python launcher fails promptly on journal rejection instead of waiting for the publication barrier. Journal tests 4/10, Pint, Python AST and diff checks passed. No production recovery policy changed.
- Third isolated run started after confirming no pending journal and free session lock, PID 151330, log live-publication-guard-fixed.tx9PtMz1.log. Actual publication, SIGKILL and remote cleanup verification remain pending.

- Third-run checkpoint: three actual Telegram part ACKs, uploadMedia and sendMedia once each; remote response accepted and initial worker SIGKILL before local registration. Replacement ready; isolated DB still reconciling with 1,048,689/1,048,689 contiguous ACK bytes, durable publication checkpoint and no registered file. No replacement RPC observed while original UTC lease remains valid. Final reconciliation, checksum and cleanup pending. Parallel isolated regression suite: 74 tests / 998 assertions, exit 0.


### FILE-10D.6.10 — Publication-specific dirty IPC recovery fix (2026-12-03)

- Third run reached real remote send acceptance and SIGKILL, kept one durable journal, and passed the original lease exclusion checks, but replacement received repeated session_busy until the reconciliation deadline; exit 1. No repeated sendMedia or local File registration. Root cause: publication did not supply expectedSelf to partOperation, so the authenticated cross-process dirty handoff was ineligible. Prior part-recovery QA did not cover this path.
- Production correction: publication passes the expected self ID and deadline and explicitly disables temporary/in-process reconnect. Cross-process dirty shutdown and verification still require the existing opt-in flag, worker ownership, fence, identity and route checks; uncertain publication errors retain restart inhibition. No publication replay or retry-policy change. Added real-DB transport wiring regression and isolated synthetic daemon-lock test; with existing fence/activity tests 19 / 98 assertions passed, exit 0.
- After third launcher exited and both owner/session locks were free, ran explicit dedicated personal-cleanup fixture against the retained journal. Extended exact opaque filename guard and required remote ciphertext SHA-256 before deletion of a native publication. Account, message, marker, document identity and bytes verified; deletion explicitly confirmed, journal retired. PHPUnit 1 / 13 assertions, 12.430s; launcher exit 0. No forced lock release or production data deletion.
- Fourth live run using the corrected production candidate started after journal/lock checks, PID 164849, private log live-publication-recovery-fixed.46hJg0lz.log. Final real crash/reconciliation evidence pending.


### FILE-10D.6.10 — Fourth live attempt passed (2026-12-03)

- Corrected production candidate passed the actual Telegram publication crash fixture. Scenario 210.449s, launcher exit 0. Real 1,048,689-byte ciphertext; RPC sequence uploadMedia, sendMedia, search; initial worker SIGKILL after remote acceptance, natural ownership lease expiry, automatic dirty IPC recovery, replacement read-only reconciliation; one remote message, one local File and FileOperation, unchanged random ID, retained source, exact downloaded ciphertext, client decryption, verified remote deletion and local spool/receipt cleanup. Session lock free and pending journal absent. Private log live-publication-recovery-fixed.46hJg0lz.log.
- Separate PostgreSQL HTTP regression: 100 tests, 2,019 assertions, 1 failure and 1 risky (same test): test_parallel_window_preserves_out_of_order_ack_and_resumes_only_missing_part expected retrying, observed failed; worker log shows a PHPUnit ExpectationFailedException inside the synthetic RPC callback. The fixture uses fixed 5/30ms delays to assume ACK order; timing dependence is a candidate explanation, not confirmed root cause. Do not mark the overall D.6 regression gate green until investigated and rerun. D.6.10 bounded live acceptance is met, not a general production release sign-off.


### Parallel-window deterministic regression and 100 MiB preflight (2026-12-03)

- Replaced guessed 5/30ms RPC delays with bounded DeferredFuture dispatch barriers and durable later-ACK observation; first part is timed out only after later parts are acknowledged. Cancellation fixture now observes both dispatches and retirement before the second response. Assertions about observed states run outside transport callbacks so fixture failures cannot be silently reclassified as RPC failures. No production transport code changed.
- Targeted SQLite parallel-window tests: 2 / 34 assertions, exit 0. Private PostgreSQL HTTP regression: 100 / 2,021 assertions, 24.731s PHPUnit, 26.20s launcher, exit 0, no failures or risky tests. Independent PostgreSQL concurrency suite: 25 checks, exit 0, 20.63s. Logs: /tmp/roxifile-parallel-barrier-pg.5xjwTyGo.log and /tmp/roxifile-parallel-barrier-concurrency.CUQwzsPh.log.
- 100 MiB width-4/socket-8 fixture available but not launched. Two real same-route preflight snapshots recorded to the private network-diagnostics-multilayer.jsonl at 11:40:52 and 11:41:46 UTC: 0/5 HTTPS, 0/3 nonce-matched MTProto responses (126 bytes sent, zero received each), DoH timeout, local gateway 2/2 (2.37/2.341ms), SOCKS listener 8/0ms, MTProto tunnel 49/44ms. Host-wide retransmit deltas 159/2762 and 109/2642 output segments, not proxy-specific loss. Network failure beyond the listener is observed; exact upstream cause remains unverified. Avoid an expensive test of throughput during this observed outage. Minimum theoretical generation rate for 100 MiB remains 28.45 KiB/s at one hour, excluding overhead.


### 100 MiB parallel benchmark — partial route recovery (2026-12-03)

- The two additional standalone snapshots at 11:56:56 and 12:01:09 UTC still returned 0/5 HTTPS and 0/3 MTProto packet replies. At 12:20:52 UTC the same configured SOCKS5 path partially recovered: 4/5 HTTPS destinations responded (Bot API timeout), MTProto 2/3 (601ms mean successful RTT), DoH timeout, local gateway 2/2 (2.76ms), host-wide TCP retransmissions 85/1968 output segments. Raw sanitized snapshots retained in network-diagnostics-multilayer.jsonl.
- With journal absent, session lock free and launcher syntax checked, started isolated 100 MiB fixture with four in-flight parts and media socket limit 8, PID 298936; private log network-aware-100mib.0YXy1NPV.log. Network remains degraded, so this is a stability/throughput observation under current conditions, not a healthy-network comparison. Generation-age and retry limits unchanged. Final ACK, SHA-256, client decryption and cleanup evidence pending.


### 100 MiB live benchmark result and QA scope reduction (2026-12-03)

- PID 298936, private log network-aware-100mib.0YXy1NPV.log: failed with timeout, generation 1 last logged ACK 51 MiB, natural rollover to generation 2, final durable ACK 11 MiB (11,534,336 bytes) of fully received 104,857,600 bytes; attempts 5 in final failure record, 15 logged transport timeouts, 31 unsuccessful multi-layer probes. Forwarding 5387.897s; sampled daemon RSS peak 84,631,552 bytes, established SOCKS TCP peak 10; PHPUnit 1 test/412 assertions/1 error, 01:32:04.643, runner exit 2. Final SHA-256 and client decryption not reached. Original transport restoration timed out; session lock free, journal absent, private sandbox removed. Restore/verify dedicated QA transport before further live testing.
- Owner removed the 200 MiB performance benchmark from scope. Earlier 200 MiB fixture availability and local browser benchmark evidence above are historical; no future 200 MiB run is required. Retire sequential/parallel live CLI fixtures and optional 200 MiB browser performance measurement. Preserve production upload size limits, functional size-limit coverage, all smaller fixtures and the existing retry/generation policy. 100 MiB remains the largest planned benchmark.


### FILE-10G.2 — weighted coordinator admission and fair dispatch (2026-12-03)

- Added capacity migration with persisted parent lease width and dispatch order plus singleton gate sequence. Claim admission and sequence assignment atomic under existing DB capacity gate. Existing active unexpired leases count regardless of forwarding state; capacity is freed by existing fenced release/expiry. Publication reserves one slot. Same-account aggregate includes connections across owners. Default total 16 global/10 account, reserved 2/2, effective 14/8, parallel width default 1. No changes to current production environment, worker concurrency or real network configuration.
- Fair queue uses monotonic admission/dispatch order rather than mutable updated_at; new reservations join tail and cannot jump ready previously served transfers; saturated account candidates skipped. Partial capacity reduces width; later config increase cannot exceed claimed width. No attempt consumed for capacity denial.
- Final targeted SQLite: 63 tests/937 assertions, 11.565s PHPUnit, exit 0. Final PostgreSQL private HTTP: 104 tests/2,062 assertions, 28.140s PHPUnit, exit 0. Final PostgreSQL independent: 27 checks, 21.48s runner, exit 0. Six independent contenders across two accounts (shared account across users/connections) admit two windows totaling 6 slots (account cap 4), four denied without budget consumption. After test-controlled lease expiration four contenders admit exactly one replacement and preserve fair order. Tests verify coordinator admission, not physical remote RPC drain or throughput. Private local logs: /tmp/roxifile-g2-fair-sqlite.O8vrDw8D.log, /tmp/roxifile-g2-final-pg-http.Ffis92RI.log, /tmp/roxifile-g2-final-pg-concurrency.DKzavcFt.log.
- Remaining G.2/G.3: unknown detached IPC RPC outcomes may outlive coordinator lease; do not claim hard vendor RPC/socket or music QoS limits. Existing runtime fencing remains authoritative. Real concurrent music/download load, throughput and lock contention require further QA. Drain all old coordinators before migrating/deploying with consistent configuration; do not activate production flags. No new live test launched; dedicated QA session restoration remains unverified.


### FILE-10G.3.1 — local IPC drain and late-result fencing (2026-12-03)

- Native IPC futures retain local deadline/activity references until their actual local settlement; the drain counter and notification future are not serialized into the daemon. A timed-out caller cannot use a later result as an ACK. Same-session native part/publication admission rejects outstanding native futures even when optional reconnect is disabled.
- Forwarding and publication failure handling wait for local drain while the coordinator owns its lease. Renewal checks exact token and current expiry after the row lock, extends DB lease grace to at least 30 seconds, polls in 5-second intervals, retains weighted capacity and source even if the owner cancels; no RPC deadline extension or retry budget relaxation. Graceful stop uses existing worker drain budget, invalidated/lost ownership stops renewal and cannot modify replacement. Authorization/ACK callbacks recheck monotonic deadline after SQL locking.
- Deterministic detached-window cancellation fixture verified capacity denial, spool retention after original lease expiry, release only after settlement, no late ACK and safe cleanup; replacement fixture verified old worker cannot release replacement lease or record ACK, and retries exact request. Publication fixture verified one sendMedia call, read-only search after drain, stable random ID and one local file/operation. Actual Amp unit future timeout fixture verified native activity and drain state remain until settlement, caller-only state not serialized, and deadline remains expired. Same-session guard tested with optional reconnect disabled. Initial targeted fixture failed because a factory-created contender bypassed persisted admission order and the test loop lacked a reference; corrected to real ingress and a referenced bounded fixture loop. Repeat passed 6/65.
- Final tests: PHP TUS/recovery/Telegram unit suite 116/1,192 (19.239s PHPUnit, exit 0); private PostgreSQL HTTP 108/2,126 (36.412s PHPUnit, exit 0); independent PostgreSQL 27 checks (28.37s runner, exit 0). Logs: /tmp/roxifile-g3-final-sqlite.AIvEkMPy.log, /tmp/roxifile-g3-final-pg-http.mixFk7ns.log, /tmp/roxifile-g3-final-pg-concurrency.ut01ehBg.log.
- Scope limit: these prove local future lifetime while a valid coordinator owns the lease, not physical remote RPC counts following IPC disconnection, process loss, DB/clock stalls or vendor cancellation. Existing same-host fence/dirty handoff and publication journal remain authoritative. Permanently unresolved local future intentionally retains capacity and prevents a new native window until settlement or worker shutdown/loss of ownership; bounded escalation and real transport validation remain open. No new migration, production setting, deployment, live test or restart. Prior failed QA transport restoration remains unverified.


### FILE-10G.3.2 — bounded stuck IPC recovery candidate (2026-12-03)

- Bounded recovery is separately opt-in and requires dirty recovery; default disabled. Drain budget 60 seconds, clamped 5–300. Escalation requires all pending IPC calls to have fenced personal activity and a valid exact lease; preserve DB lease (worker drain budget + 30s), weighted capacity, source, marker/random ID. Quarantine keeps dirty marker through late settlement. Typed recovery signal requests worker stop/failure exit, without direct daemon kill or forced unlock. Existing raw shutdown path checks owner, identity, route and vendor lock release on replacement. Unfenced/mixed calls or disabled flags retain conservative drain behavior. HTTP bridge refuses new upload/download/music work during stop with 503/Retry-After 5; previously created response remains readable in fixture.
- Local candidate evidence: stuck publication fixture preserves write-ahead send marker and stable random ID, no local file, lease/source held, no additional queue admission, late settlement keeps dirty marker. Real local UNIX socket/flock protocol fixture with separate PHP worker/daemon/replacement processes validates denial for wrong peer identity and verified shutdown/handoff. This is a synthetic daemon, not a real Telegram session; route acceptance callback is fixture-controlled. Isolated recovery client avoids MadelineProto global handler interference with PHPUnit, uses dedicated barrier pipe and bounded wait for rejection marker. Targeted fence/bridge suite 13 tests/105 assertions passed with --fail-on-risky.
- Final PHP TUS/recovery/stream/Telegram unit suite 124 tests/1,275 assertions (22.260s PHPUnit, exit 0, no risky); private PostgreSQL HTTP 110 tests/2,173 assertions (33.616s PHPUnit, exit 0). Prior candidate independent PostgreSQL 27 checks passed before final HTTP bridge/test-only changes. Logs: /tmp/roxifile-g32-final-php.fXttIYlx.log, /tmp/roxifile-g32-final-pg-http.ef4mOv2j.log, /tmp/roxifile-g32-pg-concurrency.m7Rh7qlR.log. Read-only systemd inspection: active roxifile-telegram-worker.service, Restart=always, RestartSec=30s, TimeoutStopSec=90s. No real service recycle or config change.
- Remaining: real MadelineProto process recovery with concurrent parallel parts/streaming, unavailable/mismatched daemon operator path, supervisor failure/restart lifecycle and security review. Local completion/lease expiry is not proof of remote cancellation. Controlled recycle can interrupt active playback or unrelated jobs; do not claim uninterrupted streaming. No production migration/flag changes, deployment, restart or live test. Previous QA transport restoration still unverified.


### QA transport restoration and parallel live recovery start (2026-12-03)

- Standalone route probe 16:04:56 UTC: HTTPS 5/5, DC2 MTProto 3/3 (351ms mean), DoH 833ms, SOCKS TCP 13ms, gateway 2/2 (4.227ms), host TCP 14 retransmissions/1514 outbound segments. Duration 4309ms. Private sanitized history appended. Session journal absent and lock free before verification.
- Explicit isolated `--fixture=qa-transport-verify` reapplies the baseline to the pinned disposable account, restarts only that IPC, verifies fresh authenticated identity, proxy/protocol/socket settings, no direct retry, and upload/download concurrency 1. Passed 1 test/7 assertions, 4.053s PHPUnit, exit 0; private log qa-transport-verify.MNKCrjsJ.log. No file or message sent. No production service touched.
- Added dedicated `--tus-parallel-recovery` fixture using existing isolated PostgreSQL/Redis/HTTP orchestration and real transport window. Two overlapping RPCs on parts 1/2, real ACK 1 held before checkpoint, require independent durable ACK 2 before crash, replay only 1 and verify whole ciphertext/client authentication/cleanup. Existing sequential/publication fixtures remain separate. Syntax, Pint and diff checks pass. Started first run PID 655229, private log live-parallel-recovery.MzeDIbbb.log, root /tmp/roxifile-sharing-qa.fQbFOEKK, all isolated services and initial worker ready. Final evidence pending. No new application runtime changes; stuck-triggered supervisor recycle and concurrent music still require separate live validation.


### FILE-10G.3.3 — live parallel crash recovery passed (2026-12-03)

- Isolated real-service run PID 655229, log live-parallel-recovery.MzeDIbbb.log, exit 0, 200.702s scenario. Ciphertext 1,048,689 bytes, three unique parts, actual overlapping IPC calls 10,685.535ms. Remote accepted [0,2,1,1]; part 2 durable ACK preserved, part 1 uncertain before SIGKILL and replayed once by replacement with unchanged file ID/digest. Natural cache/DB lease fencing, automatic verified dirty shutdown, full remote SHA-256, client decrypt, folded ledger and cleanup all passed. Session lock free, no pending journal. No manual daemon shutdown, no concurrent music, no stuck-triggered recovery exit.


### FILE-10G.3.4 — live controlled stuck IPC recovery passed (2026-12-03)

- Isolated real-service run PID 738949, private log live-stuck-recovery.qt2k3ws5.log, exit 0, scenario 157.828s. Width two, 1,048,689 bytes, real IPC overlap 3,049.251ms. Test-only copied source hooks one actual part-1 successful IPC reply inside the tracked local Future; the response is deliberately withheld, not a naturally hung Telegram server. Part 2 independently persisted. Existing 90s RPC deadline plus 5s local wait grace, QA-only 5s drain and 10s worker drain configuration. No external SIGKILL on initial worker. Consumer requests controlled failure exit code 1; competing worker denied before exit, unchanged and extended parent lease and spool verified after exit. Private Python supervisor starts replacement and verifies no early replay. Verified actual dirty daemon shutdown with existing identity/route/vendor-lock checks. Remote accepted [0,2,1,1], replay only part 1, same file identity/digest, ledger folded, real download exact SHA-256 and client decryption, source cleanup; no publication and no concurrent music. Journal absent, session free, isolated sandbox removed.
- QA fixture uses real PG/Redis/Octane/Reverb and consumer, not production TelegramWorkerCommand/systemd lifecycle. No app runtime source, production .env, service or credentials changed. Physical daemon-side outstanding RPC after real channel failure, actual supervisor integration and mixed-workload QoS remain separate release checks. Syntax, Pint and diff checks pass.


### FILE-10G.3.5 — live parallel upload and music recovery (2026-12-03)

- Command: `python3 tests/Live/run-production-like.py --tus-parallel-recovery --tus-browser-music`. Private log live-parallel-music.2MQM11A9.log, PID 746329, scenario 277.292s, runner exit 0. Private PostgreSQL/Redis/Octane/Reverb, real authenticated disposable personal IPC and real Chromium MediaPlayback on the private bridge. Generated 3,145,772-byte WAV temporary media with no persistent message and 1,048,689 bytes ciphertext across three parts. Width 2, media socket limit 1.
- A held tracked audio response deferred reconnect. Measured independent exact same 65,536-byte HTTP 206 Range (start 2 MiB) before, during and after recovery. Baseline TTFB 3289.168ms / total 3304.664ms / caller RSS 82,739,200 B; mixed TTFB 11422.276ms / total 11423.037ms / RSS 89,571,328 B; recovered TTFB 2437.250ms / total 2452.357ms / RSS 82,735,104 B. SHA-256/byte integrity identical. Actual upload IPC overlap 8371.079ms, measured audio call overlapped both upload calls 8365.121ms. Chromium advanced from 11.678198s to 11.929853s during the mixed window.
- Actual isolated SIGKILL while stream remained open; natural Redis/DB lease fencing, verified automatic dirty shutdown, remote ACK order [0,2,1,1], only uncertain part replayed. Full remote SHA-256, client decryption, source cleanup; exact recovered audio Range. Explicit replay/seek to 20s on same page, verified real HTTP 206 and no runtime exceptions. Screenshots retained: /tmp/roxifile-browser-evidence-8j0ixf07/browser-before-crash.png, browser-after-crash.png, browser-recovered.png. Journal absent, QA session lock free, sandbox removed.
- Local regressions: Streaming/SessionActivity 11 tests/49 assertions, Parallel/Detached IPC 7 tests/109 assertions, frontend resume/queue 9 tests, all passed. PHP/Python/JS syntax, Pint and git diff check passed. Only test fixtures/docs changed for this step; production configuration/runtime unchanged.
- Functional mixed-workload recovery passed; QoS remains open (single observed mixed TTFB ~3.47x baseline; network variation, same-range cache and browser buffering confound comparison). Caller RSS snapshots not daemon peak or bounded-resource proof. Not proof of physical simultaneous payload delivery, sustained uninterrupted playback, automatic player recovery or production route/systemd integration. Repeat paired fixed-width measurements and evaluate music-aware/adaptive scheduling in G.4.


### FILE-10G.4.3 — DC routing investigation and benchmark instrumentation (2026-12-03)

- Added individual temporary-part RPC latency samples and nearest-rank p50/p95, deterministic bounded synthetic encrypted payload, ingress/forward durations, sampled caller/daemon RSS, observed backlog/retry transitions, and private paired JSON matrix tooling. Eight 10 MiB trials alternate widths 1/4/2/8/8/2/4/1. Same digest, media DC, hash/decryption/cleanup required. Sampled retry/ledger values are not exhaustive event counts; failure latency samples included. Sequential throughput is diagnostic, not a substitute for the >=90% same-route legacy target. No adaptive production policy implemented.
- Previous baseline stopped by operator before TUS, dedicated session clean. Read-only authorized RPC help.getNearestDc.this_dc returned 4; unauthenticated DC2 nonce probe does not establish account authorization there. The native media RPC target can be requested independently, but Telegram remains authoritative.
- Explicit isolated `ROXI_QA_MEDIA_DC='DC 2' ... --fixture=pipeline-ab-parallel-4`: PID 832534, private log dc2-native-2mib.MTA7RdLI.log, 2,097,152 encrypted bytes, width 4, media socket limit 1. Preflight 18:16:00 UTC and failure probe 18:17:08 UTC both HTTPS 5/5, MTProto DC2 3/3, DoH success. Actual vendor log connected to DC -2; FileRedirect returned by temporary-part RPC. First window 51.752s, four RPC latency samples, no durable ACK. Earlier candidate attempted generation 2 then rejected conflicting target; final state failed, 0 ACK, exit 1 (72.562s PHPUnit). No document or chat message created; QA lock released, journal clear, activity clean. Exact redirect target not recorded in this run. No throughput result.
- Experimental native upload media pin now requires explicit ROXI_TUS_PIN_MEDIA_DC=true plus valid MTPROTO_SERVER_DC; disabled by default, preserving prior app behavior even with legacy DC2 env entry. Both native paths and publication preflight share generation selection; existing auto-mode fingerprint remains compatible, pinned route fingerprints include authorized and selected DC. No login-state/auth-key rewrite; regular USER_RELATED RPCs and vendor legacy uploader follow authorized session DC. Strict file redirect conflict classified as permanent media_dc_pin_conflict with bounded numeric target diagnostic, retains source/checkpoint, no new generation or silent fallback. Owner retry remains limited to existing retryable error allowlist; cancel and recreate if an experimental pin is incompatible. Do not enable the pin in production: cross-DC uploadMedia/publication and download remain unverified. Production .env and services untouched.
- Unit/feature checks after initial candidate: 18 tests/67 assertions, isolated PostgreSQL HTTP 110/2173; subsequent redirect policy regression 2/32 (includes auto-mode redirect replay). Full matrix not run: compatible DC2 upload required first. Prior results on auto-selected DC are valid functional observations, not DC2 performance evidence. Later isolated PostgreSQL HTTP 111/2188 passed after redirect policy; final local SQLite TUS/IPC/publication regression 87/1123 passed including refusal to publish a document on a different DC before sendMedia. Full live publication with a pin not verified.


### G.4.3 follow-up — authenticated DC preflight (2026-12-03)

- Telegram's official data-center documentation (https://core.telegram.org/api/datacenter) explains that changing the account's home DC is server-controlled; another session or export/import authorization does not move that association. No key export/import, forced login-state change, account replacement, or production login attempted.
- Added QA-only paired DC guard, `tests/Live/run-tus-concurrency-matrix.sh --preflight-only`, and automatic preflight + verified 2 MiB canary before any 10 MiB matrix run. Each individual trial also verifies authenticated DC and selected DC before creating payload bytes. Both report readers reject a non-DC2 authorization; existing auto-mode fixtures outside the paired matrix remain available unchanged.
- Actual dedicated preflight: PID 847511, private log benchmarks/20261203T182627Z-dc2-preflight.log, authorized DC4, selected media DC2, exit 1 intentionally. No payload, document or message sent. Unit/profile/guard checks: 19 tests, 66 assertions, one opt-in simulation skipped, no failures. PHP syntax, Pint and diff checks passed. Final isolated PostgreSQL HTTP including pinned publication preflight: 112 tests/2,202 assertions, 31.614s PHPUnit, exit 0; /tmp/roxifile-dc-preflight-final-pg.SCVL2cVs.log. Both matrix readers passed synthetic valid/mismatched authorization checks; QA journal clear, session activity clean and lock released.
- G.4.3 stays blocked under the requested DC2 constraint. Requires a genuinely DC2-associated disposable QA account, or explicit owner approval for an authorized-DC benchmark. Do not overwrite or relogin the existing QA account expecting relocation. Do not enable the experimental pin in production; adaptive scheduling and QoS acceptance remain open.


### G.4.3 follow-up — owner-approved DC4-only QA benchmark (2026-12-03)

- Owner explicitly approved use of actual authorized DC4 for QA only. `run-tus-concurrency-matrix.sh --dc=4` chooses DC4 only inside isolated fixtures, leaving default DC2 and production config/runtime unchanged. Guards require expected authorized and selected DC; both legacy and native document DC verified, same source SHA-256, full native hash/decryption/cleanup. Report requires eight 10 MiB runs (two per width), individual RPC samples and same payload, with verified same-DC legacy baselines. No 200 MiB benchmark.
- First launch refused due to inherited matrix lock: actual holder was dedicated MadelineProto daemon PID 847689, while QA and session owner locks were free and activity clean. Close FD 9 on each isolated child invocation so long-lived IPC processes cannot retain supervisor flock. Verified dedicated restart (dc4-clear-inherited-lock.DhryMB6F.log, 1.726s PHPUnit, exit 0) released inherited lock; no unlink/forced unlock and no production restart. During successful launch lslocks confirmed matrix lock owned by shell PID 870410, not daemon.
- Unit/guard/profile regression: 19 tests, 68 assertions, one opt-in simulation skipped, exit 0. Both readers accept valid synthetic DC4 records; reject mismatched selected DC, wrong legacy document DC, incomplete eight-trial matrix. PHP/Bash/Python syntax, Pint and diff checks passed.
- Started actual DC4 matrix PID 870394, private log dc4-concurrency-matrix.ViReCMDH.log, trial prefix 20261203T183958Z-dc4. Authenticated DC4/selected DC4 preflight passed, canary started; final evidence pending. The initial raw MTProto network probe targets DC2 by design, not proof of DC4 file transfer; actual DC4 ACK and remote document verification required. Same abridged framing, media socket limit 1, legacy upload/download parallel chunks 1, direct retry off. No adaptive production policy enabled.


### G.4.3 final — DC4 fixed-width matrix completed (2026-12-03)

- PID 870394 finished, matrix exit 0. Private report benchmarks/20261203T183958Z-dc4-10mib-concurrency-matrix.json; master log dc4-concurrency-matrix.ViReCMDH.log. Canary 2 MiB: legacy 8,832 B/s vs width-2 TUS 48,346 B/s; full integrity verified. Eight subsequent 10 MiB trials, paired legacy and TUS, same deterministic ciphertext digest and actual DC4 document route, all passed remote SHA-256/decryption/local spool cleanup. All generations 1, zero observed retry transitions, 160 sampled part RPCs, QA lock and matrix lock free, clean activity, no pending journal.
- Width 1: mean 397.47 KiB/s, 25.763s, pooled p95 1418.08ms, peak sampled daemon RSS 67.824 MiB, paired legacy ratios 1066.72%/52.39%.
- Width 2: mean 483.32 KiB/s, 21.213s, pooled p95 2684.62ms, peak sampled daemon RSS 68.715 MiB, paired legacy ratios 61.18%/77.17%.
- Width 4: mean 626.69 KiB/s, 16.438s, pooled p95 3236.96ms, peak sampled daemon RSS 71.301 MiB, paired legacy ratios 78.18%/121.64%.
- Width 8: mean 532.83 KiB/s, 20.239s, pooled p95 7944.80ms, peak sampled daemon RSS 75.246 MiB, paired legacy ratios 93.46%/59.65%.
- Functional matrix completed; no width met the 90% legacy gate in both trials. Width 4 is best mean in this small sample (+57.7% vs sequential), with lower latency/RSS than width 8. Legacy baseline varied substantially (38,165 to 837,213 B/s), fixed ordering and network variation confound causal comparison. No sustained mixed-workload QoS or 100 MiB acceptance established. Next investigate width-4 paired performance and music-aware adaptive admission without changing production defaults. No production changes or commits.

### G.4.3 additional paired width-4 retest (2026-12-03)

- Owner requested another Legacy baseline because of earlier network variation. Dedicated DC4-only QA, same 10 MiB ciphertext for both methods within this trial, new synthetic seed; log benchmarks/dc4-width4-legacy-retest.WUk8zr7O.log. Legacy 742,559 B/s (14.121s), TUS width 4 678,820 B/s (15.447s), ratio 91.42%. First ACK 0.979s, ingress 1.133s, end-to-end 15.458s, 20 part RPC samples, p95 3141.67ms, sampled daemon peak RSS 74,907,648 B. Generation 1, no observed retry transitions. Same authorized and document DC4, full SHA-256/decrypt/cleanup, runner exit 0, QA locks released and journal absent. No production settings or services changed.
- Width 4 reached >=90% of its paired legacy baseline in two of three trials (78.18%, 121.64%, 91.42%). Do not discard the earlier slower trial or treat this as sustained release acceptance. Next: opt-in music-aware adaptive admission with bounded width, hysteresis, measured goodput/latency, conservative fallback and full fencing/recovery regression; validate real mixed-workload QoS and repeated same-route performance before enabling. No adaptive code implemented yet.


### G.4.4a — Music-aware adaptive admission candidate (2026-12-03)

- Baseline `78c00b5`. Experimental feature flag `ROXI_TUS_MUSIC_AWARE_ADAPTIVE_ENABLED=false`, with `ROXI_TUS_PARALLEL_PARTS=4` suggested only in isolated QA. The flag does not enable any ingress/publication/recovery gates. No production .env, service restart, DC selection, migration, or dependency change.
- `AdaptivePartWindow` is worker-local per personal session and verified route (reset on route or configured cap change, process restart loses samples). At most 4 parts, never above configured cap or weighted parent reservation. Shared/system and untracked transports retain their fixed width; a width-1 configuration retains the existing sequential path unless an outstanding ledger requires window mode.
- Actual tracked personal chat-music producer lifetime is counted independently from native RPCs. Multiple producers and idempotent releases are supported; closing the HTTP response does not imply producer completion. A 10s monotonic cooldown covers adjacent ranges; an epoch detects music starting during an existing window. Feature-on personal discovery streaming uses the existing tracked response even if the session has no durable fence; feature-off routing is unchanged. No browser heartbeat or client-supplied QoS signal. This is not a global music scheduler: other accounts, shared/system streams, local/offline playback and uninstrumented file streaming paths are outside the signal scope.
- Select width before ledger preparation, after verified identity/DC/route. Already dispatched work is not interrupted; music affects the next admission only. Reservation size and lease lifetime are unchanged (may over-reserve on downshift); per-part identity, ACK folding, generation, attempts, deadline, drain and publication invariants remain existing code. A narrower window can safely fold previously acknowledged later parts. No extra network calls, sleeps or DB transactions.
- Initial heuristics: active/cooldown music forces width 1; failed windows or maximum observed part RPC >4s halve width (floor 1); three successful full-size, full-width windows permit +1; a >20% measured durable ACK goodput regression on an increased-width sample rejects the increase. Partial tails and capacity-limited windows do not train growth. Numeric window diagnostics opt in via existing `ROXI_TUS_PROFILE_PARTS`: admitted width, requested parts, durably ACKed bytes, window elapsed/max local RPC latency, music pressure, success and next candidate width. No credentials, account/session identity, payload or route logged by the adaptive diagnostic. These heuristics and samples are not a measured music TTFB controller or physical wire-concurrency metric.
- Deterministic policy and producer tests plus mocked transport/real local ingress and ledger tests: active music downshifts next window 4→1 without resizing the 4-slot lease, feature-off restores fixed width; out-of-order ACK timeout under adaptive width 3→1 retries only missing part with exact file ID/digest, folds later ACKs, preserves reservation and cleanup. Existing detached RPC, fencing, stream admission and publication regressions included. Focused PHPUnit 109 tests/1,340 assertions, exit 0. Isolated PostgreSQL HTTP suite (tests/Concurrency/run-postgres.sh --http) 114 tests/2,260 assertions, 31.092s PHPUnit, exit 0; private local log /tmp/roxifile-adaptive-pg-922915.log. First new fixture exceeded maximum PATCH size (413); split into valid part-sized PATCHes and reran successfully. Pint and diff checks passed.
- G.4.4b remains open. Existing fixed-width mixed crash QA intentionally requires two simultaneous parts; do not enable adaptive for that scenario or treat prior results as adaptive evidence. Build a separate repeated paired adaptive mixed fixture, including music start/stop, range integrity, measured TTFB/stalls, no starvation, width recovery, failure/dirty IPC and cancellation, and paired legacy throughput. Actual Telegram and browser QoS not tested for this candidate. No production enablement or release claim.


### G.4.4b.1 — Adaptive live music QoS pilot (2026-12-03)

- Added `tests/Live/run-tus-music-qos-matrix.sh [--dc=2|--dc=4] [--pilot]` and explicit `pipeline-qos-{sequential,fixed,adaptive}-{idle,music}` fixtures in the isolated launcher. Full matrix is two repetitions (12 trials, reversed second order); pilot intentionally runs only fixed-music then adaptive-music. Explicit authenticated DC preflight, shared benchmark lock (not inherited by IPC daemon), dedicated account/journal/session lock checks, deterministic same-payload seed, actual document DC and legacy/remote SHA-256/decrypt/cleanup validation. Default remains DC2. Actual authorized DC4 used for this QA-only pilot, consistent with prior owner-approved benchmark route. No production .env, restart, DC change, migrations, new dependency or browser deployment. No 200 MiB trial.
- All six workloads use a fully committed 10 MiB encrypted source before forwarding to avoid ingress timing confounding this admission comparison; existing pipelined benchmarks unchanged. For music workloads, upload a temporary synthetic WAV (no persistent message), measure three exact 64 KiB ranges (offsets 512/1536/2560 KiB), wait 10.1s to clear producer cooldown, then launch three equivalent range reads concurrently with the forwarding worker, followed by three after the worker drains. `QaQosPartTransport` observes local call boundaries and in-flight counts without blocking or injecting faults; sequential span includes transport return overhead. The report rejects non-overlapping mixed samples, missing observations, wrong DC/hash and adaptive admissions above width 1 during pressure. Reported p95 uses nearest-rank over only three samples per phase (effectively maximum); normalized ratio is median of matched range TTFB ratios. Repeated PCM source yields identical sample hashes across offsets, so exact bytes and HTTP range headers are verified but wrong-offset delivery of identical PCM cannot be distinguished; use distinct synthetic audio regions for the stronger follow-up. No actual browser stall measurements or physical wire-concurrency claim.
- Live pilot command `tests/Live/run-tus-music-qos-matrix.sh --dc=4 --pilot`, PID 929461, exit 0, runtime 218.33s. Private report `benchmarks/20261203T192205Z-dc4-qos-report.json`; logs `20261203T192205Z-dc4-qos-01-fixed-music.log` and `20261203T192205Z-dc4-qos-02-adaptive-music.log`. Both files: 20 successful part calls, generation 1, zero observed retry transitions, same deterministic SHA-256, full downloaded ciphertext SHA-256 and AES-GCM decryption/cleanup verified. Journal absent, clean activity, all three QA/session/matrix locks free after completion.
- Fixed: forwarding 18.329s, 572,079 B/s (558.67 KiB/s); paired verified legacy 432,918 B/s (132.14%); local call p95 3766.85ms; width sequence [4,4,4,4,4], all pressured. Baseline/mixed/recovered TTFB p95 1980.909/4016.181/1763.125ms; three actual overlapping mixed samples; largest single-call overlap 2823.881ms; median mixed matched baseline ratio 2.0274. Peak sampled daemon RSS 73,035,776 B (19 samples), caller RSS 124,583,936 B.
- Adaptive: forwarding 26.395s, 397,270 B/s (387.96 KiB/s); paired verified legacy 724,947 B/s (54.80%); local call p95 1759.18ms. Eleven pressured windows each width 1, followed by actual part counts [1,1,2,2,2,1]; policy selected width 3 before the final one-part tail, not observed as three concurrent RPCs. Baseline/mixed/recovered TTFB p95 1765.151/1594.185/1620.790ms; three actual overlapping mixed samples, largest single-call overlap 1420.118ms; median mixed matched baseline ratio 0.8650. Peak sampled daemon RSS 70,230,016 B (27 samples), caller RSS 121,389,056 B.
- Observed mixed p95 TTFB reduction 60.31% and forwarding goodput reduction 30.56% vs fixed in this single paired pilot. The separately measured legacy baselines differ by ~67.45%, so this is not a controlled causal speed comparison. Adaptive did not pass the >=90% paired legacy throughput target; no production enablement. Follow-up: repeat full matrix, evaluate a bounded music-active width 2 candidate versus width 1 using actual latency and goodput, measure browser stall/replay and resource behavior, include separate adaptive crash/recycle tests and existing release gates. Do not select thresholds based on this single pilot.
- Report validation synthetic suite 7/7 passed, focused PHP policy/producer/benchmark suite 15 tests, 71 assertions, one opt-in simulation skipped, zero failures. PHP/Bash syntax, Pint and git diff checks passed. G.4.4b.2 remains unchecked.


### G.4.4b.2a — Music latency-aware V2 candidate (2026-12-03; DC4 results historical only)

- Added `ROXI_TUS_MUSIC_LATENCY_ADAPTIVE_ENABLED=false`, subordinate to `ROXI_TUS_MUSIC_AWARE_ADAPTIVE_ENABLED=false`. Parent off retains existing fixed/sequential admission; parent on and V2 off retains V1 (music cap 1). No schema/dependency change; no production .env edit, restart, route/DC change or enablement.
- `FirstByteMusicSink` delegates the existing 1 MiB bounded Pipe and its write/end/close/writability callbacks. Record first successful nonempty write into that pipe, not actual browser TTFB or playback state; no extra buffer, payload storage, network call, or cancellation semantics. Observe completion of actual producer, including late detached completion. Empty, failed or old samples cannot train healthy evidence. Only V2 tracks latency; optional numeric profiling via existing `ROXI_TUS_PROFILE_PARTS`, no account/session IDs, paths, media metadata, bytes or exception messages.
- `MusicLatencySignal` has at most 32 pending sample slots, overflow fails closed. Worker/session-local idle reference EWMA (0.8 previous / 0.2 new); eligible only when no tracked native call active/recent (10s), with unchanged native-call epoch through completion. Not a proof that all legacy/system traffic was idle. Baseline freshness 120s, healthy freshness 30s; need two consecutive fresh healthy completions, threshold min(3s,max(0.25s,1.5× idle reference)). Failed/empty/slow pending data limits width to 1; newer bad observations cannot be erased by older concurrent completions. Unknown/stale signal defaults to 1. Route change discards evidence; verified same-route recovery clears V2 samples/history without increasing the reduced width; V1 recovery state preserved. No persisted baseline or global scheduler.
- V2 clamps pressured windows to 1 or 2 depending on signal. Existing configured width <=4, parent reservation and deadline remain hard limits; no abort or shrink of active lease, no changes to part identity, durable ACK folding, retry classification, drain, generation or publication. Failed/slow (>4s) windows halve width, three full successful windows allow +1 within current cap, >20% increased-width goodput regression reverts. Idle and music goodput histories are separated; 10s producer release cooldown remains. No width increase from incomplete tail/capacity-limited windows. Thresholds are experimental, not guarantees of end-user quality.
- Regression tests: initial 119/1,440 + PG 116/2,314; additional out-of-order latency/reconnect hardening 121/1,452 (22.116s, exit 0), final isolated PG HTTP 116/2,314 (34.800s, exit 0), private log /tmp/roxifile-adaptive-v2-final-pg-956489.log. Numeric diagnostics follow-up 34/207 focused tests; report validator synthetic 9/9. Mock transport and real DB/ingress verify music width 2→1 under bad sample, 4-slot reservation unchanged, V2→V1→fixed rollback, exact ledger/digests, out-of-order ACK replay with V1/V2, fence/recovery. No actual network failure/dirty IPC V2 validation yet.
- Expanded isolated launcher to 8 cases and matrix to 16 trials (two repetitions, reversed second order). Retain historical `--pilot` fixed/V1; `--pilot-v2` V1/V2. Distinct valid PCM regions in new QoS fixture (old crash QA unchanged), strict validator checks separate range hashes and V2 actual music admission <= measured 1/2 signal cap, rejects missing cap or wrong audio region. Three exact range reads per phase; overlap at local call boundary. Full repeated matrix/browser QoS still open.
- Initial V1→V2 pilot on actual authorized DC4, `tests/Live/run-tus-music-qos-matrix.sh --dc=4 --pilot-v2`, PID 953472, exit 0, 170.71s, private report `benchmarks/20261203T193453Z-dc4-qos-report.json`. Both 10 MiB transfers, 20 successful part calls each, exact same deterministic ciphertext and actual legacy/native DC, generation 1, zero observed retry transitions, full remote SHA-256/decrypt/cleanup, three overlapping mixed ranges each, three distinct matching audio hashes. V1 439,075 B/s in 23.881s (428.78 KiB/s), legacy 777,477 B/s (56.47%); V2 397,218 B/s in 26.398s (387.91 KiB/s), legacy 931,713 B/s (42.63%). V1 baseline/mixed/recovered TTFB p95 2259.376/1586.868/1240.027ms; V2 1495.945/1453.426/854.961ms. Mixed matched-baseline medians 0.6831/1.4940. Local part p95 1375.17/2372.94ms. V2 cap remained 1 in all nine pressured admissions; recovered to actual peak width 3 outside pressure. No observed width-2 music throughput gain. V2's baseline individual TTFB 745.533/972.860/1495.945ms; variation plausibly contributes to conservative cap (external Range TTFB differs from internal producer measurement). Do not infer causation. Initial V2 live fixture was copied before final concurrent-observation/reconnect hardening; final candidate separately unit/PG-tested and live canary recorded below. Prior fixed pilot is historical and uses different seed/audio pattern, not a paired comparison against this trial.
- Full matrix, sustained playback stall/seek/replay, real adaptive recovery/route/recycle and performance release gate remain open. No 200 MiB trial or production enablement.


#### Historical DC4 final-candidate V2 live canary (2026-12-03; not DC2 release evidence)

- Independent isolated 10 MiB `pipeline-qos-adaptive-v2-music` run with a new seed, authenticated/selected/document DC4 guard, benchmark/QA/session locks, numeric profile, final hardened source and no concurrent regression workload during forwarding. PID 958924, exit 0, launcher 99.10s, PHPUnit 1/97 in 98.233s. Private log `benchmarks/20261203T193921Z-dc4-qos-v2-final-canary.log`; existing strict single-trial report validator passed. Not a paired V1 comparison (new source digest).
- Three true idle producer first-write latencies 1310.816/1010.915/1517.910ms, baseline EWMA 1304.251ms, budget 1956.376ms. Two healthy samples admitted cap 2. First three pressured windows each sent two concurrent part RPCs. Mixed producer first-write 1428.173/1642.799/2143.226ms, no baseline contamination (native epoch changed), third sample exceeded budget and immediately lowered signal cap to 1. Next six pressured windows each sent one part; no preemption of already-admitted work. Actual post-pressure part counts [1,1,2,2,2] after cooldown. Final two healthy producer completions restored signal cap 2, no further upload window available. This is measured 2→1 and post-pressure growth on actual MTProto, not a sustained playback QoS or adaptive crash test.
- All 20 part calls successful, generation 1, zero observed retry transitions, same-DC legacy/ciphertext verification and remote SHA-256/AES-GCM decryption/cleanup; QA journal absent, session activity clean and QA/session/matrix locks released. Forward 24.504s, 427,919 B/s (417.89 KiB/s), paired legacy 551,437 B/s (77.60%), local part call p95 2061.106ms. Sampled daemon peak RSS 71,692,288 B, caller 122,306,560 B. Three baseline/mixed/recovered exact 64 KiB ranges with distinct matching hashes; all three mixed ranges overlapped part calls. External Range TTFB p95 1519.406/2144.646/2052.367ms; median matched mixed/baseline ratio 1.4115, largest single-call overlap 1286.175ms. With only three samples per phase p95 is maximum; no browser playback stall or physical wire-concurrency claim.
- Final canary demonstrates the latency-aware music cap behavior, not an accepted throughput improvement. 77.60% paired legacy below >=90% gate; compare V1/V2/fixed/sequential only in the repeated 16-trial matched matrix, validate browser QoS and adaptive dirty recovery before production. Both flags remain default off; no production env/runtime changes.

- Final post-canary regression including diagnostic instrumentation: 122 tests / 1,454 assertions passed, 21.557s PHPUnit, exit 0; Laravel Pint 17 files, PHP/Bash syntax, diff check and 9/9 report tests passed. No branch/worktree, commit or push; working changes retained on main.


### DC2-only music QoS matrix blocker (2026-12-03)

- User routing constraint for this continuation is DC2 only. No further DC4 test traffic is authorized. Earlier DC4 concurrency/V1/V2 pilot logs remain historical evidence only and must not be mixed with DC2 results or used as DC2 release evidence.
- `.env` currently contains `MTPROTO_SERVER_DC="DC 2"`; `ROXI_TUS_PIN_MEDIA_DC` is absent, so `config/telegram.php` leaves `telegram.transfer_media_dc` null (auto mode). The configured DC value alone does not pin file-part routing. No `.env`, production flag, running service, or personal session was changed.
- The isolated QA identity is currently authorized on DC4. DC2 authorization-only preflight confirms the configured target selection but sends no payload. With a real `upload.saveFilePart` call to explicit media DC2 and the correct `SpecialMethodType::FILE_RELATED`, Telegram responds `danog\MadelineProto\FileRedirect: Redirect to dc -4`. The music fixture does not reach `messages.uploadMedia`; no chat message or published file is created. This is a Telegram server redirect, not evidence that DC2 upload succeeded. The prior attempt without the FILE_RELATED marker timed out; the corrected attempt surfaced the redirect in 16.473s. The preflight packet probe was 3/3 successful (326–360ms), but that small probe does not override the authenticated upload redirect.
- Do not silently follow the redirect, mutate the session's `authorizedDc`, copy auth keys manually, or use DC4 for additional benchmark traffic. The production `ForwardResumableUploadPart::applyMediaDcPin` converts a server redirect that conflicts with an explicit media pin into `MediaDcPinConflict`, preserving fail-closed behavior. Enabling `ROXI_TUS_PIN_MEDIA_DC=true` with this QA identity would therefore reject the transfer rather than make Telegram accept DC2. Leave the default-off pin and adaptive flags unchanged.
- Required prerequisite: a separately authorized disposable QA identity for which Telegram accepts the DC2 media-part route. Until then, the 16-trial DC2 QoS matrix and browser QoS comparison remain blocked. If the owner later wants a DC4-only comparison, obtain explicit approval first; it is outside this continuation.
- QA runner improvements retained: `run-tus-music-qos-matrix.sh` persists a mode-0600 deterministic seed and supports `--resume=STAMP`, reusing only fully verified trial logs. The new runner is DC2-only. The report can mark the legacy comparison unavailable when the auth DC differs, rather than inventing a cross-DC ratio. `QaConcurrentMusicRange` now uploads its synthetic audio fixture using bounded `upload.saveFilePart` calls on the selected media DC and records Telegram redirects explicitly.
- Final state after the failed DC2 pilot: `session.roxi-activity=clean`, no `pending.json`, QA/session-owner/matrix locks free, no active matrix or PHPUnit process. No production config changes, service restarts, commits, pushes, branches, or worktrees.
- Validation after QA tooling changes: `QaPipelineBenchmarkTest` 5 tests / 15 assertions (one opt-in skip); synthetic QoS report suite 10/10; PHP syntax, Python AST, Bash syntax, Pint and `git diff --check` passed. Live DC2 canary remains failed by Telegram redirect; no throughput or playback-quality conclusion is claimed.

### Independent DC2 QA profile (2026-12-04)

- Prepared an empty mode-0700 directory at `~/.local/share/roxifile-sharing-qa-dc2`. The original QA session and its historical benchmarks remain unchanged. No credentials were copied or generated. The operator must use a distinct disposable Telegram user (not the main Roxi user and not the original QA account) and create the two empty private broadcast channels described in the setup section.
- In a **private local terminal**, run `php tests/Live/setup-qa-mtproto.php --profile=dc2` and complete the normal Telegram authorization. Enter API credentials and login codes only locally. The profile uses the existing QA identity checks plus exclusion of the original QA account ID, and retains independent credentials, channels, and session state. Account home DC is assigned by Telegram, not by changing the proxy or local configuration; login itself may need to reach the account's assigned DC.
- After setup, run `tests/Live/run-tus-music-qos-matrix.sh --dc=2 --preflight-only`. The new profile is mandatory for this runner. Strict same-DC authorization guard restored (authorized and selected media DC both 2), followed by an actual paired 2 MiB legacy/TUS canary and remote SHA-256/decrypt/cleanup verification. No file publication to a chat. A DC mismatch or redirect stops before the matrix. The absent activity marker on an unused profile is not manufactured; the dedicated QA lock and any existing activity/owner marker are checked. After successful canary, run the full runner without `--preflight-only`; logs and saved seed live under the new profile only. Historical DC4 and old-account logs must not be copied into this run.
- Existing non-QoS fixtures retain the original QA directory and legacy audio preparation; the explicitly pinned music QoS fixture still rejects non-DC2 document routes. No production config, runtime, database, branch/worktree or original QA session changed.
- Local validation: 17 PHPUnit tests, 99 assertions, one opt-in simulation skipped; 10 synthetic report tests passed. Missing new-profile authorization refused before network access (exit 1). Live DC2 authorization and real canary have **not** been performed: operator account login is required.


#### DC2 setup credential reuse

At the operator's request, a fresh `--profile=dc2` setup reads `TELEGRAM_APP_ID` and `TELEGRAM_API_HASH` from the existing project `.env` and validates them locally without printing their values or passing them as command arguments. No manual API ID/hash entry is needed. The existing default QA profile keeps its previous manual credential setup; already initialized profiles keep their saved configuration. Only the application credential pair is reused: the new user must still authenticate independently, and all account exclusion and channel verification guards remain in force. The new QA config retains mode 0600 in the separate mode-0700 directory. No production environment or session changes.

#### Independent account preflight result (2026-12-04 local time)

The operator completed interactive authorization using the reused application credentials. Both destination channels and the distinct account ID were pinned; the new profile is independent of the original QA account. The dedicated IPC restart and authenticated `help.getNearestDc` USER_RELATED RPC returned `this_dc=4`, while the configured target was `-2`. Preflight failed closed with the strict paired DC guard (1 test, 8 assertions, 1 error, no payload). Private log: `~/.local/share/roxifile-sharing-qa-dc2/benchmarks/20261203T210723Z-dc2-qos-preflight.log`. Both QA identities therefore report DC4; the new account has not attempted a DC2 media upload. No canary or matrix started, pending journal absent, all three QA locks free. Preserve both profiles. DC2-only matrix remains blocked; do not infer DC2 from proxy location or application credentials.


#### MadelineProto 8.7.0 DC routing source and live diagnostics (2026-12-04 local time)

- Installed vendor revision 7b99dd0f2d964a492c377912ffce9f5ce61aa9ed. `MTProto.php` initializes the production current DC to 2; `getDataCenterId()` returns `currentDatacenter`, not the login state field. `MTProtoTools/CallHandler.php::methodCallAsyncRead` explicitly routes `USER_RELATED` to `loginState->getState()->authorizedDc`; `MTProtoSession/ResponseHandler.php` updates that login DC for USER_RELATED responses and surfaces file-related 303 migrations as `FileRedirect`. The legacy `MTProtoTools/Files.php::uploadFromCallable` begins at `authorizedDc` and selects its media endpoint where available. `DataCenterConnection.php` automatically performs protocol auth.exportAuthorization/auth.importAuthorization when an additional DC needs authorization; this grants access, not an arbitrary account-home migration. The vendor wrapper exportAuthorization returns a raw auth key and was deliberately not invoked. No credential/key extraction, direct mutation, or vendor edits. Telegram references: https://core.telegram.org/api/datacenter and https://core.telegram.org/constructor/nearestDc and https://core.telegram.org/api/files.
- `.env` defines MTPROTO_SERVER_DC=DC 2, MTPROTO_SERVER_ADDRESS and MTPROTO_PUBLIC_KEY. The connection factory does not use the latter two as DC routing overrides; the former controls the optional native media pin only (default off). Public endpoint configuration is not proof of account media routing.
- New explicit isolated `qa-dc-diagnose` fixture reads currentDatacenter and USER_RELATED help.getNearestDc response (this_dc/nearest_dc), without logging identity or secrets. Both independent QA profiles report current=4, this_dc=4, nearest_dc=4, configured target=2. This confirms the authorized route via the vendor dispatch contract, not direct extraction of the internal login state. The new DC2 profile alone sends one random 4096-byte temporary part to -2 with FILE_RELATED and no redirect replay or publication: acknowledged=false, redirect_dc=4. Diagnostic exit 0 means the diagnostic ran, not DC2 upload acceptance. Private logs: original profile benchmarks/20261203T211218Z-dc-diagnostic.log; new profile benchmarks/20261203T211221Z-dc-diagnostic.log. No 2 MiB canary or 16-trial matrix started. Both profiles remain independent. Strict paired preflight and DC2-only matrix guard unchanged; this separate fixture is not acceptance evidence. Production configuration and services unchanged.

### Auto DC policy and owner-approved paired matrix (2026-12-04 project date)

This continuation supersedes the earlier DC2-only QA restriction for the new **Auto DC** benchmark, not for explicit strict DC2 mode. No production session or .env changed.

- Native upload routing uses `ROXI_TUS_MEDIA_DC_MODE=auto|preferred|strict`. When omitted, the legacy pin flag retains its original behavior. Explicit Auto ignores the configured DC preference. Preferred checkpoints Telegram redirects and restarts the temporary file generation within the existing recovery budget; a changed document DC before sendMedia also triggers generation recovery. Strict rejects conflicting redirects before replay/publication. No arbitrary login DC change, auth-key manipulation or vendor edits. The existing route fingerprint is preserved for Auto and legacy Strict; Preferred includes its distinct policy/authorized route.
- The owner-scoped transfer projection exposes numeric generation and pending redirect DC. Connections displays last observed authorized DC and its observation timestamp (300s TTL, worker-local refresh throttled to 30s for unchanged DC, immediate update on changed DC). Cache failure does not alter transfer handling; no additional Telegram page RPCs. Advisory telemetry is not routing authority or continuous live account health.
- Validation: 99 PHPUnit tests/1307 assertions for policy/ingress/presentation; isolated PostgreSQL HTTP 118/2340; monitoring, owner-scoped Inertia projection and presentation 16/163; report validator 10/10. Direct `node node_modules/vue-tsc/bin/vue-tsc.js --noEmit` passed (the preexisting .bin wrapper could not resolve ../index.js); normal `npm run build` succeeded (6.62s Vite build). No browser visual pass claimed.
- `tests/Live/run-tus-music-qos-matrix.sh --dc=auto` discovers the actual authenticated route on the original disposable QA account before pairing; it accepts supported comparison DC2/DC4, leaves media pin empty, sets explicit Auto in isolated PHP configuration and requires matched authorization/target/legacy/document DC and same deterministic source digest. Every trial rechecks the expected DC. Strict `--dc=2` retains the separate profile guard. Auto uses the actual account uploader for the synthetic audio document and asserts the resulting document DC. New logs use `-auto-` and must not mix with previous pinned runs. A private seed and source/workload manifest permit resume only for the matching snapshot and scope; completed trials are individually verified before reuse.
- Actual Auto run PID 1145096, stamp 20261203T214108Z (UTC log timestamp): authenticated DC4 discovered, paired preflight passed. Real 2 MiB canary: 4 parts, width 2, generation 1, zero observed retries, 348855 B/s vs paired legacy 293622 B/s (118.81%); forward 6.012s vs legacy 7.142s. Full remote SHA-256, AES-GCM decryption and cleanup confirmed. This is a small integrity canary, not a statistically established throughput improvement. Full 16-trial run started; report and browser QoS remain pending. Logs under `~/.local/share/roxifile-sharing-qa/benchmarks/20261203T214108Z-dc4-auto-qos-*`. Production adaptive flags not enabled, no commit/push, no branch/worktree.


### Completed Auto DC repeated matrix (2026-12-04)

All 16 same-payload 10 MiB trials (two repetitions per mode/load, reversed second order) completed on the discovered DC4 route with no media pin. Both per-trial validators passed; generated report: `~/.local/share/roxifile-sharing-qa/benchmarks/20261203T214108Z-dc4-auto-qos-report.json`. All 320 TUS part calls accepted, generation 1 throughout, zero observed retry transitions, SHA-256/decrypt/cleanup verified for every trial. Same-DC legacy comparison available in every trial. Final session activity clean, pending journal absent, QA/session-owner/matrix locks free, launcher no longer running.

| Mode | Idle KiB/s | Music KiB/s | Idle mean paired legacy ratio | Music mean paired legacy ratio | Mean mixed per-trial TTFB p95 (ms) | Mean mixed/baseline p95 ratio |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| sequential | 236.57 | 67.29 | 61.43% | 34.85% | 7331.76 | 9.08x |
| fixed | 169.38 | 480.88 | 110.50% | 115.84% | 4650.67 | 7.40x |
| adaptive | 258.43 | 270.30 | 123.82% | 52.19% | 1322.21 | 2.32x |
| adaptive-v2 | 168.96 | 238.28 | 96.43% | 70.83% | 2963.13 | 5.80x |

Interpretation: V1 has the highest observed idle mean and lowest mixed mean of per-trial TTFB p95, but mixed throughput is only 56.21% of fixed (V2 49.55%). Fixed, V1 and V2 meet the provisional idle >=90% paired legacy ratio in both repetitions; sequential does not. Neither adaptive mode meets mixed >=80% fixed throughput or mixed p95 <=1.5x matched baseline consistently. V2 allowed two parts at admission once in the second mixed trial, then fell back to one; no demonstrated V2 improvement over V1. Only three range samples per phase per trial; p95 is effectively the maximum, not a population percentile. Network variability is large (legacy goodput differs across runs); these are descriptive observations, not causal rankings. Browser playback stalls/replay, longer transfers, live adaptive route/recycle and dirty IPC recovery are still unverified. Release gate stays open; retain default-off adaptive flags and sequential fallback. No production config/service change.


### V3 candidate and transition to functional release QA (2026-12-04)

At the owner's request, avoid repeating throughput benchmarks over the unstable network. Keep the completed Auto DC matrix as descriptive evidence, not a causal ranking. V3 is opt-in behind all three adaptive flags; it tolerates one slow successful window, reduces after two consecutive slow windows, removes goodput-only downshift, retains immediate failure reduction and the V2 producer-latency music cap, and grows only after three full healthy windows. It does not change lease, generation, durable ACK, drain, or publication contracts. V1/V2 and fixed fallback remain available. No live V3 improvement claimed.

Validation: 118 focused PHPUnit tests / 1479 assertions (including V3 out-of-order ACK retry and flag rollback), isolated PostgreSQL HTTP 120 / 2394, Chromium transfer manager including numeric DC redirect and generation change. Real-service isolated generation recovery fixture `--tus-generation` passed (25.41s launcher; synthetic Telegram transport): 1,048,689 ciphertext bytes, generation 2, accepted part indexes [0,0,1,2], media DCs [-4,-2,-2,-2], new file ID, exact SHA-256, client decryption and cleanup. Production flags unchanged. Continue FILE-10F security, publication reconciliation and cleanup; defer further speed tuning. Live adaptive browser stalls/dirty IPC recovery, independent security review and release validation remain open.

Real-service synthetic publication/cleanup fixture `--tus-cleanup` exit 0 (64.24s launcher): worker SIGKILL after accepted send before DB commit; replacement worker reconciled through messages.search; one synthetic remote message, one local file and operation, stable random ID, source retained and client decrypt verified. Concurrent cleanup commands, interrupted retirement, retained publication, exact quota reuse and receipt authorization verified. Actual remote Telegram cleanup not measured.

### FILE-10F — HTTP security and concurrency checkpoint (2026-12-04)

- Protected registration is a versioned TUS extension: require the normal 1.0.0 header, reject Content-Encoding and unsupported defer/concat extensions, validate declared length, enforce 128 KiB actual registration limit, and reject malformed/non-object JSON. Existing browser client already includes the header. Plain creation and empty-body controls reject encoded requests; DELETE requires an empty body. The Caddy 4 MiB TUS body cap remains the outer bound; this is application-level validation, not a claim that PHP never buffers a request.
- New HTTP regressions verify stale account scope cannot create/read/patch/retry/cancel even an owned reservation; rejected requests leave source bytes and offset unchanged. Destination disabled after claim prevents dispatch of native RPC and preserves the source. Existing owner authorization and CSRF remain required; absence of the optional browser scope header still permits authenticated compatible TUS clients. No authorization change to workspaces, public file requests or encrypted grants.
- Targeted PHP tests 6/90; isolated PostgreSQL HTTP suite 124/2443; independent PostgreSQL sessions 27 PASS checks (includes sharing/device grants, concurrent TUS capacity, writer, publication, retry and part leases). Actual private Redis/PostgreSQL/Reverb/Octane HTTP fixture `python3 tests/Live/run-production-like.py --tus-recovery` exit 0: CSRF, owner isolation, stale browser scope, protocol and control body guards verified; actual worker SIGKILL, synthetic remote part calls [0,1,1,2], 3 unique parts, DB/Cache fencing, identical SHA-256 and client decryption, cleanup. No external Telegram call for this test. Logs on Omarchy: `/tmp/roxifile-f-wire-security.log`, `/tmp/roxifile-f-security-pg-http.log`, `/tmp/roxifile-f-security-pg-races.log`.
- Functional security checkpoint complete in the stated scope; live adaptive recovery, independent security review and production acceptance remain open. No new throughput run, no 200 MiB test, no production flags or services modified.

### FILE-10F — Live functional publication recovery checkpoint (2026-12-04)

Dedicated original QA account, isolated real PostgreSQL, Redis, Reverb, Octane and actual MadelineProto session. Invocation: `python3 tests/Live/run-production-like.py --tus-live-publication`; PID 1213677, exit 0, launcher 158.41s, scenario 142.73s (includes natural lease expiry; not a throughput test). Private log: `~/.local/share/roxifile-sharing-qa/benchmarks/20261203T224633Z-functional-publication-recovery.log`.

Exactly 1,048,689 ciphertext bytes, actual worker SIGKILL after accepted remote send but before local publication registration. Replacement respected the original live DB lease, then automatic dirty IPC shutdown/recovery succeeded. Publication RPCs: messages.uploadMedia, messages.sendMedia, messages.search; no second application send. Exactly one verified remote message and one local File and FileOperation, unchanged random ID, intact source, downloaded ciphertext identical to original, client authentication/decryption verified. The exact journal-matched QA message was deleted and its absence confirmed; local spool and receipt cleanup succeeded. All isolated services terminated. This validates the current candidate publication path, not live V3 adaptive recovery or all deployment/browser combinations. The release checklist records the remaining admission/drain control gap and independent review; production gates remain closed. No speed matrix or production modifications.

### FILE-10F — Durable admission and drain control (2026-12-04)

New migration adds admission_paused to the existing resumable_upload_capacity singleton. Transition and creation share the same database row lock; no worker restart or cache-based gate. CLI files:tus-admission status|pause|resume [--json] shows aggregate pending/receiving/forwarding/uncertain/needs_review/cleanup/active_leases/receipts. Counts overlap. Drain completion excludes cleaned receipts, requires closed admission and zero pending/live leases/uncertain publications. Pause rejects new native registrations with 503 and Roxi-Tus-Admission: paused; it leaves the existing owner-authorized paths, quotas, lease and publication recovery intact. Fresh selection after refresh uses existing standard uploads; stale page rejection is explicit, never automatically retried or downgraded. Migration defaults open for backward compatibility; existing candidate feature flags remain disabled by default.

Validation: targeted PHPUnit 6/180; isolated PostgreSQL HTTP 127/2543; 28 independent PostgreSQL checks including two blocked registrations observing committed pause (both 503), explicit reopen and previous quota race; frontend 12/12; Chromium actual File Manager queue test with stale-page rejection, refreshed drain banner, exact-source resume, fresh legacy selection and reopen passed; TypeScript/build passed. Real local PostgreSQL/Redis/Reverb/Octane synthetic Telegram fixture --tus-drain exit 0 (77.69s launcher): pause visible to running workers, existing partial reservation retained, protected/plain registrations refused, actual SIGKILL after synthetic accepted send, read-only reconciliation, one message/file/operation, authenticated decryption, spool cleanup and retained receipt, drained status and explicit resume verified. No live Telegram call in drain fixture; previous live publication recovery evidence remains separate. Deployment-specific schema rollback still needs rehearsal. No migration to production, no config flag or service restart, no new throughput benchmark.

### FILE-10F — Local deployment and rollback rehearsal (2026-12-04)

- PostgreSQL 18.7 private cluster `tests/Concurrency/run-postgres.sh --admission-rollout` passed: prior schema with partial upload and private spool, upgrade retains exact reservation/checkpoint and claim sequence, pause survives reconnect, existing upload resumes byte-exact, unsafe rollback blocked for paused/pending/active lease/uncertain publication states. Private custom-format pg_dump and transactional pg_restore into separate isolated database preserve all reservation fields, gate and uncertain publication identity; original remains unchanged. Confirmed synthetic receipt is retired by normal local cleanup, then quiesced schema rollback and reapply preserve the receipt. Backup is database-only, not a restored spool, Madeline session or external Telegram state.
- Migration down now acquires the existing capacity row lock and rejects absent singleton and unresolved publication explicitly. Operators must still quiesce all incompatible writers and workers before rollback. No broad downgrade assumed safe.
- `python3 tests/Live/run-production-like.py --tus-rollout` exit 0 (68.28s launcher): actual private PostgreSQL/Redis/Reverb/Octane, cached configuration/routes and scheduler registration, actual Octane stop/start preserves closed admission and exact committed offset; synthetic Telegram worker SIGKILL after send, read-only reconciliation, one message/file/operation, retained source, decrypt and cleanup, explicit reopen. No remote Telegram traffic or production services touched. Temporary fixture removed. Composer platform requirements exit 0 on PHP 8.5.12; local Node 26.13.1, CI documented Node 24 not rerun here.
- Coordinated upgrade and rollback procedure in RUNBOOK.md. Target host supervisor/TLS/proxy configuration and consistent full backup of database, private spool, application secrets and Madeline state remain deployment-specific acceptance items. Independent security review and public-release approval remain open. No migration applied to original application DB, no production flags/restarts, no new benchmark.

### FILE-10F — Final bounded internal security review (2026-12-04)

Reviewed the current TUS ingress/publication, admission and session-route changes, owner scoping, encryption envelope/committed source checks, fenced RPC/reconciliation, advisory DC projection and sensitive response/log paths. Added generic bodyless 422 for InvalidArgumentException on TUS endpoints even with HTML Accept (no session input flash); both Caddy configurations now remove the offline scope header; disabled and deleted connections do not expose cached DC. Updated the older DELETE presentation regression to send a bodyless request and explicitly assert rejection of JSON-body cancellation. Two focused security regressions passed (14 assertions), and presentation tests 5/76 passed. Full regression rerun: 1,012 tests discovered, 1,003 passed, 9 skipped, 9,400 assertions, exit 0. Final isolated PostgreSQL HTTP 128/2553; frontend tests 12/12; report tests 10/10; Pint 41 files. Cached real-local-service rollout with actual access-log redaction and synthetic Telegram publication crash/reconciliation/cleanup passed (exit 0, 69.24s). Composer locked audit and npm audit exit 0, zero reported advisories; heuristic added-source secret-pattern check found no matches. Neither audit nor first-party review establishes absence of vulnerabilities. Independent penetration testing, deployment-specific verification and release approval remain open. No production service/config/migration change, no speed benchmark.

### Additional bounded adversarial review (post-9bc6bca, 2026-12-04)

- Spool opens now reject multiply-linked files, symbolic links, nonregular files, incorrect owner or mode and mismatched path/descriptor inode. Existing handles revalidate on subsequent file opens; checkpoint reads are bounded and checkpoint replacement can retry at most three times. This reduces unsafe reads/writes from malformed private storage, not a sandbox against a compromised same-UID process.
- Owner transfer list now excludes soft-deleted and bot destinations and expired cleaned receipts; unresolved publication stays visible after expiry. Added hard-link rejection and list/expiry regressions. 170 focused PHPUnit tests / 2877 assertions passed, exit 0. Isolated PostgreSQL HTTP 130/2574 passed, exit 0.
- Extended isolated admission rollout fixture: quiescent private DB snapshot plus matching spool payload, checkpoint and lock copied into a separate private restore directory; verify restored DB offset/length/checksum against exact bytes and validated spool checkpoint, retain ambiguous publication marker. Upgrade, restore and rollback/reapply passed. Test copies are private and disposable, not an encrypted full backup or live Telegram session restore.
- Read-only local systemd snapshot showed five application services active. Native TUS and experimental flags in local .env remain disabled; no restart, migration or release activation. Independent external review and deployment-specific acceptance remain open.

### FILE-10 — Bounded final functional QA (2026-12-04)

- New opt-in isolated live fixture `python3 tests/Live/run-production-like.py --tus-adaptive-recovery --tus-browser-music`: actual V3 admission observed at width 1 with music pressure and cap 1; SIGKILL after a real accepted second part before local ACK, third part not admitted, natural DB/cache fencing and automatic dirty IPC recovery. Replacement dispatched the identical uncertain part and the previously unadmitted part; remote accepted call order [0,1,2,1], exactly three unique part indexes, same file ID, exact 1,048,689-byte ciphertext, client authentication/decryption, cleanup. Actual 65,536-byte HTTP 206 audio range digest matched before/during/after recovery; IPC boundary overlap 862.95 ms, Chromium playback advanced 0.260972 s in the sampled mixed window with zero waiting/stalled events, same-page explicit replay and seek after recovery. Launcher exit 0 (189.40s including natural lease expiry); private log `benchmarks/20261203T232223Z-adaptive-v3-browser-recovery.log`. Not a speed benchmark, sustained playback measurement, or proof of automatic browser replay.
- Small actual SOCKS5 endpoint switch `tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=pipeline-worker-route-change` exit 0 (1/25): verified bidirectional relay, first ACK before complete ingress, new route/generation/file ID, preserved source digest and exact remote SHA-256, no persistent Telegram publication. Private log `benchmarks/20261203T232620Z-functional-route-change.log`. New deterministic V3 regression switches proxy settings during a leased window, permits the old route window to settle and replays immutable source on a new generation before subsequent dispatch. This is not a real physical proxy switch during an outstanding RPC.
- 50 MiB + 17-byte functional synthetic plaintext scenario: 101 exact big-file parts, 4 MiB backlog watermark rejects an extra PATCH without offset movement, quota rejects a new reservation, V3 width/ledger <=4, incremental SHA-256, inputFileBig with exact count, one synthetic message/file/operation, local PHP allocated peak growth <=32 MiB, cleanup and quota reuse. Together with active-window route change: 2 PHPUnit tests / 719 assertions passed. Final isolated PostgreSQL HTTP 132/3293 passed. No new throughput or 200 MiB run.
- Prior 16-trial Auto DC matrix, real 50 MiB encrypted transfer and fixed parallel live recovery remain historical evidence. Do not interpret network-variable timings as causal performance rankings. Independent security review, target deployment and backup/session acceptance, long-lived/outage and stable-network resource/QoS gates remain separate from bounded implementation QA.

- V3 idle companion `python3 tests/Live/run-production-like.py --tus-adaptive-recovery` exit 0 (166.71s launcher, 141.269s scenario): admitted width 2 without music pressure, observed IPC overlap 521.61 ms, actual worker SIGKILL, part 2 durable out-of-order ACK, part 1 uncertain. Replacement replayed only part 1; real accepted call order [0,2,1,1], three unique indexes, stable file ID, exact 1,048,689-byte ciphertext and authenticated client decrypt, natural cache/DB lease fencing, automatic dirty IPC recovery, cleanup. Private log `benchmarks/20261203T232738Z-adaptive-v3-idle-recovery.log`.
- Current plaintext live fixture `tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=pipeline-worker-plain` exit 0 (1/18, 5.50s launcher): 524,305 random plaintext fixture bytes, first actual ACK before final browser ingress, two parts and exact remote SHA-256/local checksum, cleanup; no sendMedia/persistent message. Private log `benchmarks/20261203T233034Z-functional-plaintext.log`. Actual publication crash recovery independently verified on the protected path earlier.
- Bounded functional implementation closure only. Original baseline 9bc6bca, final changes recorded in the implementation-completion changeset; no branch/worktree, no primary database migration, no primary service restart or feature activation. Independent penetration testing and target acceptance remain mandatory.
