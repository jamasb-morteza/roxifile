"""Private real PG/Redis/HTTP and real worker process crash; synthetic part RPC only."""
import base64
import hashlib
import json
import os
import signal
import time
import urllib.error
import urllib.request

from production_like_stress import Client, HttpMetrics, check

PART = 512 * 1024


def recover_tus(root, env, origin, run, start, wait_for):
    check(env.get("ROXI_QA_TUS_RECOVERY") == "1"
          and env.get("ROXI_QA_TRANSPORT") == "synthetic"
          and env.get("DB_HOST") == str(root/"pg-socket"), "Private synthetic recovery required")
    begin = time.monotonic()
    def invoke(cmd, data=None):
        result = run(cmd, input=json.dumps(data) if data is not None else None,
                     capture_output=True, text=True, timeout=30)
        return json.loads(result.stdout)

    accounts = invoke(["php","tests/Live/production-like-tus-fixture.php","seed"])
    owner, foreign = [Client(origin,row["identity"],row["credentials"],HttpMetrics()) for row in accounts]
    context = accounts[0]["identity"]
    material = invoke(["node","tests/Live/production-like-tus-crypto.mjs","generate"],{"context":context})
    ciphertext = base64.b64decode(material["bytes"], validate=True)
    check(PART*2 < len(ciphertext) < PART*3, "Expected exactly three source parts")
    (root/"remote-parts").mkdir(mode=0o700)

    def req(client, method, path, body=None, headers=None):
        h = {**client.headers,"Tus-Resumable":"1.0.0",**(headers or {})}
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
        status, headers = req(owner,"HEAD",path)
        check(status==204,f"HEAD rejected: {status}")
        return int(headers["upload-offset"]),int(headers["roxi-telegram-offset"]),headers["roxi-telegram-state"]

    status,headers = req(owner,"POST","/files/tus/register",json.dumps(material["registration"]).encode(),
                         {"Content-Type":"application/json"})
    check(status==201,"Protected registration failed")
    path=headers["location"]
    check(path.startswith("/files/tus/"),"Unexpected upload location")
    check(patch(path,0,ciphertext[:PART])[0]==204,"First PATCH failed")
    command=["php","tests/Live/production-like-tus-recovery-worker.php"]
    worker=start("tus-worker-initial",command)
    wait_for(lambda:(root/"initial-worker-ready").is_file(),worker,15,"Initial native worker")
    try:
        wait_for(lambda:head()==(PART,PART,"waiting"),worker,15,"First committed ACK")
        first=inspect()
        check(first["file_id"] and first["digests"]==[hashlib.sha256(ciphertext[:PART]).hexdigest()],"First ACK checkpoint differs")
        check(patch(path,PART,ciphertext[PART:2*PART])[0]==204,"Second PATCH failed")
        if env.get("ROXI_QA_TUS_PUBLICATION") == "1":
            check(patch(path,2*PART,ciphertext[2*PART:])[0]==204,"Final ingress failed")
            wait_for(lambda:(root/"remote-published-before-ack").is_file(),worker,15,"Remote message accepted before DB commit")
            check(worker.poll() is None,"Worker exited before publication crash")
            os.kill(worker.pid,signal.SIGKILL)
            check(worker.wait(timeout=5)==-signal.SIGKILL,"Expected real SIGKILL")
            crashed=inspect()
            check(crashed["send_started"] and crashed["random_id"] and crashed["document_id"]==741
                  and crashed["telegram_state"]=="reconciling" and crashed["files"]==0 and crashed["operations"]==0,
                  "Publication checkpoint not durable before send")
            check(req(owner,"DELETE",path)[0]==409,"Uncertain publication could be retired")
            check(req(foreign,"HEAD",path)[0]==404,"Cross-user read accepted")
            blocked=start("publication-worker-blocked",command+["--resume"])
            check(blocked.wait(timeout=5)==3,"Worker ownership not fenced")
            time.sleep(6)
            replacement=start("publication-worker-resumed",command+["--resume"])
            try:
                wait_for(lambda:(root/"recovery-worker-ready").is_file(),replacement,15,"Replacement worker")
                check(head()==(len(ciphertext),len(ciphertext),"reconciling"),"Unexpected early reconciliation")
                def published():
                    time.sleep(1)
                    return head()==(len(ciphertext),len(ciphertext),"published")
                wait_for(published,replacement,55,"Publication reconciled")
                done=inspect()
                check(done["random_id"]==crashed["random_id"] and done["message_id"]==97
                      and done["published_file"] and done["files"]==1 and done["operations"]==1,
                      "Publication registration is not exactly once")
                calls=[json.loads(line) for line in (root/"publication-calls.jsonl").read_text().splitlines()]
                check([c["method"] for c in calls]==["messages.uploadMedia","messages.sendMedia","messages.search"]
                      and calls[1]["pid"]!=calls[2]["pid"],"Duplicate send or missing reconciliation")
                time.sleep(2)
                check(inspect()["files"]==1 and inspect()["operations"]==1,"Duplicate local registration")
                check(len((root/"publication-calls.jsonl").read_text().splitlines())==3,"Unexpected additional RPC")
                spool=root/"storage/app/private/tus-spool"/done["id"]/"payload"
                check(spool.read_bytes()==ciphertext,"Publication source prematurely removed")
                verified=invoke(["node","tests/Live/production-like-tus-crypto.mjs","verify"],{
                    "context":context,"envelope":material["envelope"],"password":material["password"],
                    "plaintextDigest":material["plaintextDigest"],"metadata":done["protected_metadata"],
                    "bytes":base64.b64encode(spool.read_bytes()).decode()})
                check(verified["verified"] is True,"Publication source authentication failed")
                (root/"stop").touch()
                check(replacement.wait(timeout=15)==0,"Replacement failed to drain")
                print("Native tus publication recovery:",json.dumps({"seconds":round(time.monotonic()-begin,3),
                      "ciphertext_bytes":len(ciphertext),"calls":[c["method"] for c in calls],"worker_sigkill":True,
                      "remote_messages":1,"local_files":1,"local_operations":1,"stable_random_id":True,
                      "source_retained":True,"client_decrypt":True,"transport":"synthetic"}),flush=True)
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
        wait_for(lambda:(root/"remote-accepted-before-ack").is_file(),worker,15,"Remote accepted second part before local ACK")
        # Only the child spawned in this disposable root, never the main worker.
        check(worker.poll() is None,"Worker exited before crash injection")
        os.kill(worker.pid,signal.SIGKILL)
        check(worker.wait(timeout=5)==-signal.SIGKILL,"Expected real SIGKILL")
        crashed=inspect()
        check(crashed["acked"]==PART and crashed["offset"]==2*PART and crashed["telegram_state"]=="forwarding"
              and crashed["pending"]==hashlib.sha256(ciphertext[PART:2*PART]).hexdigest()
              and crashed["file_id"]==first["file_id"] and crashed["lease"] and crashed["attempts"]==1,
              "Durable crash checkpoint mismatch")
        # Worker lock is still held; no premature forced release.
        blocked=start("tus-worker-blocked",command+["--resume"])
        check(blocked.wait(timeout=5)==3,"Worker lock allowed premature restart")
        # Browser can finish ingress during outage, and cross-user requests remain denied.
        check(patch(path,2*PART,ciphertext[2*PART:])[0]==204,"Ingress failed while worker down")
        check(req(foreign,"HEAD",path)[0]==404,"Cross-user read accepted")
        check(req(foreign,"DELETE",path)[0]==404,"Cross-user retirement accepted")
        check(head()==(len(ciphertext),PART,"forwarding"),"Unexpected cursor during worker outage")
        calls_before=(root/"remote-calls.jsonl").read_text().splitlines()
        check(len(calls_before)==2,"Unexpected remote calls before restart")
        # Real cache TTL and real DB lease expire naturally. No timestamp edits.
        time.sleep(6)
        replacement=start("tus-worker-resumed",command+["--resume"])
        try:
            wait_for(lambda:(root/"recovery-worker-ready").is_file(),replacement,15,"Replacement worker")
            check(head()==(len(ciphertext),PART,"forwarding"),"Replacement did not respect live DB lease")
            check((root/"remote-calls.jsonl").read_text().splitlines()==calls_before,"Replay began before lease expiration")
            def complete():
                # Stay comfortably below the real authenticated HEAD throttle.
                time.sleep(1)
                return head()==(len(ciphertext),len(ciphertext),"parts_ready")
            wait_for(complete,replacement,55,"Recovered acknowledged cursor")
            done=inspect()
            digests=[hashlib.sha256(ciphertext[i:i+PART]).hexdigest() for i in range(0,len(ciphertext),PART)]
            check(done["file_id"]==first["file_id"] and done["digests"]==digests and done["pending"] is None
                  and done["lease"] is None and done["attempts"]==0 and done["checksum"]==hashlib.sha256(ciphertext).hexdigest(),
                  "Recovered durable checkpoint differs")
            calls=[json.loads(line) for line in (root/"remote-calls.jsonl").read_text().splitlines()]
            check([c["part"] for c in calls]==[0,1,1,2],"Committed part replayed or pending replay missing")
            check(all(c["id"]==first["file_id"] for c in calls),"File generation changed")
            check(calls[1]["digest"]==calls[2]["digest"] and calls[1]["pid"]!=calls[2]["pid"],"Replay not identical across processes")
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
                  "unique_parts":len(remote),"worker_sigkill":True,"cache_lock_fenced":True,
                  "db_lease_fenced":True,"new_worker":True,"sha256":True,"client_decrypt":True,
                  "cleanup":True,"transport":"synthetic"}),flush=True)
        finally:
            (root/"stop").touch()
    finally:
        if worker.poll() is None:
            (root/"stop").touch()
