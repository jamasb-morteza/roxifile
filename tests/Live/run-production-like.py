#!/usr/bin/env python3
"""Real-service QA in a disposable copy. No main service is contacted or stopped."""
import argparse
import json
import os
from pathlib import Path
import secrets
import shutil
import signal
import socket
import subprocess
import sys
import time
import threading
import tempfile
import urllib.request

sys.dont_write_bytecode = True
parser = argparse.ArgumentParser()
parser.add_argument("--live", action="store_true")
parser.add_argument("--bridge-qa", action="store_true", help="Bounded isolated socket bridge and admission QA")
parser.add_argument("--interrupt-upload", action="store_true")
parser.add_argument("--stress", action="store_true")
parser.add_argument("--share-recovery", action="store_true", help="Inject one synthetic share download failure")
parser.add_argument("--share-qa", action="store_true", help="Isolated file and folder sharing browser acceptance")
parser.add_argument("--playlist-qa", action="store_true", help="Isolated shared playlist playback fixture")
parser.add_argument("--copy-qa", action="store_true", help="Isolated independent library copy browser fixture")
parser.add_argument("--copy-recovery", action="store_true", help="Inject one synthetic copy download failure")
parser.add_argument("--request-qa", action="store_true", help="Isolated real browser public file request candidate; optionally --live")
parser.add_argument("--request-recovery", action="store_true", help="Inject one pre-publication upload failure in the synthetic file request fixture")
parser.add_argument("--workspace-qa", action="store_true", help="Isolated real browser workspace release candidate; optionally --live")
parser.add_argument("--workspace-notifications", action="store_true", help="Isolated authenticated HTTP and real Reverb workspace notifications")
parser.add_argument("--tus-ingress", action="store_true")
parser.add_argument("--tus-recovery", action="store_true")
parser.add_argument("--tus-live-recovery", action="store_true")
parser.add_argument("--tus-proxy-handoff", action="store_true", help="Dedicated live Personal IPC route handoff after controlled primary cut")
parser.add_argument("--tus-live-publication", action="store_true")
parser.add_argument("--tus-parallel-recovery", action="store_true")
parser.add_argument("--tus-adaptive-recovery", action="store_true", help="Live V3 recovery with actual admitted-width checkpoint")
parser.add_argument("--tus-stuck-recovery", action="store_true")
parser.add_argument("--tus-dirty-recovery", action="store_true")
parser.add_argument("--tus-auto-dirty-recovery", action="store_true")
parser.add_argument("--tus-concurrent-music", action="store_true")
parser.add_argument("--tus-browser-music", action="store_true")
parser.add_argument("--tus-generation", action="store_true")
parser.add_argument("--tus-publication", action="store_true")
parser.add_argument("--tus-cleanup", action="store_true")
parser.add_argument("--tus-drain", action="store_true")
parser.add_argument("--tus-rollout", action="store_true", help="Cached-config service restart and drain rehearsal")
parser.add_argument("--resilience", action="store_true")
parser.add_argument("--grant-race", action="store_true")
parser.add_argument("--backup-recovery", action="store_true")
args = parser.parse_args()
if args.bridge_qa and any(value for name, value in vars(args).items() if name != "bridge_qa"):
    parser.error("Bridge QA is a standalone synthetic local fixture")
if args.share_recovery and (not args.share_qa or args.live):
    parser.error("Share recovery requires synthetic share QA")
if args.share_qa and any(value for name, value in vars(args).items() if name not in ("share_qa", "share_recovery", "live")):
    parser.error("Share QA accepts only optional --live or --share-recovery")
if args.playlist_qa and any(value for name, value in vars(args).items() if name not in ("playlist_qa", "live")):
    parser.error("Playlist QA accepts only optional --live")
if args.copy_recovery and (not args.copy_qa or args.live):
    parser.error("Copy recovery requires synthetic copy QA")
if args.copy_qa and any(value for name, value in vars(args).items() if name not in ("copy_qa", "copy_recovery", "live")):
    parser.error("Copy QA accepts only optional --live or --copy-recovery")
if args.request_recovery and (not args.request_qa or args.live):
    parser.error("Request recovery requires --request-qa with synthetic transport")
if args.request_qa and any(value for name, value in vars(args).items() if name not in ("request_qa", "request_recovery", "live")):
    parser.error("Request QA accepts only optional --live or --request-recovery")
if args.workspace_qa and any(value for name, value in vars(args).items() if name not in ("workspace_qa", "live")):
    parser.error("Workspace QA accepts only optional --live")
if args.workspace_notifications and any(value for name, value in vars(args).items() if name != "workspace_notifications"):
    parser.error("Workspace notifications is a standalone local fixture")
if args.tus_proxy_handoff:
    if any(value for name, value in vars(args).items() if name != "tus_proxy_handoff"):
        parser.error("Proxy handoff is a standalone dedicated live fixture")
    args.tus_live_recovery = True
if args.tus_adaptive_recovery:
    if args.tus_stuck_recovery or args.tus_live_publication or args.tus_publication or args.tus_cleanup or args.tus_drain or args.tus_rollout or args.tus_generation:
        parser.error("Adaptive recovery is a separate live part fixture")
    args.tus_parallel_recovery = True
