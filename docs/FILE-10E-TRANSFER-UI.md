# FILE-10E — Transfer Manager frontend coordination (P0)

2026-12-02 — incremental delivery, not a production release.

## E.3: server actions

The candidate transfer panel uses the existing owner-scoped TUS API. It does not create an alternate upload or transfer history system.

- Retry: empty POST to /files/tus/{uuid}/retry; cancellation and completed receipt removal: DELETE /files/tus/{uuid}. Send Tus-Resumable: 1.0.0, same-origin session and Laravel CSRF header. Require HTTP 204 and reload the authoritative list. Do not retry mutations automatically.
- Cancel requires inline confirmation. Server-side publication/lease/ownership checks remain authoritative. Do not offer retry or cancellation for reconciling, finalizing, needs-review, retiring or unknown states. Clearing is offered only for fully received/acknowledged, cleaned, published receipts and does not delete the published file.
- Current list does not expose all retry/cancel predicates. The controls use conservative visible-state hints and handle conflicts without leaking arbitrary server error messages. These hints are not promises of eligibility. An interrupted or rejected request is not proof of cancellation.
- No local source controller is mounted yet: do not show fake pause/resume actions or treat a browser pause as a Telegram-forwarding pause. The legacy upload queue remains unchanged.

## Requested backend contracts (for FILE-10G / FILE-10E integration)

These are proposals to coordinate, **not fields currently implemented or consumed**. Please confirm actual names and semantics before wiring them into the UI.

1. For the existing owner-scoped transfer list, return explicit server-derived retry, cancel and clear-receipt eligibility booleans. Evaluate existing authorization, feature gates, publication markers, lease/state and expiry. Keep raw lease tokens, protected metadata, keys, routing details and internal errors out of the response. A stale allowed action may still return 409.
2. Expose a safe UTC retry-not-before timestamp if retry scheduling is applicable; absence means no countdown. Expose a sanitized needs-review category only if safe.
3. For FILE-10G, distinguish contiguous ACK bytes from total uniquely acknowledged bytes for the same upload generation. Confirm the semantics of the existing acknowledged field and Roxi-Telegram-Offset header before changing either. Propose separate total ACK bytes, acknowledged/total parts, in-flight part count, configured/effective concurrency and supported adaptive-concurrency state. Generation changes must invalidate previous Telegram progress/rate samples; do not sum replayed ACKs. Do not return invented zero values when telemetry is absent. Any adaptive status must be server-reported, not inferred.
4. For E.5, provide mode-specific upload admission gates derived from the existing plaintext/encrypted config and authorized destination eligibility. The current tus_transfers_enabled page prop only enables monitoring; it is not evidence that either mode can create new reservations. Do not silently downgrade an encrypted transfer or retry a rejected reservation via legacy upload.
5. For E.4, confirm a stable non-secret installation scope for persisted client transfer records, alongside account and origin. HEAD is authoritative for byte offset. Recovery must verify the exact original bytes; same name/size/mtime alone is insufficient. Encrypted recovery requires retaining the original ciphertext and associated opaque registration metadata, never plaintext encryption keys in localStorage. Evaluate IndexedDB for scoped records, OPFS for exact ciphertext and File System Access API for user-authorized source handles; require explicit source reselection if no trusted bytes are available.
6. Cancellation currently retires/removes a receipt; a vanished row is not a durable cancelled status. If cancellation history is required, agree on a safe terminal receipt/history contract and retention policy rather than synthesizing server history in the browser.

## Validation / remaining

E.1/E.2 remain candidate implementations: collapsed panel, protected names, sampled progress, generation reset and Telegram-only ETA. E.3 server actions are implemented. Browser ingress pause/resume and individual browser retry remain dependent on E.4/E.5. E.6–E.8 are not complete. No production flags changed, no services restarted, no live Telegram QA session used.

Targeted action/metrics unit tests: 6 passed. Full non-browser frontend run: 253 passed, 15 browser tests skipped, 0 failed. TypeScript: direct vue-tsc entry point passed (npm script's pre-existing broken .bin shim fails). Isolated production build passed, with an optional font fallback dependency warning. Chromium fixture passed twice, including retry conflict, duplicate-action guard, cancellation confirmation, receipt removal, desktop/mobile overflow, actual Persian translation/RTL and light/dark theme checks. It uses mocked owner endpoints, not real Telegram.
