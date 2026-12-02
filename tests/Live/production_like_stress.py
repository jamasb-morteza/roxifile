"""Bounded local HTTP/Redis stress scenario; no real Telegram traffic."""
from concurrent.futures import ThreadPoolExecutor
from collections import defaultdict
import hashlib
import base64
import http.cookiejar
import json
import math
import os
from pathlib import Path
import secrets
import signal
import subprocess
import threading
import time
import urllib.error
import urllib.parse
import urllib.request

SIZE = 131072
USERS = 8
POOL = 16


def check(condition, message):
    if not condition:
        raise RuntimeError(message)


def parallel(fn, values):
    with ThreadPoolExecutor(max_workers=POOL) as pool:
        return list(pool.map(fn, values))


class HttpMetrics:
    def __init__(self):
        self.rows = defaultdict(list)
        self.lock = threading.Lock()

    def record(self, label, status, elapsed):
        with self.lock:
            self.rows[label].append((status, elapsed * 1000))

    def summary(self):
        result = {}
        for label, rows in sorted(self.rows.items()):
            times = sorted(ms for _, ms in rows)
            result[label] = {"requests": len(rows),
                             "p50_ms": round(times[math.ceil(len(times)*.5)-1], 1),
                             "p95_ms": round(times[math.ceil(len(times)*.95)-1], 1),
                             "max_ms": round(times[-1], 1),
                             "statuses": {str(status): sum(s == status for s, _ in rows)
                                          for status in sorted({s for s, _ in rows})}}
        return result


class Client:
    def __init__(self, origin, identity, credentials, metrics):
        self.origin = origin
        self.identity = identity
        self.metrics = metrics
        jar = http.cookiejar.CookieJar()
        auth = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPCookieProcessor(jar))
        with auth.open(origin + "/login", timeout=15) as response:
            check(response.status == 200, "Login page rejected")
        csrf = lambda: urllib.parse.unquote(next(c.value for c in jar if c.name == "XSRF-TOKEN"))
        for path, data in [("/login", credentials), ("/user/confirm-password", {"password": credentials["password"]})]:
            req = urllib.request.Request(origin + path, data=json.dumps(data).encode(), headers={
                "Accept": "application/json", "Content-Type": "application/json", "X-XSRF-TOKEN": csrf()})
            with auth.open(req, timeout=15) as response:
                check(response.status in (200, 201, 204), "Authentication rejected")
        self.headers = {"Accept": "application/json", "Cookie": "; ".join(c.name+"="+c.value for c in jar),
                        "X-XSRF-TOKEN": csrf()}

    def request(self, label, path, method="GET", data=None, content_type=None, expected=(200,)):
        headers = dict(self.headers)
        if content_type:
            headers["Content-Type"] = content_type
        req = urllib.request.Request(self.origin + path, data=data, headers=headers, method=method)
        before = time.monotonic()
        opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
        try:
            response = opener.open(req, timeout=30)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            status = response.status
            body = response.read(2*1024*1024+1)
        self.metrics.record(label, status, time.monotonic()-before)
        check(status in expected, f"{label} unexpected HTTP {status}: {body[:200]!r}")
        return status, body

    def upload(self, name, data, metadata):
        boundary = secrets.token_hex(16)
        fields = {"connection_id": self.identity["connectionId"], "encrypted": "1",
                  **{f"protected_metadata[{key}]": value for key,value in metadata.items()}}
        body = b"".join(
            f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode()
            for key,value in fields.items()
        )
        body += (f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="{name}"\r\n'
                 'Content-Type: application/octet-stream\r\n\r\n').encode()+data+f'\r\n--{boundary}--\r\n'.encode()
        status, response = self.request("upload", "/files/upload", "POST", body,
                                        "multipart/form-data; boundary="+boundary, expected=(202,422))
        return json.loads(response) if status == 202 else None

    def operations(self, ids):
        query = urllib.parse.urlencode([("ids[]", i) for i in ids])
        _, body = self.request("status", "/file-operations?"+query)
        return {op["operation_id"]: op for op in json.loads(body)["operations"]}


