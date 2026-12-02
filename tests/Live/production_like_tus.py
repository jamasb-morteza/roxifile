"""Opt-in native tus wire QA on the existing disposable real-service stack."""
import base64
import hashlib
import http.client
import time
import urllib.parse
import json
import secrets
import urllib.error
import urllib.request

from production_like_stress import Client, HttpMetrics, check


def run_tus(root, env, origin, run, restart_web):
    if (env.get("ROXI_QA_TUS") != "1" or env.get("ROXI_QA_TRANSPORT") != "synthetic"
            or env.get("DB_HOST") != str(root / "pg-socket")):
        raise RuntimeError("Private synthetic tus QA required")
    # The official client is installed only in the disposable QA directory.
    # No project manifest, lockfile, existing node_modules or lifecycle scripts.
    run(["npm", "install", "--prefix", str(root/"tus-client"), "--ignore-scripts",
         "--no-audit", "--no-fund", "--save-exact", "tus-js-client@4.3.1"], timeout=90)
    def invoke(command, data=None):
        result = run(command, input=json.dumps(data) if data is not None else None,
                     capture_output=True, text=True, timeout=60)
        return json.loads(result.stdout)

    accounts = invoke(["php", "tests/Live/production-like-tus-fixture.php", "seed"])
    metrics = HttpMetrics()
    owner, foreign = [Client(origin, row["identity"], row["credentials"], metrics) for row in accounts]
    context = accounts[0]["identity"]
    material = invoke(["node","tests/Live/production-like-tus-crypto.mjs","generate"], {"context":context})
    registration = material["registration"]
    ciphertext = base64.b64decode(material["bytes"], validate=True)
    check(len(registration["protected_metadata"]["ciphertext"]) > 30000, "Large metadata fixture required")

    marker = "roxi-qa-tus-" + secrets.token_hex(8)

    def req(client, method, path, body=None, headers=None, csrf=True):
        check(path.startswith("/files/tus"), "Unexpected test path")
        h = {**client.headers, "Tus-Resumable": "1.0.0", "User-Agent":marker}
        if not csrf:
            h.pop("X-XSRF-TOKEN", None)
        h.update(headers or {})
        request = urllib.request.Request(origin + path, data=body, headers=h, method=method)
        opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
        try:
            response = opener.open(request, timeout=20)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            response.read(4096)
            return response.status, {k.lower():v for k,v in response.headers.items()}

    def patch(client, path, offset, data, checksum=None):
        h = {"Content-Type":"application/offset+octet-stream","Upload-Offset":str(offset)}
        if checksum:
            h["Upload-Checksum"] = checksum
        return req(client,"PATCH",path,data,h)

    payload = json.dumps(registration).encode()
    json_header = {"Content-Type":"application/json"}
    check(req(owner,"POST","/files/tus/register",payload,json_header,csrf=False)[0] == 419, "CSRF rejection failed")
    check(req(foreign,"POST","/files/tus/register",payload,json_header)[0] == 404, "Foreign registration accepted")
    status,headers = req(owner,"OPTIONS","/files/tus")
    check(status == 204 and headers.get("tus-checksum-algorithm") == "sha1,sha256", "Checksum discovery failed")
    status,headers = req(owner,"POST","/files/tus/register",payload,json_header)
    check(status == 201 and headers.get("upload-offset") == "0", "Protected registration failed: "+str(status))
    path = headers["location"]
    check(path.startswith("/files/tus/"), "Unexpected Location")
    check("upload-metadata" not in req(owner,"HEAD",path)[1], "Metadata exposed in HEAD")
    check(req(foreign,"HEAD",path)[0] == 404, "Foreign HEAD accepted")
    wrong = "sha256 "+base64.b64encode(hashlib.sha256(b"wrong").digest()).decode()
    check(patch(owner,path,0,ciphertext[:64],wrong)[0] == 460, "Checksum mismatch accepted")
    check(req(owner,"HEAD",path)[1].get("upload-offset") == "0", "Rejected checksum advanced offset")

    def tus(client, mode):
        return invoke(["node","tests/Live/production-like-tus-client.mjs"], {
            "url":origin+path,"headers":client.headers,"mode":mode,"bytes":material["bytes"]})

    paused = tus(owner,"pause")
    check(paused["chunks"] == [{"size":524288,"accepted":524288}], "Client pause offset differs")
    check(req(owner,"HEAD",path)[1].get("upload-offset") == "524288", "Pause offset not committed")
    # Send only part of a declared PATCH body, then close the client socket.
    # Bounded localhost-only fixture; no production traffic.
    address = urllib.parse.urlsplit(origin)
    check(address.scheme == "http" and address.hostname == "127.0.0.1", "Private HTTP origin required")
    with_body = http.client.HTTPConnection(address.hostname, address.port, timeout=5)
    try:
        with_body.putrequest("PATCH", path)
        for key,value in {**owner.headers, "Tus-Resumable":"1.0.0", "Upload-Offset":"524288",
                          "Content-Type":"application/offset+octet-stream","Content-Length":"524288",
                          "Connection":"close"}.items():
            with_body.putheader(key,value)
        with_body.endheaders()
        with_body.send(ciphertext[524288:524288+65536])
    finally:
        with_body.close()
    time.sleep(0.5)
    check(req(owner,"HEAD",path)[1].get("upload-offset") == "524288", "Incomplete request committed partial body")
    restart_web()
    check(req(owner,"HEAD",path)[1].get("upload-offset") == "524288", "Offset lost across web restart")
    # New login, new client process, exact same retained ciphertext.
    resumed_owner = Client(origin,accounts[0]["identity"],accounts[0]["credentials"],metrics)
    resumed = tus(resumed_owner,"resume")
    check([r["offset"] for r in resumed["requests"] if r["method"] == "PATCH"] == ["524288","1048576"],
          "Client retransmitted committed bytes or wrong offset")
    check(req(owner,"HEAD",path)[1].get("upload-offset") == str(len(ciphertext)), "Incomplete resumed upload")
    rows = invoke(["php","tests/Live/production-like-tus-fixture.php","inspect"])
    check(len(rows) == 1 and rows[0]["state"] == "received" and rows[0]["checksum"] == registration["expected_sha256"], "DB integrity mismatch")
    check(rows[0]["protected_metadata"] == registration["protected_metadata"] and rows[0]["encryption_header"] == registration["encryption_header"], "Stored protected source descriptor differs")
    spool = root/"storage/app/private/tus-spool"/rows[0]["id"]/"payload"
    received = spool.read_bytes()
    check(received == ciphertext, "Spool ciphertext differs")
    verified = invoke(["node","tests/Live/production-like-tus-crypto.mjs","verify"], {
        "context":context,"envelope":material["envelope"],"password":material["password"],
        "plaintextDigest":material["plaintextDigest"],"metadata":rows[0]["protected_metadata"],
        "bytes":base64.b64encode(received).decode()})
    check(verified["verified"] is True, "Client decrypt failed")
    check(req(owner,"DELETE",path)[0] == 204 and not spool.exists(), "Termination failed")

    mib = 1024*1024
    meta = "connection_id "+base64.b64encode(str(foreign.identity["connectionId"]).encode()).decode()+",filename Zml4dHVyZS5iaW4="
    status,headers = req(foreign,"POST","/files/tus",b"",{"Upload-Length":str(4*mib+1),"Upload-Metadata":meta})
    check(status == 201, "Plain upload reservation failed")
    path = headers["location"]
    check(patch(foreign,path,0,b"x"*(4*mib+1))[0] == 413, "Oversized PATCH not rejected")
    check(req(foreign,"HEAD",path)[1].get("upload-offset") == "0", "Oversized PATCH mutated offset")
    check(patch(foreign,path,0,b"x"*(4*mib))[0] == 204, "4 MiB PATCH failed")
    check(patch(foreign,path,4*mib,b"z")[0] == 204, "Final byte failed")
    check(req(foreign,"DELETE",path)[0] == 204, "Plain termination failed")
    check(invoke(["php","tests/Live/production-like-tus-fixture.php","inspect"]) == [], "Reservations remain")
    # Verify the actual access-log records on both private web instances.
    records = []
    for logfile in ["octane.log", "octane-resumed.log"]:
        for line in (root/"storage/logs"/logfile).read_text(errors="replace").splitlines():
            if marker not in line or '"handled request"' not in line:
                continue
            row = json.loads(line)
            check(row.get("request", {}).get("uri") == "REDACTED", "Upload URI was logged")
            req_headers = {k.lower() for k in row.get("request", {}).get("headers", {})}
            resp_headers = {k.lower() for k in row.get("resp_headers", {})}
            check(not req_headers.intersection({"cookie","authorization","x-xsrf-token","x-csrf-token","upload-metadata","upload-checksum"}),
                  "Sensitive upload header was logged")
            check(not resp_headers.intersection({"location","set-cookie","upload-metadata"}), "Sensitive response header was logged")
            records.append(row.get("status"))
    check(201 in records and 204 in records, "Expected tus access records not observed")
    print("Native tus wire QA:",json.dumps({"client":"tus-js-client@4.3.1","protected_metadata_chars":len(registration["protected_metadata"]["ciphertext"]),
          "ciphertext_bytes":len(ciphertext),"pause":paused,"resume":resumed,"verified":verified,"oversize":413,"csrf":419,"foreign":404,"checksum_mismatch":460,"partial_body_bytes_sent":65536,"offset_after_disconnect_and_restart":524288,"redacted_access_records":len(records)}),flush=True)
