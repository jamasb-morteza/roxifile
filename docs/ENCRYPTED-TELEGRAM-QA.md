# Phase F.3 — real Telegram QA runbook

Status: **blocked on dedicated destinations and isolated live-grant environment**.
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
A separately reviewed isolated Laravel/browser/worker integration environment
with real disposable Telegram credentials is still required; do not weaken the
gate to connect the existing development worker.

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

The preflight was run on the development workstation on 2026-11-30:
worker/MTProto readiness passed, both designated connections missing, exit 1.
No live transfer, credentials, settings, worker restart or personal files were
modified. Release remains blocked.