if args.tus_rollout:
    args.tus_drain = True
if args.tus_drain:
    if any((args.live, args.tus_live_recovery, args.tus_live_publication, args.tus_parallel_recovery,
            args.tus_stuck_recovery, args.tus_dirty_recovery, args.tus_auto_dirty_recovery,
            args.tus_concurrent_music, args.tus_browser_music, args.tus_generation, args.tus_publication)):
        parser.error("Drain is a separate synthetic publication/cleanup fixture")
    args.tus_cleanup = True

if args.tus_stuck_recovery:
    if args.tus_concurrent_music or args.tus_browser_music or args.interrupt_upload:
        parser.error("Stuck reply recovery is a separate fixture")
    args.tus_parallel_recovery = True
if args.tus_parallel_recovery:
    if args.tus_generation or args.tus_publication or args.tus_cleanup or args.tus_live_publication:
        parser.error("Choose only the parallel part recovery fixture")
    args.tus_auto_dirty_recovery = True
if args.tus_live_publication:
    if args.tus_generation or args.tus_publication or args.tus_cleanup or args.tus_concurrent_music or args.tus_browser_music:
        parser.error("Choose only the live publication crash fixture")
    args.tus_auto_dirty_recovery = True
if args.tus_browser_music:
    args.tus_concurrent_music = True
if args.tus_concurrent_music:
    args.tus_auto_dirty_recovery = True
if args.tus_auto_dirty_recovery:
    args.tus_dirty_recovery = True
if args.tus_dirty_recovery:
    args.tus_live_recovery = True
if args.tus_live_recovery:
    if args.tus_generation or args.tus_publication or args.tus_cleanup:
        parser.error("Choose one recovery fixture")
    args.live = True
    args.tus_recovery = True
if args.tus_cleanup:
    args.tus_publication = True
if args.tus_generation or args.tus_publication:
    args.tus_recovery = True
if args.tus_generation and args.tus_publication:
    parser.error("Choose one tus recovery fixture")
if args.resilience:
    args.stress = True
if args.backup_recovery:
    args.grant_race = True
if (args.tus_recovery and (args.tus_ingress or (args.live and not args.tus_live_recovery) or args.stress or args.grant_race or args.interrupt_upload)) or (args.tus_ingress and (args.live or args.stress or args.grant_race or args.interrupt_upload)) or os.getuid() == 0 or (args.interrupt_upload and not args.live) or ((args.stress or args.grant_race) and args.live) or (args.stress and args.grant_race):
    parser.error("Unprivileged isolated launcher; interruption requires --live")
source = Path(__file__).resolve().parents[2]
os.umask(0o077)
primary_hash = ""
state = Path.home() / ".local/share/roxifile-sharing-qa"
if args.live:
    if not (state / "config.json").is_file() or (state / "pending.json").exists():
        raise SystemExit("Dedicated live QA account or cleanup required")
    primary_hash = subprocess.check_output(["php", "tests/Live/qa-primary-username-hash.php"], cwd=source, text=True).strip()

root = Path(subprocess.check_output(["mktemp", "-d", "/tmp/roxifile-sharing-qa.XXXXXXXX"], text=True).strip())
print("Private real-service QA root:", root, flush=True)
processes = []
success = False
pg_started = False
worker = None
base_env = {"PATH": os.environ["PATH"], "HOME": str(root/"home"), "TMPDIR": str(root/"tmp")}
env = dict(base_env)
def port():
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        return sock.getsockname()[1]
def run(cmd, **kwargs):
    return subprocess.run(cmd, cwd=root, env=env, check=True, **kwargs)
def start(name, cmd):
    log = (root/"storage/logs"/(name+".log")).open("wb")
    proc = subprocess.Popen(cmd, cwd=root, env=env, stdout=log, stderr=subprocess.STDOUT, start_new_session=True)
    log.close()
    processes.append((name, proc))
    return proc
def wait_for(predicate, proc, seconds, label):
    end = time.monotonic() + seconds
    while time.monotonic() < end:
        if proc and proc.poll() is not None:
            raise RuntimeError(label+" process exited: "+str(proc.returncode))
        if predicate():
            print(label+" ready", flush=True)
            return
        time.sleep(.25)
    raise RuntimeError(label+" readiness timeout")
def listening(p):
    try:
        with socket.create_connection(("127.0.0.1", p), timeout=.5):
            return True
    except OSError:
        return False

def replace(relative, old, new):
    file = root/relative
    s = file.read_text()
    if s.count(old) != 1:
        raise RuntimeError("Unexpected source: "+relative)
    file.write_text(s.replace(old, new))
