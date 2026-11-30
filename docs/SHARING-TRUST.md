# Experimental sharing contact trust (SHARE-SEC-01 B2)

This is a review candidate, not an approved end-to-end sharing protocol. Device
registration is live, and users can exchange and pin contact cards, but no
encrypted file grant, envelope persistence, or ciphertext delivery has been
enabled. Existing deny paths must remain in place.

## User lifecycle

1. Both users enroll a sharing device under Settings → Sharing devices.
2. A user opens Settings → Trusted recipients, creates a contact card for an
   active, locally available device and explicitly activates its digest on the
   server. The signing key is independent of the RSA decryption key. Both
   private keys are non-extractable browser CryptoKeys; they are not sent to
   Laravel, and both survive logout in the personal browser profile.
3. Exchange the card directly, and compare the full 64-character verification
   code over a separate independently trusted channel. Do not copy the code
   from the untrusted card or rely on a display name. The receiving browser
   verifies the card signature and code, checks exact-card server status and
   stores a local pin under the current account scope.
4. Every device requires a separate verification. Local trust is not
   synchronized. A replacement for the same RSA device requires explicitly
   revoking the old local pin, then verifying the replacement code. Revoked
   local pins are tombstones; a new card is required to establish trust again.
5. Disabling/replacing the card or revoking its underlying enrolled device
   makes its server status inactive. Initial page load and manual refresh
   check up to 10 nonrevoked pins; other entries can be checked individually.
   Status is only an observation at last check, not authorization.
6. On browser data loss, enroll a replacement device, revoke the old device,
   and independently reverify contacts. No escrow, private-key export or
   automatic migration of trust is supported.

## Review candidate wire format

All cryptographic operations use Web Crypto. JWS compact serialization follows
RFC 7515 / ES256 (RFC 7518): the protected header has exactly the locally
expected alg and typ, the signing input is the ASCII protected-header and
payload base64url segments separated by a dot, and the signature is the 64-byte
IEEE P1363 R || S representation. No externally supplied algorithm or key
lookup is accepted. The application payload is experimental; the parser
accepts only the exact canonical compact JSON encoding and expected schema.

Contact protected header: `{"alg":"ES256","typ":"roxifile-contact-card+jws"}`.
Payload is the JSON array (in order):

- `roxifile:contact-card:experimental:1`
- instance ID (64 lowercase hex)
- account ID (positive safe integer)
- RSA SPKI SHA-256 fingerprint (64 lowercase hex)
- RSA 3072-bit OAEP/SHA-256 public SPKI (canonical unpadded base64url)
- P-256 ECDSA public SPKI (canonical unpadded base64url)
- random 32-byte nonce (canonical unpadded base64url)

The contact verification code is SHA-256 of the exact UTF-8 payload bytes,
not of the randomized signature. The code binds both keys, account, instance
and nonce. The card signature proves possession of the signing key only; it
is not evidence of account identity without an independent code comparison
and account/device status. The server stores only the card digest, not the
card, signing key or private pins. This owner-authorized opt-in is not a
server certificate or signing-key proof-of-possession ceremony.

File-key protected header:
`{"alg":"ES256","typ":"roxifile-file-key+jws"}`.
Experimental file payload is a fixed-order JSON array:
domain string `roxifile:file-key-distribution:experimental:1`, instance,
grant ID, owner account ID, connection ID, file ID, recipient account ID,
recipient RSA fingerprint, exact ROXIF001 header, sender card digest,
recipient card digest, envelope version, envelope algorithm, wrapped key.
The existing RSA-OAEP wrapping uses the separate context-bound label in
contentsEncryption.ts. A receiver checks both independently pinned card
digests, every expected scope field and signature before unwrapping.
The JWS wrappers have tests but no application-level callers or persistence.
They cannot check current server status or grant authorization themselves.

## Server trust boundaries and remaining gates

- Only a verified and recently reauthenticated owner may activate, replace
  or retire a digest for their active, nonstale device. The operation locks
  the account and device, checks the expected prior digest, and never
  resurrects retired digest records. Limits: 20 card records per enrolled
  device; 200 local cards/pins per account (25 local own cards per RSA device).
- Exact-card status requires authenticated verified callers, the current
  account-scope header, CSRF, throttling and the already known recipient ID,
  RSA fingerprint and digest. The response is an advisory boolean. There
  is no public key directory, user search or listing of another account.
  Knowledge of the exact tuple allows status probing; it is not a secret
  capability for accessing a file. A malicious server can lie about status.
- Local pins are protected against silent substitution by the independent
  digest, but same-origin malicious code, device compromise or a malicious
  server that changes the served JavaScript can defeat the browser boundary.
  A self-signed card alone must never bootstrap trust. Local storage cannot
  provide tamper-proof audit or cross-device trust synchronization.
- No guarantee of forward secrecy, sender non-repudiation, revocation of
  already obtained keys/plaintext, or anti-replay of a previously valid
  file envelope. ECDSA and RSA keys have separate roles.
- Before enabling Phase C, independently review the wire format, key binding,
  authenticated distribution, replay/expiry, revocation and failure semantics;
  add online exact-card checks at both ends, grant snapshot/version and
  transactional authorization, device rotation/grant reauthorization, and
  enforce private no-store delivery. Evaluate a standard authenticated
  key-distribution profile instead of deploying the experimental payload
  unchanged. Firefox, Safari, real UI QA, Telegram integration and PostgreSQL
  concurrency/penetration testing remain release gates.
