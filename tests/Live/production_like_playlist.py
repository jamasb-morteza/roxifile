"""Bounded shared-playlist HTTP scenario using only the private QA origin and generated silence."""
import json
import re
import secrets
import struct
import time
import urllib.error
import urllib.parse
import urllib.request
import zlib
from concurrent.futures import ThreadPoolExecutor
from production_like_stress import Client, HttpMetrics, check

NAME = "roxifile-playlist-qa.wav"
WAV = b"RIFF" + struct.pack("<I", 8036) + b"WAVEfmt " + struct.pack("<IHHIIHH", 16, 1, 1, 8000, 8000, 1, 8) + b"data" + struct.pack("<I", 8000) + bytes([128]) * 8000

def run_playlist(origin, config, run_browser, root):
    check(re.fullmatch(r"http://127\.0\.0\.1:\d+", origin) is not None, "Private HTTP origin required")
    clients = {role: Client(origin, config["identities"][role], config["credentials"][role], HttpMetrics()) for role in ("sender", "recipient", "foreign")}
    owner, listener, foreign = (clients[r] for r in ("sender", "recipient", "foreign"))
    def call(client, path, method="GET", data=None, expected=200):
        _, body = client.request("playlist", path, method, None if data is None else json.dumps(data).encode(), "application/json", expected=(expected,))
        return json.loads(body) if body else None
    boundary = secrets.token_hex(16)
    def multipart(fields, filename, mime, data):
        return b"".join(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode() for key, value in fields.items()) + f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="{filename}"\r\nContent-Type: {mime}\r\n\r\n'.encode() + data + f'\r\n--{boundary}--\r\n'.encode()
    _, result = owner.request("audio fixture", "/files/upload", "POST", multipart({"connection_id": owner.identity["connectionId"]}, NAME, "audio/wav", WAV), "multipart/form-data; boundary="+boundary, expected=(202,))
    upload = json.loads(result)
    for _ in range(80):
        op = owner.operations([upload["operation_id"]])[upload["operation_id"]]
        if op["status"] == "completed":
            break
        check(op["status"] not in ("failed", "cancelled", "needs_review"), "Audio upload failed")
        time.sleep(.5)
    else:
        raise RuntimeError("Audio upload timed out")
    source = call(owner, "/media/playlists", "POST", {"name": "QA source", "file_ids": [upload["file_id"]]}, 201)["id"]
    settings = {"name":"QA playlist", "visibility":"private", "may_share":True}
    share = call(owner, "/shared-playlists", "POST", {"source_playlist_id":source, **settings}, 201)["playlist"]
    route = urllib.parse.urlsplit(share["url"]).path
    guest = "/p/"+route.rsplit("/", 1)[-1]
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
    with opener.open(urllib.request.Request(origin+route, headers=owner.headers)) as response:
        page = response.read().decode()
    props = json.loads(re.search(r'<script data-page="[^"]+" type="application/json">(.*?)</script>', page, re.S).group(1))["props"]
    entry = props["entries"][0]["id"]
    track = route+"/entries/"+str(entry)
    call(foreign, track+"/status", expected=404)
    call(listener, track+"/status", expected=404)
    call(owner, route+"/members", "POST", {"email": config["credentials"]["recipient"]["email"], "role":"listener"}, 204)
    call(listener, track+"/copy-permission", "PUT", {"allow_copy":True}, 403)
    state = call(listener, track+"/prepare", "POST", {}, 202)
    for _ in range(80):
        if state["ready"]:
            break
        check(state["status"] not in ("failed", "cancelled", "needs_review"), "Prepare failed")
        time.sleep(.5)
        state = call(listener, track+"/status")
    else:
        raise RuntimeError("Prepare timed out")
    def read_range(path, headers):
        with opener.open(urllib.request.Request(origin+path, headers={**headers, "Range":"bytes=0-43"})) as response:
            check(response.status==206 and response.headers["Content-Range"]=="bytes 0-43/8044" and response.read()==WAV[:44], "Range content mismatch")
    read_range(track+"/stream", listener.headers)
    call(owner, track+"/copy-permission", "PUT", {"allow_copy":True}, 204)
    call(owner, track+"/copy-permission", "PUT", {"allow_copy":False}, 204)
    call(owner, route+"/members", "POST", {"email":config["credentials"]["recipient"]["email"], "role":"collaborator"}, 204)
    call(listener, route, "PUT", {**settings,"visibility":"public"}, 403)
    call(owner, route+"/members/"+str(listener.identity["userId"]), "DELETE", expected=204)
    call(listener, track+"/status", expected=404)
    call(owner, route, "PUT", {**settings,"visibility":"unlisted","allow_guests":True})
    def png_chunk(kind, data):
        return struct.pack(">I", len(data))+kind+data+struct.pack(">I", zlib.crc32(kind+data))
    cover = b"\x89PNG\r\n\x1a\n"+png_chunk(b"IHDR", struct.pack(">IIBBBBB",900,600,8,2,0,0,0))
    cover += png_chunk(b"IDAT", zlib.compress((b"\x00"+bytes(900*3))*600))+png_chunk(b"IEND", b"")
    body = multipart({}, "qa-cover.png", "image/png", cover).replace(b'name="file";', b'name="cover";', 1)
    owner.request("cover", route+"/cover", "POST", body, "multipart/form-data; boundary="+boundary, expected=(204,))
    with opener.open(origin+guest) as response:
        html = response.read()
        check(response.status==200 and NAME.encode() in html and b'property="og:image"' in html, "Guest page missing audio or artwork")
        check(response.headers["Referrer-Policy"]=="no-referrer" and "no-store" in response.headers["Cache-Control"], "Guest response protections missing")
    with opener.open(origin+route+"/cover") as response:
        check(response.headers["Content-Type"]=="image/jpeg" and response.read().startswith(b"\xff\xd8"), "Guest artwork not re-encoded")
    stream=guest+"/entries/"+str(entry)+"/stream"
    read_range(stream, {})
    with opener.open(origin+stream) as response:
        check(response.status==200 and response.read()==WAV, "Complete guest stream content mismatch")
    with opener.open(urllib.request.Request(origin+stream, headers={"Range":"bytes=-32"})) as response:
        check(response.status==206 and response.headers["Content-Range"]=="bytes 8012-8043/8044" and response.read()==WAV[-32:], "Suffix range mismatch")
    def revoke_after_playback():
        for _ in range(600):
            if (root/"guest-player-ready").is_file():
                call(owner, route, "DELETE", expected=204)
                (root/"guest-player-revoked").touch()
                return
            time.sleep(.05)
        raise RuntimeError("Guest player did not reach playback checkpoint")
    with ThreadPoolExecutor(max_workers=1) as pool:
        revocation = pool.submit(revoke_after_playback)
        run_browser(["node", "tests/Live/production-like-guest-player.mjs", origin+guest], timeout=60)
        revocation.result()
    for path in (guest, stream, route+"/cover"):
        try:
            with opener.open(origin+path):
                raise RuntimeError("Revoked guest endpoint remained available")
        except urllib.error.HTTPError as error:
            check(error.code==404, "Unexpected revocation status")
    print("PASS real-service playlist HTTP: private listener, collaborator ceiling, consent, actual uploaded WAV, authenticated and guest range/full bytes, artwork and revocation", flush=True)

