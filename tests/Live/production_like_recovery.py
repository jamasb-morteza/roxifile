"""Bounded encrypted backup/restore drill, exclusively for the synthetic QA cluster."""

import hashlib
import json
import os
import re
import secrets
import stat
import subprocess
import time

MAX_ARCHIVE = 16 * 1024 * 1024


def recover(root, env):
    started = time.monotonic()
    if (not re.fullmatch(r"/tmp/roxifile-sharing-qa\.[A-Za-z0-9]{8}", str(root))
            or root.resolve() != root or root.stat().st_uid != os.getuid()
            or stat.S_IMODE(root.stat().st_mode) != 0o700
            or env.get("ROXI_QA_TRANSPORT") != "synthetic"
            or env.get("ROXI_QA_RECOVERY") != "1"
            or env.get("DB_HOST") != str(root / "pg-socket")
            or env.get("DB_DATABASE") != "roxi_e2e"
            or not (root / "browser-passed").is_file()):
        raise RuntimeError("Private completed synthetic fixture required")
    pg = ["-h", str(root / "pg-socket"), "-p", "55432", "-U", "roxi_test"]

    def call(command, *, data=None, check=True, process_env=None):
        return subprocess.run(command, cwd=root, env=process_env or env,
                              input=data, capture_output=True, check=check, timeout=60)

    def sql(database, statement):
        return call(["psql", "-XAt", "-v", "ON_ERROR_STOP=1", *pg, "-d", database,
                     "-c", statement]).stdout.decode().strip()

    expected = f"roxi_e2e|roxi_test|{root}/pg-data||{root}/pg-socket"
    if sql("roxi_e2e", "select current_database(),current_user,current_setting('data_directory'),current_setting('listen_addresses'),current_setting('unix_socket_directories')") != expected:
        raise RuntimeError("Unexpected PostgreSQL cluster")
    if sql("roxi_e2e", "select count(*) from pg_database where datname in ('roxi_restored','roxi_state_fixture','roxi_state_restored')") != "0":
        raise RuntimeError("Recovery targets must not exist")

    def php(mode, process_env=None):
        return json.loads(call(["php", "tests/Live/production-like-recovery.php", mode],
                               process_env=process_env).stdout)

    before = php("seed")
    # Independent state database: synthetic serialized-looking bytes, never
    # a real MadelineProto session or authentication key.
    call(["createdb", *pg, "-T", "template0", "roxi_state_fixture"])
    state = secrets.token_hex(1024)
    sql("roxi_state_fixture", "create table fixture_state(id integer primary key,payload bytea not null)")
    sql("roxi_state_fixture", f"insert into fixture_state values (1,decode('{state}','hex'))")

    def inventory(database):
        names = sql(database, "select tablename from pg_tables where schemaname='public' order by tablename").splitlines()
        result = {}
        for name in names:
            if not re.fullmatch(r"[a-zA-Z_][a-zA-Z0-9_]*", name):
                raise RuntimeError("Unexpected fixture table name")
            result[name] = sql(database, f"""select count(*) || ':' || encode(sha256(convert_to(coalesce(string_agg(to_jsonb(t)::text, E'\\n' order by to_jsonb(t)::text),''),'UTF8')),'hex') from public."{name}" t""")
        result["sequences"] = sql(database, "select coalesce(string_agg(sequencename || ':' || coalesce(last_value::text,'null'),',' order by sequencename),'') from pg_sequences where schemaname='public'")
        return result

    gpg_home = root / "backup-gnupg"
    gpg_home.mkdir(mode=0o700)
    archives = root / "encrypted-backups"
    archives.mkdir(mode=0o700)
    backup_secret, recovery_secret = secrets.token_hex(32), secrets.token_hex(32)

    def gpg(data, secret, decrypt=False, check=True):
        read_fd, write_fd = os.pipe()
        try:
            os.write(write_fd, (secret + "\n").encode())
            os.close(write_fd)
            write_fd = None
            command = ["gpg", "--no-options", "--homedir", str(gpg_home),
                       "--batch", "--yes", "--pinentry-mode", "loopback",
                       "--no-symkey-cache", "--passphrase-fd", str(read_fd)]
            command += ["--decrypt"] if decrypt else ["--symmetric", "--cipher-algo", "AES256",
                                                        "--s2k-mode", "3", "--s2k-digest-algo", "SHA256"]
            return subprocess.run(command, cwd=root, env=env, input=data, capture_output=True,
                                  pass_fds=(read_fd,), check=check, timeout=60)
        finally:
            os.close(read_fd)
            if write_fd is not None:
                os.close(write_fd)

    def encrypt(name, payload, secret):
        if not payload or len(payload) > MAX_ARCHIVE:
            raise RuntimeError("Unexpected bounded backup size")
        encrypted = gpg(payload, secret).stdout
        path = archives / name
        path.write_bytes(encrypted)
        if stat.S_IMODE(path.stat().st_mode) != 0o600 or payload == encrypted:
            raise RuntimeError("Unsafe backup output")
        return path

    def dump(database):
        # The small fixture stays in memory; no unencrypted dump file.
        return call(["pg_dump", *pg, "--format=custom", "--no-owner", "--no-acl", database]).stdout

    originals = {db: inventory(db) for db in ("roxi_e2e", "roxi_state_fixture")}
    paths = {db: encrypt(db + ".pgdump.gpg", dump(db), backup_secret) for db in originals}
    keys = {key: env[key] for key in ("APP_KEY", "ROXIFILE_OFFLINE_INSTANCE_ID")}
    key_path = encrypt("installation-identity.json.gpg", json.dumps(keys).encode(), recovery_secret)

    # Do not feed any plaintext to pg_restore until GPG has verified the
    # entire archive and returned success (including its integrity check).
    source = paths["roxi_e2e"].read_bytes()
    if gpg(source, secrets.token_hex(32), decrypt=True, check=False).returncode == 0:
        raise RuntimeError("Wrong backup passphrase accepted")
    damaged = bytearray(source)
    damaged[-16] ^= 0x80
    if gpg(bytes(damaged), backup_secret, decrypt=True, check=False).returncode == 0:
        raise RuntimeError("Damaged backup accepted")
    if gpg(key_path.read_bytes(), backup_secret, decrypt=True, check=False).returncode == 0:
        raise RuntimeError("Database backup key opened the separate identity bundle")
    print("Encrypted archives: wrong passphrase, tampering and wrong identity-bundle key rejected", flush=True)

    for original, target in (("roxi_e2e", "roxi_restored"), ("roxi_state_fixture", "roxi_state_restored")):
        decrypted = gpg(paths[original].read_bytes(), backup_secret, decrypt=True).stdout
        call(["createdb", *pg, "-T", "template0", target])
        call(["pg_restore", *pg, "--exit-on-error", "--single-transaction", "--no-owner",
              "--no-acl", "-d", target], data=decrypted)
        if inventory(target) != originals[original]:
            raise RuntimeError("Restored table or sequence digest mismatch")

    restored_env = dict(env)
    restored_env.pop("APP_KEY")
    restored_env.pop("ROXIFILE_OFFLINE_INSTANCE_ID")
    restored_env.update(json.loads(gpg(key_path.read_bytes(), recovery_secret, decrypt=True).stdout))
    if php("restored", restored_env) != before or php("original") != before:
        raise RuntimeError("Restored application identity or credentials changed")
    print("Backup recovery PASSED:", json.dumps({
        "applicationTables": len(originals["roxi_e2e"]) - 1,
        "stateFixtureTables": len(originals["roxi_state_fixture"]) - 1,
        "tableAndSequenceDigestsMatched": True,
        "applicationIdentityAndEncryptedCredentialsVerified": True,
        "vaultAndFileMetadataMatched": True,
        "retiredGrantAndRevokedAnchorPreserved": True,
        "archivesBytes": sum(p.stat().st_size for p in [*paths.values(), key_path]),
        "seconds": round(time.monotonic() - started, 2),
    }), flush=True)