try:
    for folder in ["app","config","routes","resources","lang","tests"]:
        shutil.copytree(source/folder, root/folder)
    for folder in ["bootstrap/cache","database","storage/app/private/telegram-download","storage/framework/cache","storage/framework/sessions","storage/framework/views","storage/logs","public","home","tmp","pg-socket"]:
        (root/folder).mkdir(parents=True, exist_ok=True)
    for folder in ["migrations","factories","seeders"]:
        shutil.copytree(source/"database"/folder, root/"database"/folder)
    for file in ["artisan","composer.json","package.json","bootstrap/app.php","bootstrap/providers.php","public/frankenphp-worker.php"]:
        shutil.copy2(source/file, root/file)
    for name in ["vendor","node_modules","frankenphp"]:
        (root/name).symlink_to(source/name)
    # Copy built assets, not any public storage link or production data.
    shutil.copytree(source/"public/build", root/"public/build")
    (root/".env.testing").touch()
    replace("bootstrap/app.php", "return Application::configure", "require_once __DIR__.'/../tests/Live/production-like-autoload.php';\n\nreturn Application::configure")
    replace("app/Http/Middleware/RequireEncryptedGrantCandidate.php", "        abort_unless(app()->environment('testing')", "        abort_unless(app()->environment('testing') && config('encrypted-sharing.test_candidate') === true, 404);\n        \\Tests\\Live\\ProductionLikeIsolation::verify();\n        return;\n        abort_unless(app()->environment('testing')")
    replace("config/encrypted-sharing.php", "'test_candidate' => false", "'test_candidate' => true")
    if args.tus_live_recovery:
        # The disposable QA account uses a fixed directory named "session",
        # not an app-generated HMAC basename. Bind the real fence to that
        # exact physical path; preserve every ownership/marker/vendor-lock check.
        # This exception exists ONLY in the copied test source.
        replace("app/Domains/Telegram/Runtime/PersonalSessionFence.php",
                "! preg_match('/^[a-f0-9]{64}$/D', basename($this->session))",
                "(! preg_match('/^[a-f0-9]{64}$/D', basename($this->session))"
                " && ! (getenv('ROXI_QA_TUS_LIVE_RECOVERY') === '1'"
                " && getenv('ROXI_QA_REAL_SERVICES') === '1'"
                " && getenv('APP_ENV') === 'testing'"
                " && $this->session === getenv('ROXI_QA_SESSION_ROOT').'/session'))")
    if args.tus_stuck_recovery:
        # Only the disposable source copy receives this hook. The real RPC
        # and native awaitIpcCall tracking/timeout are otherwise unchanged.
        replace("app/Domains/Telegram/Runtime/MadelineProtoPartTransport.php",
                "fn () => $client->__call($method, $args), $deadline, $activity,\n                );",
                r"fn () => \Tests\Live\QaStuckIpcReply::call($client, $method, $args), $deadline, $activity,"+"\n                );")
    if args.grant_race:
        # Only the disposable Blade copy receives parser-inserted probes.
        # DevTools Runtime.evaluate is privileged and is not an XSS test.
        replace("resources/views/app.blade.php", "</body>",
                '<script id="qa-untrusted-script">window.__qaInlineExecuted=true;</script>'
                '<button type="button" id="qa-untrusted-handler" onclick="window.__qaHandlerExecuted=true">QA probe</button></body>')
    # Use a loopback-only plaintext Octane listener for this private test.
    caddy = (source/"config/octane-frankenphp.Caddyfile").read_text()
    caddy = caddy.replace("\ttls .frankenphp/localhost.crt .frankenphp/localhost.key\n", "")
    (root/"config/qa.Caddyfile").write_text(caddy)
    run(["initdb","-D",str(root/"pg-data"),"-U","roxi_test","--auth-local=trust","--auth-host=reject","--no-locale","--encoding=UTF8"],stdout=subprocess.DEVNULL)
    run(["pg_ctl","-D",str(root/"pg-data"),"-l",str(root/"storage/logs/postgres.log"),"-o",f"-c listen_addresses='' -c unix_socket_directories='{root}/pg-socket' -c unix_socket_permissions=0700 -c port=55432","-w","start"],stdout=subprocess.DEVNULL)
    pg_started = True
    run(["createdb","-h",str(root/"pg-socket"),"-p","55432","-U","roxi_test","roxi_e2e"])
    redis = start("redis",["redis-server","--port","0","--unixsocket",str(root/"redis.sock"),"--unixsocketperm","700","--save","","--appendonly","no","--dir",str(root)])
    wait_for(lambda:(root/"redis.sock").exists(),redis,10,"Redis")
    ports = set()
    while len(ports) < 3:
        ports.add(port())
    http, admin, reverb = sorted(ports)
    key = secrets.token_hex(16)
    env.update({
        "APP_BASE_PATH":str(root),"LARAVEL_STORAGE_PATH":str(root/"storage"),"APP_ENV":"testing",
        "APP_KEY":"base64:"+__import__("base64").b64encode(secrets.token_bytes(32)).decode(),
        "APP_DEBUG":"false","APP_URL":f"http://127.0.0.1:{http}","ROXI_SHARING_QA_ROOT":str(root),"ROXI_QA_REAL_SERVICES":"1",
        "ROXIFILE_OFFLINE_INSTANCE_ID":secrets.token_hex(32),"ROXI_QA_TRANSPORT":"live" if args.live else "synthetic",
        "ROXI_QA_SESSION_ROOT":str(state),"ROXI_QA_PROTECTED_USERNAME_HASH":primary_hash,"ROXI_QA_INTERRUPT_DIRECTION":"upload" if args.interrupt_upload else "",
        "DB_CONNECTION":"pgsql","DB_DATABASE":"roxi_e2e","DB_HOST":str(root/"pg-socket"),"DB_PORT":"55432","DB_USERNAME":"roxi_test","DB_PASSWORD":"","DB_URL":"",
        "REDIS_HOST":str(root/"redis.sock"),"REDIS_PORT":"0","REDIS_PREFIX":"qa-"+key+"-","CACHE_STORE":"redis","SESSION_DRIVER":"redis","SESSION_COOKIE":"roxi_qa_"+key,"SESSION_SECURE_COOKIE":"false","QUEUE_CONNECTION":"redis","REDIS_QUEUE_RETRY_AFTER":"240",
        "BROADCAST_CONNECTION":"reverb","REVERB_HOST":"127.0.0.1","REVERB_PORT":str(reverb),"REVERB_SCHEME":"http","REVERB_APP_ID":key,"REVERB_APP_KEY":key,"REVERB_APP_SECRET":secrets.token_hex(32),
        "REVERB_SERVER_HOST":"127.0.0.1","REVERB_SERVER_PORT":str(reverb),"MAIL_MAILER":"array","LOG_CHANNEL":"stderr",
        "TELEGRAM_APP_ID":"","TELEGRAM_API_HASH":"","TELEGRAM_DB_HOST":"test-database-disabled","TELEGRAM_DB_DATABASE":"qa-disabled","TELEGRAM_DB_USERNAME":"","TELEGRAM_DB_PASSWORD":"",
        "TELEGRAM_CONTENTS_ENCRYPTION_ENABLED":"true","TELEGRAM_MAX_CONCURRENT_OPERATIONS":"1","TELEGRAM_MAX_ATTEMPTS":"3","TELEGRAM_TRANSFER_ATTEMPT_TIMEOUT_SECONDS":"75","TELEGRAM_UPLOAD_BRIDGE_URL":"http://127.0.0.1:1",
        "CHROME_BIN":shutil.which("chromium"),"BCRYPT_ROUNDS":"4",
    })
    if args.bridge_qa:
        bridge = port()
        while bridge in ports:
            bridge = port()
        env.update(ROXI_QA_BRIDGE="1", TELEGRAM_UPLOAD_BRIDGE_ADDRESS=f"127.0.0.1:{bridge}",
                   TELEGRAM_UPLOAD_BRIDGE_URL=f"http://127.0.0.1:{bridge}", TELEGRAM_UPLOAD_BRIDGE_TIMEOUT_SECONDS="60",
                   TELEGRAM_MAX_TEMP_USER_BYTES=str(2*1024*1024))
    if args.workspace_qa or args.request_qa or args.copy_qa or args.share_qa:
        env.update(ROXI_QA_WORKSPACE="1", TELEGRAM_MAX_USER_BYTES="128", TELEGRAM_MAX_TEMP_USER_BYTES="128", TELEGRAM_UPLOAD_RETRY_MODE="all")
    if args.playlist_qa:
        env.update(ROXI_QA_WORKSPACE="1", ROXI_QA_PLAYLIST="1", TELEGRAM_MAX_USER_BYTES="65536", TELEGRAM_MAX_TEMP_USER_BYTES="65536", TELEGRAM_UPLOAD_RETRY_MODE="all")
    if args.share_qa:
        env.update(ROXI_QA_SHARE="1", ROXI_QA_SHARE_RECOVERY="1" if args.share_recovery else "0")
    if args.copy_qa:
        env.update(ROXI_QA_COPY="1", ROXI_QA_COPY_RECOVERY="1" if args.copy_recovery else "0")
    if args.request_qa:
        env.update(ROXI_QA_REQUEST="1", ROXI_QA_REQUEST_RECOVERY="1" if args.request_recovery else "0")
    if args.grant_race:
        # Reuse the already-built assets. CSP restricts connections to the
        # isolated app and Reverb origin, not the compiled production endpoint.
        shutil.copy2(source/"public/browser-downloads-sw.js", root/"public/browser-downloads-sw.js")
        replace("config/inertia.php", "'enabled' => true", "'enabled' => false")
        env.update(ROXI_CSP_MODE="enforce", ROXI_CSP_CONNECT_ORIGINS=f"ws://127.0.0.1:{reverb}",
                   REVERB_ALLOWED_ORIGINS="127.0.0.1")
    if args.backup_recovery:
        env.update(ROXI_QA_RECOVERY="1")
    if args.stress:
        env.update(ROXI_QA_STRESS="1", TELEGRAM_MAX_CONCURRENT_OPERATIONS="4", TELEGRAM_UPLOAD_RETRY_MODE="encrypted",
                   TELEGRAM_MAX_USER_BYTES=str(6*131072), TELEGRAM_OPERATION_LEASE_SECONDS="30", REDIS_QUEUE_RETRY_AFTER="45")
    if args.resilience:
        env.update(ROXI_QA_RESILIENCE="1")
    if args.tus_ingress or args.tus_recovery:
        env.update(ROXI_QA_TUS="1", ROXI_TUS_ENABLED="true", ROXI_TUS_ALLOW_ENCRYPTED="true",
                   ROXI_TUS_ALLOW_PLAINTEXT="true", ROXI_TUS_MAX_GLOBAL_BYTES=str(8*1024*1024),
                   TELEGRAM_MAX_USER_BYTES=str(8*1024*1024), TELEGRAM_MAX_TEMP_USER_BYTES=str(8*1024*1024))
    if args.tus_recovery:
        env.update(ROXI_QA_TUS_RECOVERY="1", ROXI_TUS_FORWARD_ENABLED="true",
                   ROXI_TUS_PART_TIMEOUT_SECONDS="10", ROXI_TUS_MAX_PART_ATTEMPTS="5")
        if args.tus_live_recovery:
            env.update(ROXI_QA_TUS_LIVE_RECOVERY="1", ROXI_QA_PERSONAL="1", ROXI_QA_PIPELINE="7", ROXI_TUS_PART_TIMEOUT_SECONDS="90", ROXI_TUS_AUTO_RECONNECT_ENABLED="true")
        if args.tus_proxy_handoff:
            env.update(ROXI_QA_TUS_PROXY_HANDOFF="1", ROXI_TUS_PERSONAL_PROXY_HANDOFF_ENABLED="true",
                       ROXI_TUS_AUTO_RECONNECT_ENABLED="false", ROXI_TUS_PART_TIMEOUT_SECONDS="60")
        if args.tus_dirty_recovery:
            env.update(ROXI_QA_TUS_DIRTY_RECOVERY="1")
        if args.tus_parallel_recovery:
            env.update(ROXI_QA_TUS_PARALLEL_RECOVERY="1", ROXI_TUS_PARALLEL_PARTS="2")
        if args.tus_adaptive_recovery:
            env.update(ROXI_QA_TUS_ADAPTIVE_RECOVERY="1", ROXI_TUS_MUSIC_AWARE_ADAPTIVE_ENABLED="true",
                       ROXI_TUS_MUSIC_LATENCY_ADAPTIVE_ENABLED="true", ROXI_TUS_MUSIC_RESILIENT_ADAPTIVE_ENABLED="true",
                       ROXI_TUS_PROFILE_PARTS="true")

        if args.tus_stuck_recovery:
            env.update(ROXI_QA_TUS_STUCK_RECOVERY="1", ROXI_TUS_AUTO_STUCK_RECOVERY_ENABLED="true",
                       ROXI_TUS_IPC_DRAIN_MAX_SECONDS="5", TELEGRAM_DRAIN_SECONDS="10")

        if args.tus_auto_dirty_recovery:
            env.update(ROXI_TUS_AUTO_DIRTY_RECOVERY_ENABLED="true", ROXI_QA_TUS_AUTO_DIRTY_RECOVERY="1")
        if args.tus_concurrent_music:
            env.update(ROXI_QA_TUS_CONCURRENT_MUSIC="1")
        if args.tus_browser_music:
            initial_music_port, replacement_music_port = port(), port()
            while replacement_music_port == initial_music_port:
                replacement_music_port = port()
            env.update(ROXI_QA_TUS_BROWSER_MUSIC="1", ROXI_QA_MUSIC_PORT=str(initial_music_port), ROXI_QA_MUSIC_REPLACEMENT_PORT=str(replacement_music_port), ROXI_QA_MUSIC_TOKEN=secrets.token_hex(24))
        if args.tus_generation:
            env.update(ROXI_QA_TUS_GENERATION="1")
        if args.tus_live_publication:
            env.update(ROXI_QA_TUS_LIVE_PUBLICATION="1", ROXI_QA_TUS_PUBLICATION="1", ROXI_TUS_PUBLICATION_ENABLED="true")
        if args.tus_publication:
            env.update(ROXI_QA_TUS_PUBLICATION="1", ROXI_TUS_PUBLICATION_ENABLED="true")
        if args.tus_drain:
            env.update(ROXI_QA_TUS_DRAIN="1")
        if args.tus_cleanup:
            env.update(ROXI_QA_TUS_CLEANUP="1", ROXI_TUS_MAX_GLOBAL_BYTES="1048689",
                       TELEGRAM_MAX_USER_BYTES="2097378", TELEGRAM_MAX_TEMP_USER_BYTES="1048689",
                       TELEGRAM_MAX_ACTIVE_OPERATIONS="1")
    run(["php", "-r", r'require "tests/Live/production-like-autoload.php"; $app = require "bootstrap/app.php"; $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap(); \Tests\Live\ProductionLikeIsolation::verify();'])
    run(["php","artisan","migrate","--force","--no-interaction"],stdout=subprocess.DEVNULL)
    print("Private PostgreSQL migrated",flush=True)
    if args.tus_rollout:
        for command in ("config:cache","route:cache"):
            run(["php","artisan",command,"--no-interaction"],capture_output=True,timeout=30)
        run(["php", "-r", r'require "tests/Live/production-like-autoload.php"; $app = require "bootstrap/app.php"; $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap(); \Tests\Live\ProductionLikeIsolation::verify(); if (!$app->configurationIsCached() || !$app->routesAreCached()) exit(1);'])
        schedule = run(["php","artisan","schedule:list","--no-interaction"],capture_output=True,text=True,timeout=20).stdout
        if "files:cleanup-resumable-uploads" not in schedule:
            raise RuntimeError("Resumable cleanup missing from cached scheduler")
        print("Private cached configuration, routes and cleanup schedule verified",flush=True)

    rev = start("reverb",["php","artisan","reverb:start","--host=127.0.0.1",f"--port={reverb}","--no-interaction"])
    wait_for(lambda:listening(reverb),rev,20,"Reverb")
    octane_command = ["php","artisan","octane:start","--server=frankenphp","--host=127.0.0.1",f"--port={http}",f"--admin-port={admin}","--workers=4" if (args.stress or args.grant_race or args.tus_ingress) else "--workers=2","--caddyfile=config/qa.Caddyfile","--no-interaction"] + (["--log-level=INFO"] if (args.backup_recovery or args.tus_ingress or args.tus_rollout) else [])
    octane = start("octane", octane_command)
    def http_ready():
        try:
            with urllib.request.urlopen(f"http://127.0.0.1:{http}/up",timeout=1) as r:
                return r.status == 200
        except OSError:
            return False
    wait_for(http_ready,octane,45,"Octane HTTP")
    if args.backup_recovery:
        # Use unique synthetic values only; assert a real access record
        # keeps the method/status/timing but does not retain these fields.
        from urllib.error import HTTPError
        log_marker = "roxi-qa-log-" + secrets.token_hex(8)
        sensitive_markers = [secrets.token_hex(32) for _ in range(5)]
        url = f"http://127.0.0.1:{http}/s/{sensitive_markers[0]}?signature={sensitive_markers[1]}"
        request = urllib.request.Request(url, headers={
            "User-Agent":log_marker, "Referer":f"http://127.0.0.1:{http}/r/{sensitive_markers[2]}",
            "Authorization":"Bearer "+sensitive_markers[3], "Cookie":"qa_only="+sensitive_markers[4],
        })
        try:
            with urllib.request.urlopen(request, timeout=5) as response:
                response.read()
        except HTTPError as error:
            error.close()
            if error.code != 404:
                raise
        def private_access_record():
            log = (root/"storage/logs/octane.log").read_text(errors="replace")
            if any(marker in log for marker in sensitive_markers):
                raise RuntimeError("Synthetic secret leaked into access log")
            for line in log.splitlines():
                if log_marker in line and '"handled request"' in line:
                    record = json.loads(line)
                    if record.get("request", {}).get("uri") != "REDACTED" or record.get("status") != 404 or not isinstance(record.get("duration"), (int,float)):
                        raise RuntimeError("Access log did not preserve the expected safe fields")
                    return True
            return False
        wait_for(private_access_record,octane,10,"Redacted access log")
    if args.grant_race:
        with urllib.request.urlopen(f"http://127.0.0.1:{http}/login", timeout=10) as response:
            policy = response.headers.get("Content-Security-Policy", "")
            if "'strict-dynamic'" not in policy or "'nonce-" not in policy:
                raise RuntimeError("Built app CSP enforcement header absent")
        with urllib.request.urlopen(f"http://127.0.0.1:{http}/build/resources/offline.html", timeout=10) as response:
            if response.headers.get("X-Frame-Options") != "DENY" or response.headers.get("Content-Security-Policy") != "frame-ancestors 'none'":
                raise RuntimeError("Static offline entry framing protection absent")
        print("Built app and static offline CSP headers verified", flush=True)
    if args.tus_ingress or args.tus_rollout:
        def restart_tus_web():
            state_file = root/"storage/logs/octane-server-state.json"
            if state_file.is_symlink() or state_file.resolve().parent != root/"storage/logs":
                raise RuntimeError("Unexpected private Octane state path")
            state = json.loads(state_file.read_text())["state"]
            if int(state["adminPort"]) != admin or int(state["port"]) != http or state["adminHost"] not in ("127.0.0.1", "localhost"):
                raise RuntimeError("Unexpected private Octane admin address")
            run(["php","artisan","octane:stop","--server=frankenphp","--no-interaction"],timeout=20)
            octane.wait(timeout=20)
            replacement = start("octane-resumed",octane_command)
            wait_for(http_ready,replacement,45,"Restarted private Octane")
    if args.tus_ingress:
        from production_like_tus import run_tus
        run_tus(root, env, f"http://127.0.0.1:{http}", run, restart_tus_web)
        success = True
        print("Real-service native tus ingress PASSED", flush=True)
        raise SystemExit(0)
    if args.tus_recovery:
        from production_like_tus_recovery import recover_tus
        recover_tus(root, env, f"http://127.0.0.1:{http}", run, start, wait_for,
                    restart_web=restart_tus_web if args.tus_rollout else None)
        success = True
        print("Real-service native tus worker recovery PASSED", flush=True)
        raise SystemExit(0)
    if args.workspace_notifications:
        from production_like_stress import Client, HttpMetrics
        fixture = json.loads(run(["php", "tests/Live/production-like-workspace-notices.php"], capture_output=True, text=True, timeout=30).stdout)
        origin = f"http://127.0.0.1:{http}"
        clients = {role: Client(origin, fixture[role], fixture[role]["credentials"], HttpMetrics()) for role in ("owner", "recipient")}
        queue = start("worker", ["php", "artisan", "queue:work", "redis", "--queue=default", "--sleep=1", "--tries=1", "--timeout=45", "--no-interaction"])
        run(["node", "tests/Live/production-like-workspace-notices.mjs"], input=json.dumps({
            "origin": origin, "reverb": f"ws://127.0.0.1:{reverb}/app/{key}?protocol=7&client=js&version=8.4.0",
            "workspace": fixture["workspace"], "recipientEmail": fixture["recipient"]["credentials"]["email"],
            "owner": {"id": fixture["owner"]["userId"], "headers": clients["owner"].headers},
            "recipient": {"id": fixture["recipient"]["userId"], "headers": clients["recipient"].headers},
        }), text=True, timeout=65)
        if queue.poll() is not None:
            raise RuntimeError("Private notification queue worker exited")
        success = True
        print("Real-service workspace notifications PASSED", flush=True)
        raise SystemExit(0)
    if args.bridge_qa:
        from production_like_bridge import run_bridge
        worker = start("worker", ["php", "tests/Live/production-like-bridge-worker.php"])
        wait_for(lambda:(root/"ready.json").is_file(),worker,30,"Private socket bridge")
        config = json.loads((root/"ready.json").read_text())
        (root/"ready.json").unlink()
        run_bridge(root, f"http://127.0.0.1:{http}", bridge, config, env["APP_KEY"])
        (root/"stop").touch()
        if worker.wait(timeout=30) != 0:
            raise RuntimeError("Private bridge worker invariant failed")
        success = True
        print("Production-like HTTP bridge and resource admission PASSED", flush=True)
        raise SystemExit(0)
    worker = start("worker",["php","tests/Live/production-like-stress-worker.php" if args.stress else "tests/Live/production-like-worker.php"])
    wait_for(lambda:(root/"ready.json").is_file(),worker,120,"Telegram queue worker")
    config = json.loads((root/"ready.json").read_text())
    (root/"ready.json").unlink()
    if args.playlist_qa:
        from production_like_playlist import run_playlist
        run_playlist(f"http://127.0.0.1:{http}", config, run, root)
        (root/"browser-passed").touch()
        (root/"stop").touch()
        worker.wait(timeout=120)
        if worker.returncode != 0:
            raise RuntimeError("Private playlist worker failed")
        success = True
        print("Real-service shared playlist QA PASSED (transport="+("live" if args.live else "synthetic")+")", flush=True)
        raise SystemExit(0)
    if args.share_qa:
        from production_like_stress import Client, HttpMetrics
        origin = f"http://127.0.0.1:{http}"
        clients = {role: Client(origin, config["identities"][role], config["credentials"][role], HttpMetrics()) for role in ("sender", "recipient", "foreign")}
        run(["node", "tests/Live/production-like-share-browser.mjs"], input=json.dumps({
            "origin": origin, "workspace": config["workspace"], "identities": config["identities"],
            "email": config["credentials"]["recipient"]["email"],
            "sessions": {role: client.headers for role, client in clients.items()},
        }), text=True, timeout=240)
        (root/"browser-passed").touch()
        (root/"stop").touch()
        worker.wait(timeout=120)
        if worker.returncode != 0:
            raise RuntimeError("Private share worker failed")
        success = True
        print("Real-service file sharing QA PASSED (transport="+("live" if args.live else "synthetic")+")", flush=True)
        raise SystemExit(0)
    if args.copy_qa:
        from production_like_stress import Client, HttpMetrics
        origin = f"http://127.0.0.1:{http}"
        clients = {role: Client(origin, config["identities"][role], config["credentials"][role], HttpMetrics()) for role in ("sender", "recipient")}
        run(["node", "tests/Live/production-like-copy-browser.mjs"], input=json.dumps({
            "origin": origin, "workspace": config["workspace"], "identities": config["identities"],
            "sessions": {role: client.headers for role, client in clients.items()},
        }), text=True, timeout=240)
        (root/"browser-passed").touch()
        (root/"stop").touch()
        worker.wait(timeout=120)
        if worker.returncode != 0:
            raise RuntimeError("Private copy worker failed")
        success = True
        print("Real-service library copy QA PASSED (transport="+("live" if args.live else "synthetic")+")", flush=True)
        raise SystemExit(0)
    if args.request_qa:
        from production_like_stress import Client, HttpMetrics
        origin = f"http://127.0.0.1:{http}"
        clients = {role: Client(origin, config["identities"][role], config["credentials"][role], HttpMetrics()) for role in ("sender", "recipient")}
        run(["node", "tests/Live/production-like-request-browser.mjs"], input=json.dumps({
            "origin": origin, "workspace": config["workspace"], "identities": config["identities"],
            "sessions": {role: client.headers for role, client in clients.items()},
        }), text=True, timeout=240)
        (root/"browser-passed").touch()
        (root/"stop").touch()
        worker.wait(timeout=120)
        if worker.returncode != 0:
            raise RuntimeError("Private request worker failed")
        success = True
        print("Real-service file request QA PASSED (transport="+("live" if args.live else "synthetic")+")", flush=True)
        raise SystemExit(0)
    if args.workspace_qa:
        from production_like_stress import Client, HttpMetrics
        origin = f"http://127.0.0.1:{http}"
        clients = {role: Client(origin, config["identities"][role], config["credentials"][role], HttpMetrics()) for role in ("sender", "recipient", "foreign")}
        queue = start("notifications", ["php", "artisan", "queue:work", "redis", "--queue=default", "--sleep=1", "--tries=1", "--timeout=45", "--no-interaction"])
        run(["node", "tests/Live/production-like-workspace-browser.mjs"], input=json.dumps({
            "origin": origin, "workspace": config["workspace"], "identities": config["identities"],
            "email": config["credentials"]["recipient"]["email"],
            "sessions": {role: client.headers for role, client in clients.items()},
        }), text=True, timeout=240)
        (root/"browser-passed").touch()
        (root/"stop").touch()
        worker.wait(timeout=120)
        if worker.returncode != 0 or queue.poll() is not None:
            raise RuntimeError("Private workspace worker failed")
        print((root/"storage/logs/worker.log").read_text(errors="replace").splitlines()[-1], flush=True)
        success = True
        print("Real-service workspace QA PASSED (transport="+("live" if args.live else "synthetic")+")", flush=True)
        raise SystemExit(0)
    if args.stress:
        from production_like_stress import run_stress
        worker = run_stress(root, f"http://127.0.0.1:{http}", config, worker, start, wait_for, run, processes, env,
                            outage=(octane, octane_command, http_ready, redis) if args.resilience else None)
        success = True
        print("Real-service synthetic stress PASSED", flush=True)
        raise SystemExit(0)
    config.update(realServices=True,grantRace=args.grant_race,httpOrigin=f"http://127.0.0.1:{http}",reverbUrl=f"ws://127.0.0.1:{reverb}/app/{key}?protocol=7&client=js&version=8.4.0",live=args.live,plaintextSize=1048593 if args.interrupt_upload else 73,exerciseFaults=False,allowReupload=False)
    browser_log = (root/"storage/logs/browser.log").open("wb")
    browser = subprocess.Popen(["node","tests/Live/encrypted-sharing-browser.mjs"],cwd=root,env=env,stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=browser_log,text=True,start_new_session=True)
    browser_log.close()
    processes.append(("browser",browser))
    offline_stop = threading.Event()
    def stop_private_web_for_offline():
        while not offline_stop.wait(.1):
            if (root/"browser-offline").is_file():
                if octane.poll() is None:
                    os.killpg(octane.pid, signal.SIGTERM)
                return
    outage = threading.Thread(target=stop_private_web_for_offline, daemon=True) if args.grant_race else None
    if outage:
        outage.start()
    try:
        stdout,_ = browser.communicate(json.dumps(config)+"\n",timeout=1000)
    finally:
        offline_stop.set()
        if outage:
            outage.join(timeout=5)
    result = json.loads(stdout.strip().splitlines()[-1])
    print("Browser result:",json.dumps(result),flush=True)
    if browser.returncode != 0 or result.get("passed") is not True:
        raise RuntimeError("Browser real-service roundtrip failed")
    (root/"browser-passed").touch()
    (root/"stop").touch()
    if worker.wait(timeout=150) != 0:
        raise RuntimeError("Worker integrity or cleanup failed")
    if args.backup_recovery:
        from production_like_recovery import recover
        # The worker has drained and the disposable web process is stopped.
        # No restored worker, session cache or external Telegram API is started.
        if octane.poll() is None:
            octane.wait(timeout=15)
        recover(root, env)
    success=True
    print("Real-service QA PASSED; persistent invariants and remote cleanup verified",flush=True)
