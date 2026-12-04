"""Bounded isolated socket HTTP tests, only the Telegram transport is synthetic."""
import hashlib
import hmac
import http.client
import json
import time
from urllib.parse import urlsplit
from production_like_stress import Client, HttpMetrics

BLOCK = 512 * 1024

def require(condition, message):
    if not condition:
        raise RuntimeError(message)

def run_bridge(root, origin, port, fixtures, key):
    clients = {role: Client(origin, info, info["credentials"], HttpMetrics()) for role, info in fixtures.items()}
    web = urlsplit(origin)
    def events():
        path = root / "bridge-events.jsonl"
        return [json.loads(line) for line in path.read_text().splitlines() if line] if path.exists() else []
    def wait(predicate, label, timeout=15):
        end = time.monotonic() + timeout
        while time.monotonic() < end:
            if predicate():
                return
            time.sleep(.1)
        raise RuntimeError(label)
    def request(role, mode, range_=None, *, via_web=False, method="GET", token=None):
        info = fixtures[role]
        f = info["files"][mode]
        expires = int(time.time()) + 55
        headers = {"Connection": "close"}
        if via_web:
            headers.update(clients[role].headers)
            conn = http.client.HTTPConnection(web.hostname, web.port, timeout=20)
            path = f"/files/{f['id']}/stream-download"
        else:
            capability = hmac.new(key.encode(), f"{f['id']}:{info['userId']}:{expires}".encode(), hashlib.sha256).hexdigest()
            headers.update({"X-Roxi-Download-User": str(info["userId"]), "X-Roxi-Download-Expires": str(expires),
                            "X-Roxi-Download-Capability": token if token is not None else capability})
            conn = http.client.HTTPConnection("127.0.0.1", port, timeout=20)
            path = f"/files/{f['id']}/content"
        if range_ is not None:
            headers["Range"] = range_
        conn.request(method, path, headers=headers)
        return conn, conn.getresponse()
    def close(pair):
        pair[1].close()
        pair[0].close()
    def complete(*args, **kwargs):
        pair = request(*args, **kwargs)
        try:
            response = pair[1]
            return response.status, dict((k.lower(), v) for k,v in response.getheaders()), response.read()
        finally:
            close(pair)
    size = fixtures["first"]["files"]["normal"]["size"]
    data = b"A"*BLOCK+b"B"*BLOCK+b"C"*(BLOCK-13)
    for via_web in (False, True):
        for range_, start, end in [(None, 0, size-1), ("bytes=7-17", 7, 17), (f"bytes={BLOCK-7}-{BLOCK+7}", BLOCK-7, BLOCK+7), ("bytes=-9", size-9, size-1)]:
            status, headers, body = complete("first","normal",range_,via_web=via_web)
            require(status == (200 if range_ is None else 206), f"Incorrect range status {status}")
            require(body == data[start:end+1], "Incorrect range bytes")
            require(int(headers["content-length"]) == len(body), "Wrong length")
            if range_:
                require(headers["content-range"] == f"bytes {start}-{end}/{size}", "Wrong content range")
        before = len([e for e in events() if e["event"] == "started"])
        status, headers, body = complete("first","normal","bytes=-9",via_web=via_web,method="HEAD")
        require(status == 206 and not body and headers["content-length"] == "9", "HEAD not range-correct")
        require(len([e for e in events() if e["event"] == "started"]) == before, "HEAD started a remote read")
        require(complete("first","normal",f"bytes={size}-",via_web=via_web)[0] == 416, "Invalid range not rejected")
    require(complete("first","normal",token="0"*64)[0] == 401, "Invalid capability accepted")
    print("PASS real Amp socket + Octane HTTP full, prefix, cross-block, suffix, HEAD, invalid range, invalid token", flush=True)

    for mode in ("corrupt","short"):
        pair = request("first",mode,via_web=False)
        try:
            require(pair[1].status == 200, "Unexpected initial response")
            try:
                pair[1].read()
                raise RuntimeError("Bad upstream body was accepted as complete")
            except http.client.IncompleteRead as error:
                require(error.partial == b"A"*BLOCK, "Invalid block escaped verification")
        finally:
            close(pair)
    require(complete("first","bad-header",via_web=True)[0] == 502, "Malformed upstream length accepted")
    print("PASS corrupt/truncated block aborted, malformed upstream headers rejected through proxy", flush=True)

    # Read a prefix from each slow response and keep the sockets open.
    held = []
    try:
        for role in ("first","first","second","second"):
            pair = request(role,"slow")
            held.append(pair)
            require(pair[1].status == 200 and pair[1].read(32) == b"A"*32, "Slow stream not admitted")
        started = len([e for e in events() if e["event"] == "started"])
        for _ in range(8):
            status, headers, _ = complete("first","normal")
            require(status == 429 and headers.get("retry-after") == "5", "Owner limit failed")
            status, headers, _ = complete("third","normal")
            require(status == 503 and headers.get("retry-after") == "5", "Global limit failed")
        status, headers, _ = complete("first","normal",via_web=True)
        require(status == 429 and headers.get("retry-after") == "5", "Proxy lost owner backpressure")
        status, headers, _ = complete("third","normal",via_web=True)
        require(status == 503 and headers.get("retry-after") == "5", "Proxy lost global backpressure")
        require(len([e for e in events() if e["event"] == "started"]) == started, "Excess requests reached upstream")
        print("PASS four held responses, 18 bounded excess requests refused without starting upstream", flush=True)
    finally:
        for pair in held:
            close(pair)
    wait(lambda: len([e for e in events() if e["mode"]=="slow" and e["event"]=="disposed"]) >= 4, "Bridge responses not disposed")
    wait(lambda: len([e for e in events() if e["mode"]=="slow" and e["event"]=="aborted"]) >= 4, "Slow upstream not aborted")
    require(complete("first","normal",via_web=True)[2] == data, "Permit not recovered")
    print("PASS actual socket disconnect releases all four permits and cancels upstream", flush=True)

    pair = request("first","slow",via_web=True)
    try:
        require(pair[1].status == 200 and pair[1].read(32) == b"A"*32, "Proxy slow stream not admitted")
    finally:
        close(pair)
    wait(lambda: len([e for e in events() if e["mode"]=="slow" and e["event"]=="aborted"]) >= 5, "Octane client disconnect not propagated", timeout=18)
    require(complete("first","normal",via_web=True)[2] == data, "Proxy did not recover")
    print("PASS Octane client disconnect propagated to worker; subsequent file succeeds", flush=True)

    # The real reservation admission is exercised without running Telegram jobs.
    client = clients["third"]
    first = fixtures["third"]["files"]["normal"]["id"]
    second = fixtures["third"]["files"]["short"]["id"]
    client.request("reserve first",f"/files/{first}/prepare-download","POST",b"{}", "application/json",expected=(202,))
    client.request("reserve second",f"/files/{second}/prepare-download","POST",b"{}", "application/json",expected=(422,))
    client.request("duplicate reservation",f"/files/{first}/prepare-download","POST",b"{}", "application/json",expected=(202,))
    print("PASS per-owner prepared temporary-byte budget prevents second reservation; duplicate is idempotent", flush=True)

    # A finite authenticated rate-limit probe against the private Octane only.
    # HEAD avoids payload reads, and the same user makes at most 32 requests.
    before = len([e for e in events() if e["event"] == "started"])
    denied = 0
    for _ in range(32):
        status, headers, body = complete("second","normal",method="HEAD",via_web=True)
        require(status in (200, 429) and not body, "Unexpected rate-limit response")
        if status == 429:
            denied += 1
            require(int(headers.get("retry-after","0")) > 0, "Missing rate-limit retry hint")
    require(denied >= 2, "Authenticated route rate limit not enforced")
    require(len([e for e in events() if e["event"] == "started"]) == before, "HEAD pressure initiated remote reads")
    print(f"PASS bounded authenticated HEAD rate limit ({denied}/32 refused, zero payload reads)", flush=True)