class Sampler:
    """Linux process-tree RSS/CPU sample; shared RSS pages may be counted twice."""
    def __init__(self, processes, root, env):
        self.processes, self.root, self.env = processes, root, env
        self.stop = threading.Event()
        self.previous = {}
        self.peak = defaultdict(lambda: {"rss_mib": 0.0, "cpu_pct": 0.0})
        self.queue = {"ready": 0, "reserved": 0, "delayed": 0}
        self.thread = threading.Thread(target=self.loop, daemon=True)

    def sample(self):
        rows = {}
        for entry in Path("/proc").iterdir():
            if not entry.name.isdigit():
                continue
            try:
                fields = (entry/"stat").read_text().rsplit(")",1)[1].split()
                rows[int(entry.name)] = (int(fields[1]), int(fields[11])+int(fields[12]), int(fields[21]))
            except (OSError, ValueError, IndexError):
                continue
        groups = defaultdict(list)
        for name, proc in list(self.processes):
            if proc.poll() is None:
                groups[name].append(proc.pid)
        try:
            groups["postgres"].append(int((self.root/"pg-data/postmaster.pid").read_text().splitlines()[0]))
        except (OSError, ValueError, IndexError):
            pass
        now = time.monotonic()
        ticks = os.sysconf("SC_CLK_TCK")
        for name, roots in groups.items():
            pids = set(roots)
            while True:
                children = {pid for pid,(ppid,_,_) in rows.items() if ppid in pids}
                if children <= pids:
                    break
                pids |= children
            sample = {pid: rows[pid][1] for pid in pids if pid in rows}
            rss = sum(rows[pid][2] for pid in sample)*os.sysconf("SC_PAGE_SIZE")/2**20
            self.peak[name]["rss_mib"] = max(self.peak[name]["rss_mib"],rss)
            if name in self.previous:
                old_time, old = self.previous[name]
                cpu = sum(max(0, v-old[pid]) for pid,v in sample.items() if pid in old)/ticks/(now-old_time)*100
                self.peak[name]["cpu_pct"] = max(self.peak[name]["cpu_pct"],cpu)
            self.previous[name] = (now,sample)
        for kind, command, suffix in [("ready","LLEN",""),("reserved","ZCARD",":reserved"),("delayed","ZCARD",":delayed")]:
            try:
                value = subprocess.check_output(["redis-cli","-s",str(self.root/"redis.sock"),command,
                                                self.env["REDIS_PREFIX"]+"queues:telegram"+suffix],env=self.env,timeout=2,text=True)
                self.queue[kind] = max(self.queue[kind],int(value))
            except (OSError, ValueError, subprocess.SubprocessError):
                pass

    def loop(self):
        while not self.stop.is_set():
            self.sample()
            self.stop.wait(.5)

    def summary(self):
        self.stop.set()
        self.thread.join(timeout=5)
        return {"servicePeaks": {k:{m:round(v,1) for m,v in metrics.items()} for k,metrics in self.peak.items()},
                "queuePeaks": self.queue}


