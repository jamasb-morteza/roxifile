"""Private service outages integrated into the bounded synthetic stress fixture."""

import base64
import os
import signal
import stat
import subprocess
import time
import urllib.error
import urllib.request


def require_private(root, env):
    if (env.get("ROXI_QA_RESILIENCE") != "1" or env.get("ROXI_QA_TRANSPORT") != "synthetic"
            or env.get("DB_HOST") != str(root / "pg-socket")
            or env.get("REDIS_HOST") != str(root / "redis.sock")
            or root.resolve() != root or root.stat().st_uid != os.getuid()
            or stat.S_IMODE(root.stat().st_mode) != 0o700
            or not root.name.startswith("roxifile-sharing-qa.") or root.parent.name != "tmp"):
        raise RuntimeError("Private resilience sandbox required")


def before_crash(root, env, clients, config, run, sql, fixtures, task):
    from production_like_stress import check

    require_private(root, env)
    # A real local filesystem write failure, not a full shared disk. Replace
    # only the empty staging directory in the isolated private storage.
    upload = root / "storage/app/private/telegram-upload"
    if upload.exists():
        upload.rmdir()
    upload.write_bytes(b"synthetic path obstruction")
    user, name = task
    fixture = fixtures[name]
    try:
        # The client helper expects 202 or 422; a server write error should
        # fail rather than commit an accepted upload.
        try:
            clients[user].upload(name, base64.b64decode(fixture["bytes"]), fixture["metadata"])
        except RuntimeError as error:
            check("unexpected HTTP 500" in str(error), "Unexpected staging failure response")
        else:
            raise RuntimeError("Unavailable staging accepted an upload")
        check(sql("select count(*) from file_operations") == "0", "Staging failure committed operation")
        check(sql("select count(*) from files") == "0", "Staging failure committed file")
        check(upload.read_bytes() == b"synthetic path obstruction", "Unexpected staging obstruction mutation")
    finally:
        upload.unlink()
        upload.mkdir(mode=0o700)
    print("Private staging write failure: no file, operation or quota reservation committed", flush=True)


def restart_services(root, env, origin, config, metrics, outage, start, wait_for, run, sql, op_id):
    from production_like_stress import Client, check

    require_private(root, env)
    web, web_command, http_ready, redis = outage
    check(web.wait(timeout=10) == -signal.SIGKILL, "Private web process not killed")
    # SIGKILL also terminates the dedicated web server's process group.
    check(not http_ready(), "Web server still reachable after process crash")
    os.killpg(redis.pid, signal.SIGKILL)
    check(redis.wait(timeout=10) == -signal.SIGKILL, "Private Redis not killed")
    # No RDB/AOF was enabled; deliberately restart with an empty store.
    sock = root / "redis.sock"
    if sock.exists():
        check(stat.S_ISSOCK(sock.lstat().st_mode), "Unexpected Redis socket path")
        sock.unlink()
    # Existing operation and ciphertext are still durable in PostgreSQL.
    check(sql(f"select status from file_operations where id={op_id}") == "uploading", "Database operation lost")
    result = run(["php", "artisan", "telegram:recover-operations", "--no-interaction"], stdout=subprocess.DEVNULL)
    check(result.returncode == 0, "Fresh lease recovery failed during outage")
    print("Worker, web and Redis killed; durable operation retained; fresh lease respected", flush=True)
    replacement = start("redis-resumed", ["redis-server", "--port", "0", "--unixsocket", str(sock),
                        "--unixsocketperm", "700", "--save", "", "--appendonly", "no", "--dir", str(root)])
    wait_for(lambda: sock.exists(), replacement, 10, "Restarted empty Redis")
    check(subprocess.check_output(["redis-cli", "-s", str(sock), "DBSIZE"], env=env, text=True).strip() == "0", "Redis not empty")
    web = start("octane-resumed", web_command)
    wait_for(http_ready, web, 45, "Restarted Octane")
    clients = [Client(origin, identity, credential, metrics) for identity, credential in
               zip(config["identities"], config["credentials"])]
    # Actual PostgreSQL shutdown/restart, not a mocked exception. Keep web
    # running; session/cache still Redis. Verify HTTP fails while DB is down
    # and reconnects after restart, without replacing the web server.
    run(["pg_ctl", "-D", str(root/"pg-data"), "-m", "fast", "-w", "stop"], stdout=subprocess.DEVNULL)
    try:
        clients[0].request("postgres-down", "/file-operations?ids%5B%5D="+str(op_id), expected=(500,503))
    finally:
        run(["pg_ctl", "-D", str(root/"pg-data"), "-l", str(root/"storage/logs/postgres.log"),
             "-o", f"-c listen_addresses='' -c unix_socket_directories='{root}/pg-socket' -c unix_socket_permissions=0700 -c port=55432",
             "-w", "start"], stdout=subprocess.DEVNULL)
    wait_for(http_ready, web, 30, "PostgreSQL and HTTP recovery")
    check(clients[0].operations([op_id])[op_id]["status"] == "uploading", "HTTP did not recover operation")
    print("Real PostgreSQL outage and reconnect passed; original operation remains intact", flush=True)
    return clients
