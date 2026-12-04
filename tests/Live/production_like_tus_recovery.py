"""Private PG/Redis/HTTP worker crashes with explicit synthetic or dedicated live RPC fixtures."""
import base64
import concurrent.futures
import subprocess
import hashlib
import json
import os
import signal
import time
from datetime import datetime
from pathlib import Path
import urllib.error
import urllib.request

from production_like_stress import Client, HttpMetrics, check

PART = 512 * 1024


def recover_tus(root, env, origin, run, start, wait_for, restart_web=None):
    live = env.get("ROXI_QA_TUS_LIVE_RECOVERY") == "1"
    live_publication = live and env.get("ROXI_QA_TUS_LIVE_PUBLICATION") == "1"
    dirty = live and env.get("ROXI_QA_TUS_DIRTY_RECOVERY") == "1"
    browser_music = env.get("ROXI_QA_TUS_BROWSER_MUSIC") == "1"
    browser = None
    music = live and env.get("ROXI_QA_TUS_CONCURRENT_MUSIC") == "1"
    automatic = dirty and env.get("ROXI_QA_TUS_AUTO_DIRTY_RECOVERY") == "1"
    parallel = live and env.get("ROXI_QA_TUS_PARALLEL_RECOVERY") == "1"
    adaptive = live and env.get("ROXI_QA_TUS_ADAPTIVE_RECOVERY") == "1"
    check(not adaptive or parallel, "Adaptive recovery requires the ledger fixture")
    check(not parallel or automatic, "Parallel recovery requires verified dirty handoff")
    stuck = parallel and env.get("ROXI_QA_TUS_STUCK_RECOVERY") == "1"
    check(env.get("ROXI_QA_TUS_RECOVERY") == "1"
          and env.get("ROXI_QA_TRANSPORT") == ("live" if live else "synthetic")
          and env.get("DB_HOST") == str(root/"pg-socket"), "Private synthetic recovery required")
    drain = env.get("ROXI_QA_TUS_DRAIN") == "1"
    check(not drain or (not live and env.get("ROXI_QA_TUS_CLEANUP") == "1"), "Isolated synthetic drain required")
    def admission(action="status"):
        result = run(["php","artisan","files:tus-admission",action,"--json","--no-interaction"],
                     capture_output=True,text=True,timeout=15)
        return json.loads(result.stdout)
    begin = time.monotonic()
    def invoke(cmd, data=None):
        result = run(cmd, input=json.dumps(data) if data is not None else None,
                     capture_output=True, text=True, timeout=180 if live else 30)
        try:
            if live and cmd[:2] == ["php", "tests/Live/production-like-tus-fixture.php"] and cmd[-1] in ("seed", "stop-dirty-daemon"):
                # MadelineProto shutdown emits IPC diagnostics to stdout before
                # the fixture's single terminal JSON record. Do not log credentials.
                lines = result.stdout.strip().splitlines()
                return json.loads(lines[-1]) if lines else json.loads("")
            return json.loads(result.stdout)
        except json.JSONDecodeError as error:
            # Keep raw output private: seed output may include disposable credentials.
            (root/"storage/logs/tus-fixture-error.log").write_text(result.stderr+"\n"+result.stdout)
            raise RuntimeError("Invalid fixture JSON; private diagnostics retained") from error

    accounts = invoke(["php","tests/Live/production-like-tus-fixture.php","seed"])
    handoff = env.get("ROXI_QA_TUS_PROXY_HANDOFF") == "1"
    if handoff:
        relay = start("handoff-relays", ["python3", "tests/Live/qa-proxy-handoff-relay.py"])
        wait_for(lambda: (root/"handoff-relays.json").is_file(), relay, 10, "Private proxy relays")

    owner, foreign = [Client(origin,row["identity"],row["credentials"],HttpMetrics()) for row in accounts]
    context = accounts[0]["identity"]
    material = invoke(["node","tests/Live/production-like-tus-crypto.mjs","generate"],{"context":context})
    ciphertext = base64.b64decode(material["bytes"], validate=True)
    check(PART*2 < len(ciphertext) < PART*3, "Expected exactly three source parts")
    (root/"remote-parts").mkdir(mode=0o700)

    def req(client, method, path, body=None, headers=None, csrf=True):
        h = {**client.headers,"Tus-Resumable":"1.0.0",**(headers or {})}
        if not csrf:
            h.pop("X-XSRF-TOKEN", None)
        request = urllib.request.Request(origin+path,data=body,headers=h,method=method)
        opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
        try:
            response = opener.open(request,timeout=10)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            response.read(4096)
            return response.status,{k.lower():v for k,v in response.headers.items()}

    def patch(path, offset, data):
        return req(owner,"PATCH",path,data,{"Content-Type":"application/offset+octet-stream",
            "Upload-Offset":str(offset),"Upload-Checksum":"sha256 "+base64.b64encode(hashlib.sha256(data).digest()).decode()})

    def inspect():
        rows = invoke(["php","tests/Live/production-like-tus-fixture.php","inspect"])
        check(len(rows)==1,"Expected one reservation")
        return rows[0]

    def head():
        # Respect the application throttle, including shared authenticated limits.
        deadline = time.monotonic() + 90
        while True:
            status, headers = req(owner,"HEAD",path)
            if status != 429:
                break
            delay = max(1, int(headers.get("retry-after", "60")))
            check(time.monotonic() + delay <= deadline, "HEAD rate-limit retry budget exhausted")
            time.sleep(delay)
        check(status==204,f"HEAD rejected: {status}")
        return int(headers["upload-offset"]),int(headers["roxi-telegram-offset"]),headers["roxi-telegram-state"]

    registration = json.dumps(material["registration"]).encode()
    json_header = {"Content-Type":"application/json"}
    if not live:
        check(req(owner,"POST","/files/tus/register",registration,json_header,csrf=False)[0]==419,
              "Protected registration bypassed CSRF")
        check(req(owner,"POST","/files/tus/register",registration,{**json_header,"Tus-Resumable":"0.2.0"})[0]==412,
              "Unsupported protected registration protocol accepted")
        check(req(owner,"POST","/files/tus/register",registration,{**json_header,"Content-Encoding":"gzip"})[0]==400,
              "Encoded protected registration accepted")
        check(req(foreign,"POST","/files/tus/register",registration,json_header)[0]==404,
              "Foreign protected registration accepted")
    status,headers = req(owner,"POST","/files/tus/register",registration,json_header)
    check(status==201,"Protected registration failed")
    path=headers["location"]
    check(path.startswith("/files/tus/"),"Unexpected upload location")
    if not live:
        _, foreign_scope = foreign.request("scope", "/offline/scope")
        scope = {"X-Roxifile-Offline-Scope":json.loads(foreign_scope)["account"]}
        patch_headers = {"Content-Type":"application/offset+octet-stream","Upload-Offset":"0"}
        for method, target, body, extra in [
            ("GET","/files/tus",None,{}), ("HEAD",path,None,{}),
            ("POST","/files/tus/register",registration,json_header),
            ("PATCH",path,ciphertext[:64],patch_headers),
            ("POST",path+"/retry",b"",{}), ("DELETE",path,None,{})
        ]:
            status, response_headers = req(owner,method,target,body,{**scope,**extra})
            check(status==409 and "no-store" in response_headers.get("cache-control",""), "Stale account scope accepted")
        for method,target,body,extra in [
            ("PATCH",path,ciphertext[:64],patch_headers),
            ("POST",path+"/retry",b"",{}), ("DELETE",path,None,{})
        ]:
            check(req(owner,method,target,body,extra,csrf=False)[0]==419,"TUS mutation bypassed CSRF")
            check(req(foreign,method,target,body,extra)[0]==404,"Cross-owner TUS mutation accepted")
        check(req(owner,"DELETE",path,b"unexpected")[0]==400,"Nonempty cancellation accepted")
        check(head()==(0,0,"waiting"),"Rejected request changed initial reservation")
        check(inspect()["offset"]==0,"Rejected requests mutated durable offset")
        print("Native TUS wire security: CSRF, owner isolation, stale browser scope, protocol and control body guards PASSED",flush=True)
    check(patch(path,0,ciphertext[:PART])[0]==204,"First PATCH failed")
    if drain:
        check(admission()["admission_paused"] is False, "Unexpected initial admission state")
        paused = admission("pause")
        check(paused["admission_paused"] and not paused["drained"] and paused["pending"]==paused["receiving"]==1,
              "Pause did not retain existing reservation")
        code, h = req(owner,"POST","/files/tus/register",registration,json_header)
        check(code==503 and h.get("roxi-tus-admission")=="paused","New protected reservation admitted during drain")
        plain_metadata = "connection_id "+base64.b64encode(str(foreign.identity["connectionId"]).encode()).decode()+",filename Zml4dHVyZS5iaW4="
        code, h = req(foreign,"POST","/files/tus",b"",{"Upload-Length":"8","Upload-Metadata":plain_metadata})
        check(code==503 and h.get("roxi-tus-admission")=="paused","New plaintext reservation admitted during drain")
        check(head()==(PART,0,"waiting") and admission()["pending"]==1,"Pause changed ingress checkpoint")
        print("TUS drain: CLI pause visible to running HTTP workers; existing partial reservation retained",flush=True)
        if restart_web is not None:
            restart_web()
            check(admission()["admission_paused"] and head()==(PART,0,"waiting"),"Paused admission or committed offset lost across web restart")
            code, h = req(owner,"POST","/files/tus/register",registration,json_header)
            check(code==503 and h.get("roxi-tus-admission")=="paused","Restarted cached web bypassed pause")
            check(admission()["pending"]==1,"Restarted worker created a reservation")
            print("TUS rollout: cached Octane restart preserves durable pause and exact committed offset",flush=True)
            _, scope_response = owner.request("scope", "/offline/scope")
            scope_value = json.loads(scope_response)["account"]
            marker = "roxi-qa-redaction-" + os.urandom(8).hex()
            check(req(owner,"HEAD",path,headers={"X-Roxifile-Offline-Scope":scope_value,"User-Agent":marker})[0]==204,
                  "Scoped probe rejected")
            log_file = root/"storage/logs/octane-resumed.log"
            def redacted_probe():
                text = log_file.read_text(errors="replace")
                for line in text.splitlines():
                    if marker not in line or '"handled request"' not in line:
                        continue
                    row = json.loads(line)
                    header_names = {k.lower() for k in row.get("request",{}).get("headers",{})}
                    check(row.get("request",{}).get("uri")=="REDACTED" and scope_value not in line
                          and not header_names.intersection({"x-roxifile-offline-scope","cookie","x-xsrf-token","authorization"}),
                          "Sensitive scope or credential leaked into access log")
                    return True
                return False
            wait_for(redacted_probe,None,10,"Redacted TUS access log")



    command=["php","tests/Live/production-like-tus-live-worker.php" if live else "tests/Live/production-like-tus-recovery-worker.php"]
    worker=start("tus-worker-initial",command)
    wait_for(lambda:(root/"initial-worker-ready").is_file(),worker,180 if live else 15,"Initial native worker")
    try:
        wait_for(lambda:head()==(PART,PART,"waiting"),worker,100 if live else 15,"First committed ACK")
        first=inspect()
        check(first["file_id"] and first["digests"]==[hashlib.sha256(ciphertext[:PART]).hexdigest()],"First ACK checkpoint differs")
        if handoff:
            (root/"cut-primary").touch()
            wait_for(lambda: (root/"primary-cut.json").is_file(), relay, 10, "Real primary TCP cut")
            (root/"open-primary-circuit").touch()
            wait_for(lambda: (root/"primary-circuit-open").is_file(), worker, 10, "Injected route fault evidence")
            check(patch(path,PART,ciphertext[PART:])[0]==204, "Remaining ingress failed")
            wait_for(lambda: inspect()["telegram_state"] in ("parts_ready","failed","needs_review"), worker, 120, "Handoff transfer terminal checkpoint")
            done=inspect()
            check(done["telegram_state"]=="parts_ready", "Handoff failed closed: "+str(done["error"]))
            check(done["generation"]==first["generation"]+1 and done["file_id"]!=first["file_id"]
                  and done["generation_reason"]=="route_changed" and done["offset"]==done["acked"]==len(ciphertext)
                  and done["source_digests"]==[hashlib.sha256(ciphertext[i:i+PART]).hexdigest() for i in range(0,len(ciphertext),PART)],
                  "Handoff generation or source checkpoint mismatch")
            check((root/"verified-handoff-stop").is_file() and (root/"verified-handoff-start").is_file(),
                  "Missing actual IPC handoff verification")
            (root/"verify-remote").touch()
            wait_for(lambda:(root/"verified-remote").is_file(),worker,120,"Remote document verified")
            check((root/"remote-result").read_bytes()==ciphertext,"Remote ciphertext mismatch")
            traffic=json.loads((root/"handoff-relay-traffic.json").read_text())
            check(traffic["fallback"]["up"]>0 and traffic["fallback"]["down"]>0,"No actual fallback traffic")
            print("Live handoff SHA256 verified; generation replay, old IPC shutdown and fallback traffic verified; circuit faults injected after real TCP cut.",flush=True)
            (root/"stop").touch()
            check(worker.wait(timeout=45)==0,"Handoff worker cleanup failed")
            return
        if music:
            (root/"start-music").touch()
            wait_for(lambda:(root/"music-active").is_file(),worker,240,"Live audio range started")
            (root/"check-music-defer").touch()
            wait_for(lambda:(root/"music-deferred").is_file(),worker,10,"Restart deferred during music")
        if browser_music:
            browser = start("browser-music", ["node", "--test", "tests/Live/production-like-tus-browser-music.mjs"])
            wait_for(lambda:(root/"browser-playing").is_file(),browser,180,"Chromium playing live audio")
        if parallel:
            (root/"parallel-window-held").touch()
        check(patch(path,PART,ciphertext[PART:2*PART])[0]==204,"Second PATCH failed")
        if parallel:
            check(patch(path,2*PART,ciphertext[2*PART:])[0]==204,"Final parallel ingress failed")
            (root/"parallel-window-ready").touch()

        if env.get("ROXI_QA_TUS_PUBLICATION") == "1":
            check(patch(path,2*PART,ciphertext[2*PART:])[0]==204,"Final ingress failed")
            def publication_barrier():
                check(not (root/"publication-journal-rejected").is_file(), "QA publication journal rejected the fixture before sendMedia")
                return (root/"remote-published-before-ack").is_file()
            wait_for(publication_barrier,worker,360 if live_publication else 15,"Remote message accepted before DB commit")
            check(worker.poll() is None,"Worker exited before publication crash")
            os.kill(worker.pid,signal.SIGKILL)
            check(worker.wait(timeout=5)==-signal.SIGKILL,"Expected real SIGKILL")
            crashed=inspect()
            check(crashed["send_started"] and crashed["random_id"] and (bool(crashed["document_id"]) if live_publication else crashed["document_id"]==741)
                  and crashed["telegram_state"]=="reconciling" and crashed["files"]==0 and crashed["operations"]==0,
                  "Publication checkpoint not durable before send")
            if live_publication:
                check(crashed["lease"] and crashed["lease_expires_at"]
                      and crashed["acked"]==crashed["offset"]==len(ciphertext)
                      and crashed["file_id"]==first["file_id"],
                      "Live publication crash lost lease or acknowledged source identity")
                lease_expiry = datetime.fromisoformat(crashed["lease_expires_at"]).timestamp()
                check(time.time()<lease_expiry,"Expected unexpired publication lease at crash")
                before_calls = (root/"publication-calls.jsonl").read_text().splitlines()
                check([json.loads(c)["method"] for c in before_calls]==["messages.uploadMedia","messages.sendMedia"],
                      "Unexpected RPCs before publication crash")
            check(req(owner,"DELETE",path)[0]==409,"Uncertain publication could be retired")
            if drain:
                snapshot = admission()
                check(snapshot["admission_paused"] and not snapshot["drained"] and snapshot["uncertain"]==1
                      and snapshot["active_leases"]==1,"Uncertain publication not counted as pending drain")

            if env.get("ROXI_QA_TUS_CLEANUP") == "1":
                run(["php","artisan","files:cleanup-resumable-uploads","--no-interaction"])
                check(inspect()["random_id"]==crashed["random_id"],"Cleanup removed uncertain send checkpoint")
                check((root/"storage/app/private/tus-spool"/crashed["id"]/"payload").read_bytes()==ciphertext,
                      "Cleanup removed uncertain source")

            check(req(foreign,"HEAD",path)[0]==404,"Cross-user read accepted")
            blocked=start("publication-worker-blocked",command+["--resume"])
            check(blocked.wait(timeout=5)==3,"Worker ownership not fenced")
            time.sleep(6)
            replacement=start("publication-worker-resumed",command+["--resume"])
            try:
                wait_for(lambda:(root/"recovery-worker-ready").is_file(),replacement,180 if live else 15,"Replacement worker")
                check(head()==(len(ciphertext),len(ciphertext),"reconciling"),"Unexpected early reconciliation")
                if live_publication:
                    early = inspect()
                    check(early["lease"]==crashed["lease"] and early["lease_expires_at"]==crashed["lease_expires_at"]
                          and early["random_id"]==crashed["random_id"] and early["files"]==0
                          and (root/"publication-calls.jsonl").read_text().splitlines()==before_calls,
                          "Replacement did not respect unexpired publication lease")
                def published():
                    time.sleep(5 if live_publication else 1)
                    return head()==(len(ciphertext),len(ciphertext),"published")
                wait_for(published,replacement,360 if live_publication else 55,"Publication reconciled")
                done=inspect()
                check(done["random_id"]==crashed["random_id"] and (bool(done["message_id"]) if live_publication else done["message_id"]==97)
                      and done["published_file"] and done["files"]==1 and done["operations"]==1,
                      "Publication registration is not exactly once")
                calls=[json.loads(line) for line in (root/"publication-calls.jsonl").read_text().splitlines()]
                if live_publication:
                    check([c["method"] for c in calls[:2]]==["messages.uploadMedia","messages.sendMedia"]
                          and len(calls)>=3 and all(c["method"] in ("messages.search","messages.getHistory","messages.getMessages") and c["pid"]==replacement.pid for c in calls[2:])
                          and calls[1]["pid"]==worker.pid and (root/"automatic-dirty-recovered").is_file()
                          and all(c["at"]>=lease_expiry for c in calls[2:]),
                          "Expected read-only reconciliation after dirty IPC recovery")
                else:
                    check([c["method"] for c in calls]==["messages.uploadMedia","messages.sendMedia","messages.search"]
                          and calls[1]["pid"]!=calls[2]["pid"],"Duplicate send or missing reconciliation")
                time.sleep(2)
                check(inspect()["files"]==1 and inspect()["operations"]==1,"Duplicate local registration")
                check(len((root/"publication-calls.jsonl").read_text().splitlines())==len(calls),"Unexpected additional RPC")
                spool=root/"storage/app/private/tus-spool"/done["id"]/"payload"
                check(spool.read_bytes()==ciphertext,"Publication source prematurely removed")
                if live_publication:
                    (root/"verify-publication").touch()
                    wait_for(lambda:(root/"verified-publication").is_file(),replacement,240,"Exact remote document verified and deleted")
                    check((root/"remote-result").read_bytes()==ciphertext,"Real remote ciphertext mismatch")
                    check(not (Path(env["ROXI_QA_SESSION_ROOT"])/"pending.json").exists(),"Remote cleanup journal retained")
                verified=invoke(["node","tests/Live/production-like-tus-crypto.mjs","verify"],{
                    "context":context,"envelope":material["envelope"],"password":material["password"],
                    "plaintextDigest":material["plaintextDigest"],"metadata":done["protected_metadata"],
                    "bytes":base64.b64encode(spool.read_bytes()).decode()})
                check(verified["verified"] is True,"Publication source authentication failed")
                if live_publication:
                    run(["php","artisan","files:cleanup-resumable-uploads","--no-interaction"])
                    check(head()==(len(ciphertext),len(ciphertext),"published") and not spool.parent.exists(),"Published spool cleanup failed")
                    check(req(owner,"DELETE",path)[0]==204,"Receipt termination failed")
                    check(invoke(["php","tests/Live/production-like-tus-fixture.php","inspect"])==[],"Receipt retained")
                if env.get("ROXI_QA_TUS_CLEANUP") == "1":
                    registration=json.dumps(material["registration"]).encode()
                    def register():
                        return req(owner,"POST","/files/tus/register",registration,{"Content-Type":"application/json"})
                    check(register()[0]==(503 if drain else 409),"Admission exceeded retained active/temp quota")
                    command_cleanup=["php","artisan","files:cleanup-resumable-uploads","--no-interaction"]
                    sentinel=root/"cleanup-sentinel"
                    sentinel.write_bytes(b"keep")
                    obstacle=spool.parent/("checkpoint-"+"a"*24)
                    obstacle.symlink_to(sentinel)
                    try:
                        run(command_cleanup,capture_output=True)
                        raise RuntimeError("Unsafe link was accepted")
                    except subprocess.CalledProcessError:
                        pass
                    check(inspect()["state"]=="received" and spool.read_bytes()==ciphertext
                          and sentinel.read_bytes()==b"keep","Unsafe cleanup changed reservation or source")
                    obstacle.unlink()
                    # Model interrupted disk retirement; the committed File
                    # remains authoritative and HEAD is still available.
                    spool.unlink()
                    check(head()==(len(ciphertext),len(ciphertext),"published"),"Receipt depended on removed payload")
                    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
                        results=list(pool.map(lambda _:run(command_cleanup,capture_output=True),range(2)))
                    check(all(r.returncode==0 for r in results),"Concurrent cleanup failed")
                    receipt=inspect()
                    check(receipt["state"]=="cleaned" and receipt["random_id"]==done["random_id"]
                          and receipt["published_file"]==done["published_file"] and receipt["files"]==1
                          and receipt["operations"]==1 and receipt["protected_metadata"] is None
                          and receipt["source_digests"] is None and not spool.parent.exists(),"Cleaned receipt mismatch")
                    status,headers=req(owner,"HEAD",path)
                    check(status==204 and headers.get("roxi-spool-released")=="1"
                          and headers.get("roxi-telegram-state")=="published","Released receipt unavailable")
                    check(req(foreign,"HEAD",path)[0]==404 and req(foreign,"DELETE",path)[0]==404,
                          "Foreign receipt access accepted")
                    check(patch(path,len(ciphertext),b"x")[0]==409,"Published receipt accepted another chunk")
                    stored=invoke(["php","tests/Live/production-like-tus-fixture.php","published-file"])
                    check(stored["uuid"]==done["id"] and stored["id"]==done["published_file"]
                          and stored["checksum"]==hashlib.sha256(ciphertext).hexdigest()
                          and stored["metadata"]==done["protected_metadata"] and stored["header"]==done["encryption_header"]
                          and stored["status"]=="uploaded" and stored["operation"]=="completed",
                          "Cleanup damaged registered file metadata")
                    if drain:
                        snapshot = admission()
                        check(snapshot["admission_paused"] and snapshot["drained"] and snapshot["receipts"]==1
                              and snapshot["pending"]==snapshot["uncertain"]==snapshot["active_leases"]==0,
                              "Drain failed or retained receipt counted as pending work")
                        check(register()[0]==503,"Cleaned receipt implicitly reopened admission")
                        opened = admission("resume")
                        check(not opened["admission_paused"] and not opened["drained"],"Explicit resume failed")
                        print("TUS drain: existing publication reconciled exactly once, cleanup completed with admission closed; explicit resume verified",flush=True)
                    code,headers=register()
                    check(code==201,"Cleaned receipt still consumes admission quota")
                    check(req(owner,"DELETE",headers["location"])[0]==204,"New empty reservation cleanup failed")
                    check(req(owner,"DELETE",path)[0]==204,"Receipt termination failed")
                    check(invoke(["php","tests/Live/production-like-tus-fixture.php","inspect"])==[],
                          "Receipt not removed")
                    check(invoke(["php","tests/Live/production-like-tus-fixture.php","published-file"])==stored,
                          "Receipt termination removed published file")
                    check(sentinel.read_bytes()==b"keep","Cleanup touched unrelated data")
                    print("Native tus cleanup: concurrent commands, interrupted retirement, retained publication, exact quota reuse and receipt authorization verified",flush=True)

                (root/"stop").touch()
                check(replacement.wait(timeout=15)==0,"Replacement failed to drain")
                print("Native tus publication recovery:",json.dumps({"seconds":round(time.monotonic()-begin,3),
                      "ciphertext_bytes":len(ciphertext),"calls":[c["method"] for c in calls],"worker_sigkill":True,
                      "remote_messages":1,"local_files":1,"local_operations":1,"stable_random_id":True,
                      "source_retained":True,"client_decrypt":True,"transport":"live" if live_publication else "synthetic","remote_cleanup":live_publication}),flush=True)
                return
            finally:
                (root/"stop").touch()
        if env.get("ROXI_QA_TUS_GENERATION") == "1":
            wait_for(lambda:(root/"remote-redirected").is_file(),worker,15,"Synthetic media redirect")
            def redirected():
                time.sleep(.5)
                return head()==(2*PART,PART,"retrying")
            wait_for(redirected,worker,4,"Retained old generation")
            before=inspect()
            check(before["generation"]==1 and before["file_id"]==first["file_id"]
                  and before["error"]=="route_redirected","Old checkpoint changed before reauthorization")
            check(patch(path,2*PART,ciphertext[2*PART:])[0]==204,"Final ingress failed")
            def generation_complete():
                time.sleep(.75)
                return head()==(len(ciphertext),len(ciphertext),"parts_ready")
            wait_for(generation_complete,worker,25,"New generation fully acknowledged")
            done=inspect()
            expected=[hashlib.sha256(ciphertext[i:i+PART]).hexdigest() for i in range(0,len(ciphertext),PART)]
            check(done["generation"]==2 and done["file_id"]!=first["file_id"] and done["dc"]==-2
                  and done["generation_reason"]=="route_redirected" and done["source_digests"]==expected
                  and done["digests"]==expected,"New generation checkpoint mismatch")
            status,headers=req(owner,"HEAD",path)
            check(status==204 and headers.get("roxi-telegram-generation")=="2"
                  and headers.get("upload-offset")==str(len(ciphertext)),"Generation progress contract failed")
            calls=[json.loads(line) for line in (root/"remote-calls.jsonl").read_text().splitlines()]
            check([c["part"] for c in calls]==[0,0,1,2] and [c["dc"] for c in calls]==[-4,-2,-2,-2],
                  "Old/new generation RPC sequence mismatch")
            check(calls[0]["id"]==first["file_id"] and all(c["id"]==done["file_id"] for c in calls[1:]),
                  "Remote generation mixed file IDs")
            reconstructed=b"".join((root/"remote-parts"/(done["file_id"]+"-"+str(i))).read_bytes() for i in range(3))
            check(reconstructed==ciphertext,"New generation source differs")
            verified=invoke(["node","tests/Live/production-like-tus-crypto.mjs","verify"],{
                "context":context,"envelope":material["envelope"],"password":material["password"],
                "plaintextDigest":material["plaintextDigest"],"metadata":done["protected_metadata"],
                "bytes":base64.b64encode(reconstructed).decode()})
            check(verified["verified"] is True,"New generation ciphertext authentication failed")
            check(req(foreign,"DELETE",path)[0]==404,"Cross-user cleanup accepted")
            check(req(owner,"DELETE",path)[0]==204,"Explicit cleanup failed")
            check(invoke(["php","tests/Live/production-like-tus-fixture.php","inspect"])==[],"Reservation not removed")
            (root/"stop").touch()
            check(worker.wait(timeout=15)==0,"Worker did not drain")
            print("Native tus generation recovery:",json.dumps({"seconds":round(time.monotonic()-begin,3),
                  "ciphertext_bytes":len(ciphertext),"generation":2,"accepted_parts":[c["part"] for c in calls],
                  "media_dcs":[c["dc"] for c in calls],"new_file_id":True,"sha256":True,"client_decrypt":True,
                  "cleanup":True,"transport":"synthetic"}),flush=True)
            return
        wait_for(lambda:(root/"remote-accepted-before-ack").is_file(),worker,100 if live else 15,"Remote accepted second part before local ACK")
        if music:
            check(not (root/"music-drained").exists(),"Audio drained before real part ACK")
            # The audio producer was active during part acceptance; crash
            # while the range remains open to exercise cross-process recovery.
            print("Real concurrent audio range and Telegram part ACK verified",flush=True)
        if stuck:
            # Prove the existing worker owns the real cache lock before its
            # controlled exit. The supervisor never signals this worker.
            before = inspect()
            blocked=start("tus-worker-blocked",command+["--resume"])
            check(blocked.wait(timeout=5)==3,"Worker lock allowed premature restart")
            check(worker.wait(timeout=140)==1 and (root/"controlled-recovery-exit").is_file(),
                  "Expected automatic recovery failure exit, not an external signal")
            print("Controlled stuck IPC exit verified (code 1, no SIGKILL)",flush=True)
        else:
            # Only the child spawned in this disposable root, never the main worker.
            check(worker.poll() is None,"Worker exited before crash injection")
            os.kill(worker.pid,signal.SIGKILL)
            check(worker.wait(timeout=5)==-signal.SIGKILL,"Expected real SIGKILL")
        if browser_music:
            (root/"browser-worker-crashed").touch()
            wait_for(lambda:(root/"browser-observed-crash").is_file(),browser,20,"Chromium crash observation")
        crashed=inspect()
        admission_evidence = json.loads((root/"adaptive-admission.json").read_text()) if adaptive else None
        single = adaptive and admission_evidence["admitted"] == 1
        if adaptive:
            check(admission_evidence["policy_version"]==3 and 1<=admission_evidence["admitted"]<=2
                  and (not music or admission_evidence["music_pressure"] and admission_evidence["admitted"]<=admission_evidence["cap"]),
                  "Adaptive admission proof invalid")
            print("Live adaptive admission:",json.dumps(admission_evidence),flush=True)
        if parallel:
            check(crashed["acked"]==PART and crashed["offset"]==len(ciphertext)
                  and crashed["telegram_state"]=="forwarding" and crashed["pending"] is None
                  and crashed["file_id"]==first["file_id"] and crashed["lease"] and crashed["attempts"]==1,
                  "Parallel crash checkpoint mismatch")
            expected = [{"part":1,"digest":hashlib.sha256(ciphertext[PART:2*PART]).hexdigest(),"acknowledged":False,"attempts":1}]
            if not single:
                expected.append({"part":2,"digest":hashlib.sha256(ciphertext[2*PART:]).hexdigest(),"acknowledged":True,"attempts":1})
            check(crashed["ledger"]==expected,"Adaptive/parallel durable ledger differs")
            print("Parallel crash checkpoint: part 1 uncertain; part 2 "+("not admitted" if single else "durably ACKed"),flush=True)
        else:
            check(crashed["acked"]==PART and crashed["offset"]==2*PART and crashed["telegram_state"]=="forwarding"
                  and crashed["pending"]==hashlib.sha256(ciphertext[PART:2*PART]).hexdigest()
                  and crashed["file_id"]==first["file_id"] and crashed["lease"] and crashed["attempts"]==1,
                  "Durable crash checkpoint mismatch")
        if stuck:
            check(crashed["lease"]==before["lease"] and crashed["lease_expires_at"]>before["lease_expires_at"],
                  "Controlled exit released or did not extend lease")
            check((root/"storage/app/private/tus-spool"/crashed["id"]/"payload").read_bytes()==ciphertext,
                  "Controlled exit lost source")
        else:
            # Worker lock is still held; no premature forced release.
            blocked=start("tus-worker-blocked",command+["--resume"])
            check(blocked.wait(timeout=5)==3,"Worker lock allowed premature restart")
        # Browser can finish ingress during outage, and cross-user requests remain denied.
        if not parallel:
            check(patch(path,2*PART,ciphertext[2*PART:])[0]==204,"Ingress failed while worker down")
        check(req(foreign,"HEAD",path)[0]==404,"Cross-user read accepted")
        check(req(foreign,"DELETE",path)[0]==404,"Cross-user retirement accepted")
        check(head()==(len(ciphertext),PART,"forwarding"),"Unexpected cursor during worker outage")
        calls_before=(root/"remote-calls.jsonl").read_text().splitlines()
        check(len(calls_before)==(3 if parallel and not single else 2),"Unexpected remote calls before restart")
        if parallel:
            accepted = {c["part"]:c for c in map(json.loads,calls_before)}
            check(set(accepted)==({0,1} if single else {0,1,2}),"Missing real ACK")
            overlap=None
            if not single:
                overlap=min(accepted[1]["accepted_ns"],accepted[2]["accepted_ns"])-max(accepted[1]["started_ns"],accepted[2]["started_ns"])
                check(overlap>0,"No actual overlap at the IPC call boundary")
                print("Real IPC call overlap ms:",round(overlap/1e6,3),flush=True)
            if music:
                baseline=json.loads((root/"music-range-baseline.json").read_text())
                mixed=json.loads((root/"music-range-mixed.json").read_text())
                check(baseline["pid"]==mixed["pid"]==worker.pid and baseline["sha256"]==mixed["sha256"]
                      and baseline["bytes"]==mixed["bytes"]==65536,"Concurrent audio integrity differs")
                # Actual overlap at local call boundary, not a held response
                # or a claim that physical packets moved simultaneously.
                indexes=[1] if single else [1,2]
                music_overlap=min([mixed["ended_ns"]]+[accepted[i]["accepted_ns"] for i in indexes])-max(
                    [mixed["started_ns"]]+[accepted[i]["started_ns"] for i in indexes])
                if not adaptive:
                    check(music_overlap>0,"Audio range did not overlap both IPC calls")
                print("Concurrent audio measured:",json.dumps({"baseline_ttfb_ms":baseline["ttfb_ms"],
                    "mixed_ttfb_ms":mixed["ttfb_ms"],"baseline_total_ms":baseline["total_ms"],
                    "mixed_total_ms":mixed["total_ms"],"ipc_overlap_ms":round(max(0,music_overlap)/1e6,3),
                    **({"triple_overlap_ms":round(music_overlap/1e6,3)} if not single else {}),
                    "bytes":mixed["bytes"],"caller_rss_bytes":mixed["caller_rss_bytes"]}),flush=True)
                if browser_music:
                    browser_metrics=json.loads((root/"browser-mixed-metrics.json").read_text())
                    check(browser_metrics["advanced_seconds"]>0.25,"Browser playback did not advance")
                    print("Browser mixed-window playback:",json.dumps(browser_metrics),flush=True)


        # Real cache TTL and real DB lease expire naturally. No timestamp edits.
        time.sleep(6)
        replacement=start("tus-worker-resumed",command+["--resume"])
        if stuck:
            print("Isolated supervisor started replacement after failure exit",flush=True)
        try:
            wait_for(lambda:(root/"recovery-worker-ready").is_file(),replacement,180 if live else 15,"Replacement worker")
            check(head()==(len(ciphertext),PART,"forwarding"),"Replacement did not respect live DB lease")
            check((root/"remote-calls.jsonl").read_text().splitlines()==calls_before,"Replay began before lease expiration")
            if dirty and not automatic:
                wait_for(lambda:(root/"dirty-worker-paused").is_file(),replacement,240,"Dirty session blocked by live vendor lock")
                deferred=inspect()
                check(deferred["telegram_state"]=="retrying" and deferred["error"]=="session_busy"
                      and deferred["attempts"]==crashed["attempts"] and deferred["acked"]==PART
                      and deferred["file_id"]==first["file_id"] and deferred["pending"]==crashed["pending"]
                      and deferred["lease"] is None, "Dirty session deferral consumed attempt or changed checkpoint")
                check((root/"remote-calls.jsonl").read_text().splitlines()==calls_before,
                      "Replacement sent a part while dirty daemon was active")
                # The paused worker owns Redis but has not acquired the session
                # or opened an IPC client. Only the verified QA operator stops it.
                check(invoke(["php","tests/Live/production-like-tus-fixture.php","stop-dirty-daemon"])=={"daemon_stopped":True},
                      "Dedicated IPC shutdown not proven")
                (root/"dirty-daemon-stopped").touch()
                print("Dirty handoff: no RPC replay before verified daemon shutdown; retry budget preserved",flush=True)
            def complete():
                # Stay comfortably below the real authenticated HEAD throttle.
                time.sleep(5 if live else 1)
                return head()==(len(ciphertext),len(ciphertext),"parts_ready")
            wait_for(complete,replacement,300 if live else 55,"Recovered acknowledged cursor")
            if automatic:
                check((root/"automatic-dirty-recovered").is_file() and not (root/"dirty-worker-paused").exists(), "Automatic shutdown not verified")
            done=inspect()
            digests=[hashlib.sha256(ciphertext[i:i+PART]).hexdigest() for i in range(0,len(ciphertext),PART)]
            check(done["file_id"]==first["file_id"] and done["digests"]==digests and done["pending"] is None
                  and done["lease"] is None and done["attempts"]==0 and done["checksum"]==hashlib.sha256(ciphertext).hexdigest(),
                  "Recovered durable checkpoint differs")
            calls=[json.loads(line) for line in (root/"remote-calls.jsonl").read_text().splitlines()]
            if parallel:
                replacement_calls=[c for c in calls if c["pid"]==replacement.pid]
                check(sorted(c["part"] for c in replacement_calls)==([1,2] if single else [1]),
                      "Replacement replayed a durable ACK or missed a needed part")
                check(len(calls)==4 and done["ledger"]==[],"Parallel ledger not folded after recovery")
                replay=next(c for c in replacement_calls if c["part"]==1)
                check(replay["digest"]==accepted[1]["digest"] and replay["pid"]!=accepted[1]["pid"],
                      "Parallel retry identity differs")
                if single:
                    check(next(c for c in replacement_calls if c["part"]==2)["digest"]==digests[2],"Previously unadmitted part differs")
            else:
                check([c["part"] for c in calls]==[0,1,1,2],"Committed part replayed or pending replay missing")
                check(calls[1]["digest"]==calls[2]["digest"] and calls[1]["pid"]!=calls[2]["pid"],"Replay not identical across processes")
            check(all(c["id"]==first["file_id"] for c in calls),"File generation changed")
            if live:
                (root/"verify-remote").touch()
                wait_for(lambda:(root/"verified-remote").is_file(),replacement,240,"Real Telegram media downloaded")
                if music:
                    check((root/"music-recovered").is_file(),"Recovered audio range missing")
                    if parallel:
                        recovered=json.loads((root/"music-range-recovered.json").read_text())
                        check(recovered["pid"]==replacement.pid and recovered["sha256"]==mixed["sha256"]
                              and recovered["bytes"]==65536,"Recovered measured range differs")
                        print("Recovered audio measured:",json.dumps({"ttfb_ms":recovered["ttfb_ms"],
                            "total_ms":recovered["total_ms"],"bytes":recovered["bytes"],
                            "caller_rss_bytes":recovered["caller_rss_bytes"]}),flush=True)

                if browser_music:
                    (root/"browser-recovery-ready").touch()
                    wait_for(lambda:(root/"browser-music-passed").is_file(),browser,120,"Chromium recovered playback")
                    check(browser.wait(timeout=20)==0,"Chromium test failed")
                    ranges=[json.loads(line) for line in (root/"browser-range.jsonl").read_text().splitlines()]
                    check(any(r["status"]==206 and r["pid"]==worker.pid for r in ranges) and any(r["status"]==206 and r["pid"]==replacement.pid for r in ranges),"Browser did not stream real ranges from both workers")
                    print("Browser media replay and seek verified on same page; screenshots captured",flush=True)
                reconstructed=(root/"remote-result").read_bytes()
                remote=done["digests"]
            else:
                remote=list((root/"remote-parts").iterdir())
                check(len(remote)==3,"Duplicate or missing remote parts")
                reconstructed=b"".join((root/"remote-parts"/(first["file_id"]+"-"+str(i))).read_bytes() for i in range(3))
            check(reconstructed==ciphertext,"Reconstructed ciphertext mismatch")
            spool=root/"storage/app/private/tus-spool"/done["id"]/"payload"
            check(spool.read_bytes()==ciphertext,"Source lost during recovery")
            verified=invoke(["node","tests/Live/production-like-tus-crypto.mjs","verify"],{
                "context":context,"envelope":material["envelope"],"password":material["password"],
                "plaintextDigest":material["plaintextDigest"],"metadata":done["protected_metadata"],
                "bytes":base64.b64encode(reconstructed).decode()})
            check(verified["verified"] is True,"Recovered ciphertext failed client authentication")
            check(req(owner,"DELETE",path)[0]==204 and not spool.exists(),"Explicit cleanup failed")
            check(invoke(["php","tests/Live/production-like-tus-fixture.php","inspect"])==[],"Reservation not removed")
            (root/"stop").touch()
            check(replacement.wait(timeout=15)==0,"Replacement failed to drain")
            print("Native tus crash recovery:",json.dumps({"seconds":round(time.monotonic()-begin,3),
                  "ciphertext_bytes":len(ciphertext),"remote_calls":[c["part"] for c in calls],
                  "unique_parts":len(remote),"worker_sigkill":not stuck,"controlled_recovery_exit":stuck,"supervisor_replacement":stuck,"cache_lock_fenced":True,
                  "db_lease_fenced":True,"new_worker":True,"sha256":True,"client_decrypt":True,
                  "cleanup":True,"transport":"live" if live else "synthetic",
                  "dirty_handoff":dirty,"operator_shutdown":dirty and not automatic,"automatic_shutdown":automatic,"concurrent_music":music,"parallel_recovery":parallel,"adaptive_recovery":adaptive,"admission":admission_evidence,"ipc_overlap_ms":round(overlap/1e6,3) if parallel and overlap is not None else None}),flush=True)
        finally:
            (root/"stop").touch()
    finally:
        if worker.poll() is None:
            (root/"stop").touch()