def run_stress(root, origin, config, worker, start, wait_for, run, processes, env, outage=None):
    metrics = HttpMetrics()
    clients = [Client(origin, identity, credential, metrics) for identity, credential in
               zip(config["identities"],config["credentials"])]
    check(len(clients) == USERS,"Wrong QA user count")
    def spec(user,kind):
        return user,kind+"-"+secrets.token_hex(16)
    crash_task=spec(0,"crash")
    tasks=[spec(u,"retry" if i==0 else "normal") for u in range(7) for i in range(5)]
    tasks += [spec(7,"normal") for _ in range(8)]
    tasks += [spec(1,"uncertain")]
    def crypto(mode,data):
        return json.loads(subprocess.check_output(
            ["node","tests/Live/production-like-stress-crypto.mjs",mode],
            cwd=root,env=env,input=json.dumps(data).encode(),timeout=60))
    material=crypto("generate",{"identities":config["identities"],"tasks":[crash_task]+tasks})
    fixtures={file["name"]:file for file in material["files"]}
    def configure(index):
        client=clients[index]
        body=json.dumps({"scope":"contents_and_metadata","envelope":material["vaults"][index]["envelope"]}).encode()
        _,reply=client.request("encryption-setup",f'/telegram/connections/{client.identity["connectionId"]}/encryption',
                               "POST",body,"application/json")
        check(json.loads(reply)["encryption_mode"]=="contents_and_metadata","Vault setup failed")
    parallel(configure,range(USERS))
    print("Eight independent vaults configured via real HTTP; 45 AES-GCM fixtures generated",flush=True)
    sampler = Sampler(processes, root, env)
    sampler.thread.start()
    began = time.monotonic()
    def sql(query):
        return subprocess.check_output(["psql","-X","-h",str(root/"pg-socket"),"-p","55432","-U","roxi_test",
                                        "-d","roxi_e2e","-At","-v","ON_ERROR_STOP=1","-c",query],env=env,text=True).strip()
    def upload(task):
        user,name = task
        item=fixtures[name]
        data=base64.b64decode(item["bytes"],validate=True)
        result = clients[user].upload(name,data,item["metadata"])
        return (user,name,hashlib.sha256(data).hexdigest(),result)
    def wait_operations(records, statuses, timeout=150):
        deadline = time.monotonic()+timeout
        grouped = defaultdict(list)
        for user,_,_,result in records:
            grouped[user].append(result["operation_id"])
        while time.monotonic()<deadline:
            replies = parallel(lambda item: clients[item[0]].operations(item[1]),list(grouped.items()))
            ops = {key:value for reply in replies for key,value in reply.items()}
            check(len(ops)==sum(map(len,grouped.values())),"Lost operation/ownership")
            bad = [op for op in ops.values() if op["status"] in ("failed","cancelled","needs_review") and op["status"] not in statuses]
            check(not bad,"Unexpected terminal operation: "+str(bad[:2]))
            if all(op["status"] in statuses for op in ops.values()):
                return ops
            time.sleep(.5)
        raise RuntimeError("Operation polling timed out")
    try:
        if outage:
            from production_like_resilience import before_crash
            before_crash(root, env, clients, config, run, sql, fixtures, tasks[0])
        # Kill only the dedicated synthetic worker while an upload is leased.
        crash = upload(crash_task)
        check(crash[3] is not None,"Crash fixture rejected")
        wait_for(lambda:(root/"crash-ready").exists(),worker,15,"Pre-publication crash checkpoint")
        op_id = int(crash[3]["operation_id"])
        before = json.loads(sql(f"select row_to_json(t) from (select status,attempts,lease_token,metadata->>'random_id' as random_id,metadata->>'send_started_at' as send_started,reserved_temp_bytes from file_operations where id={op_id}) t"))
        check(before["status"]=="uploading" and before["attempts"]==1 and before["lease_token"] and before["send_started"] is None and before["reserved_temp_bytes"]==SIZE,"Crash checkpoint not safe")
        if outage:
            os.killpg(outage[0].pid, signal.SIGKILL)
        os.killpg(worker.pid,signal.SIGKILL)
        worker.wait(timeout=10)
        check(worker.returncode == -signal.SIGKILL,"Worker not killed")
        killed_at = time.monotonic()
        (root/"crash-observed").touch()
        print("Dedicated worker killed before publication; retained source and lease verified",flush=True)
        run(["php","artisan","telegram:recover-operations","--no-interaction"])
        check(sql(f"select status from file_operations where id={op_id}")=="uploading","Recovery bypassed a fresh lease")
        if outage:
            from production_like_resilience import restart_services
            clients[:] = restart_services(root, env, origin, config, metrics, outage, start, wait_for, run, sql, op_id)
        # Submit all remaining uploads while worker is down. Last user has a
        # six-file storage quota and eight racing reservations.
        submitted = parallel(upload,tasks)
        accepted = [item for item in submitted if item[3] is not None]
        rejected = [item for item in submitted if item[3] is None]
        check(len(rejected)==2 and all(item[0]==7 for item in rejected),"Concurrent storage quota not enforced")
        check(len(accepted)==42,"Wrong number of accepted uploads")
        print("HTTP upload race: 43 accepted including crash, 2 quota denials; queued while worker offline",flush=True)
        # Real Redis WorkerLock expires after 30 seconds; Redis reserved job
        # redelivery is 45 seconds in this test, so no artificial DB aging.
        while time.monotonic()-killed_at<31:
            time.sleep(.5)
        if outage:
            # Redis had no persistence. The original reservation disappeared.
            # Age the abandoned row only, after the actual lease has expired,
            # to exercise the production two-minute recovery cutoff without
            # making every QA run wait another 90 seconds.
            check(sql(f"select count(*) from file_operations where id={op_id} and lease_expires_at<=timezone('UTC',now())")=="1","Lease did not expire")
            sql(f"update file_operations set updated_at=timezone('UTC',now())-interval '3 minutes' where id={op_id}")
            run(["php","artisan","telegram:recover-operations","--no-interaction"])
            check(sql(f"select status from file_operations where id={op_id}")=="pending","Lost Redis job not reconstructed")
            print("Lost Redis reservation reconstructed from PostgreSQL; original random_id retained",flush=True)
        resumed = start("worker-resumed",["php","tests/Live/production-like-stress-worker.php","--resume"])
        wait_for(lambda:(root/"worker-resumed").exists(),resumed,15,"Restarted worker")
        records = [crash]+accepted
        ops = wait_operations(records,{"completed","needs_review"})
        uncertain = next(item for item in records if item[1].startswith("uncertain-"))
        uncertain_id = uncertain[3]["operation_id"]
        check(ops[uncertain_id]["status"]=="needs_review" and ops[uncertain_id]["attempts"]==1,"Uncertain send was retried")
        completed = [item for item in records if item != uncertain]
        check(all(ops[item[3]["operation_id"]]["status"]=="completed" for item in completed),"Upload failed")
        check(ops[op_id]["attempts"]==2,"Crashed operation was not recovered exactly once")
        after_random = sql(f"select metadata->>'random_id' from file_operations where id={op_id}")
        check(before["random_id"]==after_random,"Recovery changed random_id")
        for user,name,_,result in completed:
            expected=2 if name.startswith(("retry-","crash-")) else 1
            check(ops[result["operation_id"]]["attempts"]==expected,"Unexpected upload attempt count")
        for action in ("retry","cancel"):
            clients[uncertain[0]].request("uncertain-"+action,f"/file-operations/{uncertain_id}/{action}","POST",expected=(422,))
        print("Upload queue recovered; all 42 known publications complete; ambiguous send held for review",flush=True)
        # Simultaneous prepare calls for each file must return one operation ID.
        def prepare(item):
            user,_,_,result=item
            _,body=clients[user].request("prepare",f'/files/{result["file_id"]}/prepare-download',"POST",expected=(202,))
            return json.loads(body)
        preparations=parallel(prepare,[item for item in completed for _ in range(3)])
        downloads=[]
        for i,item in enumerate(completed):
            group=preparations[i*3:i*3+3]
            check(len({row["operation_id"] for row in group})==1,"Duplicate prepared download operation")
            downloads.append((*item[:3],group[0]))
        dl_ops=wait_operations(downloads,{"completed"})
        for user,name,_,result in downloads:
            check(dl_ops[result["operation_id"]]["attempts"]==(2 if name.startswith("retry-") else 1),"Wrong download retry count")
        def verify(item):
            user,name,digest,result=item
            _,body=clients[user].request("download",f'/files/{result["file_id"]}/download?operation_id={result["operation_id"]}')
            check(hashlib.sha256(body).hexdigest()==digest,"Download digest mismatch")
            other=clients[(user+1)%USERS]
            other.request("cross-user",f'/files/{result["file_id"]}/download?operation_id={result["operation_id"]}',expected=(403,404))
            check(not other.operations([result["operation_id"]]),"Cross-user operation exposed")
            return {"user":user,"bytes":base64.b64encode(body).decode(),"plaintextDigest":fixtures[name]["plaintextDigest"]}
        returned=parallel(verify,downloads)
        verified=crypto("verify",{"identities":config["identities"],"vaults":material["vaults"],"files":returned})
        check(verified["verified"]==42,"Plaintext authentication incomplete")
        check(sql("select count(*) from files where encryption_header is not null and mime_type='application/octet-stream' and metadata->'protected_metadata' is not null")=="43","Protected metadata missing")
        print("42 returned ciphertexts authenticated and decrypted using original client crypto",flush=True)
        print("126 concurrent prepare requests deduplicated to 42 operations; all download digests matched",flush=True)
        # Exercise the actual expiry sweeper on isolated prepared downloads;
        # intentionally age only the cache expiry field, not transfer leases.
        sql("update file_operations set metadata=jsonb_set(metadata::jsonb,'{expires_at}',to_jsonb('2000-01-01T00:00:00Z'::text)) where operation='download' and status='completed'")
        run(["php","artisan","telegram:cleanup-uploads","--no-interaction"])
        check(sql("select count(*) from file_operations where lease_token is not null")=="0","Leases not released")
        check(sql("select coalesce(sum(reserved_temp_bytes),0) from file_operations")==str(SIZE),"Reservation leak or uncertain source lost")
        check(len(list((root/"storage/app/private/telegram-upload").iterdir()))==1,"Unexpected staged sources")
        check(not list((root/"storage/app/private/telegram-download").iterdir()),"Download cache not cleaned")
        check(sql("select count(*) from files where status='uploaded'")=="42","Unexpected stored file count")
        check(sql("select count(*) from file_operations")=="85","Unexpected operation count")
        check(sql("select count(*) from file_operations where status='needs_review'")=="1","Ambiguous outcome lost")
        (root/"stop").touch()
        check(resumed.wait(timeout=45)==0,"Resumed worker failed")
        summary=json.loads((root/"stress-summary.json").read_text())
        check(summary["peakConcurrentPayloads"]==4,"Did not exercise four concurrent slots")
        check(len(summary["publications"])==43 and sum(summary["publications"].values())==43,"Synthetic publications missing or duplicated")
        check(summary["duplicateDeliveries"]>0,"Duplicate jobs not delivered")
        check(len(summary["uploads"])==43 and len(summary["downloads"])==42,"Transport attempts missing")
        result={"resilience":bool(outage),"users":USERS,"acceptedUploads":43,"quotaDenied":2,"completedUploads":42,"completedDownloads":42,
                "needsReview":1,"authenticatedDecryptions":42,"prepareRequests":126,"duplicateDeliveries":summary["duplicateDeliveries"],
                "peakConcurrentPayloads":summary["peakConcurrentPayloads"],"syntheticPublications":43,
                "seconds":round(time.monotonic()-began,2),"http":metrics.summary(),**sampler.summary()}
        print("STRESS RESULT "+json.dumps(result,sort_keys=True),flush=True)
        return resumed
    finally:
        sampler.summary()
