# Telegram proxy diagnostics

Use Settings → Proxies → the activity icon (Ping and packet test). It runs independent, bounded checks on the selected saved SOCKS5/HTTP CONNECT profile or the explicit No Proxy route; results appear on the card and in its information popover.

## CLI

Run from the application host as its authorized OS user. Select exactly one route:

```bash
php artisan telegram:proxy-probe --proxy=1
php artisan telegram:proxy-probe --worker --json
php artisan telegram:proxy-probe --direct --json
php artisan telegram:proxy-probe --proxy=1 --quick
php artisan telegram:proxy-probe --proxy=1 --history
php artisan telegram:proxy-probe --worker --history
```

Replace 1 with a saved profile ID. --worker resolves the effective worker default, including legacy configuration; if none exists, it is direct. --quick preserves the original two-check TCP/HTTPS probe. Exit 0 means every requested route check (TCP, HTTPS destinations, MTProto packets and DoH) passed; exit 1 means one or more failed; application-host gateway/counters are advisory; exit 2 means invalid route selection. JSON returns numeric timings, sample outcomes and fixed error codes, not credentials. --history returns the latest 20 saved snapshots as JSON without probing. Full probes are recorded; quick probes are not.

## Administrative JSON API

POST /api/v1/admin/telegram/proxy-probe

```json
{"telegram_proxy_id": 1, "include_packets": true}
```

A null telegram_proxy_id explicitly selects direct, not the worker default. Omit include_packets (or set false) for the backward-compatible quick probe. The existing POST /settings/proxies/probe supports the same request. Both require the application's authenticated web session, CSRF token, worker administration permission and recent password confirmation; the shared rate limit is six requests per minute. This is a session-authenticated API, not a new bearer-token or public health endpoint.

## Interpretation

| Check | What it establishes |
|---|---|
| proxy_tcp | TCP connection to the configured proxy listener (omitted for direct). |
| mtproto | TCP connection/tunnel to the fixed DC 2 endpoint. |
| https | TLS/HTTP response from the Telegram Bot API origin; no token needed. |
| packets | Three fresh tunnels; bounded MTProto req_pq_multi requests and structure/nonce-matched resPQ responses. |
| destinations | Five fixed TLS-verified HEAD checks: Telegram Bot API, Telegram Web, Google, Cloudflare hostname and Cloudflare IP. Any HTTP response other than proxy authentication rejection establishes HTTPS reachability, not application success. |
| dns | Fixed A query for api.telegram.org through Cloudflare DNS-over-HTTPS at 1.1.1.1 via the selected route. Only status, latency and answer count are stored. Not a measurement of the proxy's internal DNS resolver. |
| host_network.gateway | Best-effort two ICMP requests to the Linux application's default IPv4 gateway, derived from the kernel route table. ICMP may be blocked; unavailable is not a failed proxy. No caller-supplied target. |
| host_network.tcp_delta | Difference in host/network-namespace OutSegs and RetransSegs during the whole probe, from /proc/net/snmp. Includes unrelated traffic. Never interpret as proxy-specific packet loss. |

Packet samples report tunnel_ms, rtt_ms (after tunnel creation), sent_bytes, received_bytes, stage, ok and a sanitized error code. Aggregate success counts and min/mean/max RTT include successful samples only for RTT. A timeout before tunnel creation differs from a timeout awaiting a response. Each remote check/sample has a five-second cancellation budget; HTTPS and MTProto branches overlap with at most three active remote requests, plus a bounded local gateway check; no direct fallback, arbitrary destination, file upload or session authentication is attempted. The byte counts are application-frame bytes, not TCP retransmission or wire-byte counters. A successful response proves an application round trip to the probe endpoint, not authenticated server identity, ICMP ping, packet loss or achievable file transfer bandwidth.

## History

Full panel/API/CLI probes write sanitized results to `telegram_proxy_probe_history`; latest 100 snapshots per selected saved proxy, explicit direct route, or separate effective-worker route. PostgreSQL per-route transaction locks serialize retention. Profile deletion cascades its history. History can span configuration edits: a profile ID identifies the profile, not an immutable VPN endpoint. No background polling by default. A failed insert returns history_id=null without hiding the network results.

Read-only endpoints (same permission and recent password confirmation; independent shared 30/min limiter):

- GET /settings/proxies/probe/history
- GET /api/v1/admin/telegram/proxy-probe/history

Query telegram_proxy_id=ID for a saved profile; omit it for direct; worker=1 for the distinct CLI worker history. Use before=next_before to retrieve the next 20 rows. History contains UTC observation time, duration, source, route type and sanitized measurements. The panel loads a selected profile's history on demand. No arbitrary remote VPN endpoint discovery or provider-side metrics; a loopback SOCKS listener cannot identify the upstream server. No local DNS leakage from the DoH test or direct fallback.

## Automated upload QA

The isolated large-file fixture captures timestamped QA NETWORK PROBE before the run, during stalls (60 seconds without contiguous ACK progress, maximum once per 120 seconds), and on failure. QA LARGE FAILED reports last known safe progress and runtime counters. Compare these with transport errors and ACKs; a local listener may remain healthy during an upstream VPN outage. A fixed DC 2 probe does not establish health of every authorized media DC, and network conditions can change between snapshots. Do not automatically diagnose all upload timeouts as VPN faults, or change upload retry policy based solely on a probe.

No production flags, proxy configuration or live Telegram session are changed by these diagnostics.