finally:
    if worker and worker.poll() is None:
        (root/"stop").touch()
        try: worker.wait(timeout=240)
        except subprocess.TimeoutExpired: pass
    for name,proc in reversed(processes):
        if proc.poll() is None:
            try: os.killpg(proc.pid,signal.SIGTERM)
            except ProcessLookupError: pass
            try: proc.wait(timeout=10)
            except subprocess.TimeoutExpired:
                os.killpg(proc.pid,signal.SIGKILL)
                proc.wait()
    if pg_started:
        subprocess.run(["pg_ctl","-D",str(root/"pg-data"),"-m","fast","-w","stop"],cwd=root,env=base_env,stdout=subprocess.DEVNULL)
    if success:
        if (root/"storage/logs/worker.log").is_file():
            print((root/"storage/logs/worker.log").read_text()[-2500:],flush=True)
        if args.tus_browser_music:
            # Retain only the three screenshots, never the isolated DB or secrets.
            evidence = Path(tempfile.mkdtemp(prefix="roxifile-browser-evidence-"))
            for name in ("browser-before-crash.png", "browser-after-crash.png", "browser-recovered.png"):
                shutil.copyfile(root/name, evidence/name)
            print("Private browser screenshots:", evidence, flush=True)
        shutil.rmtree(root)
    else:
        print("QA failed; private diagnostics retained at",root,flush=True)
        for name in ["octane","worker","browser","reverb"]:
            log=root/"storage/logs"/(name+".log")
            if log.is_file():
                print(name+" (tail):",log.read_text(errors="replace")[-1800:],flush=True)
