"""Two QA-only SOCKS TCP relays, sharing the previously authorized upstream."""
import asyncio
import json
import os
import pathlib
import re

root = pathlib.Path(os.environ["ROXI_SHARING_QA_ROOT"])
state = pathlib.Path(os.environ["ROXI_QA_SESSION_ROOT"])
if (os.getuid() == 0 or pathlib.Path.cwd() != root or root.resolve() != root
        or not re.fullmatch(r"/tmp/roxifile-sharing-qa\.[A-Za-z0-9]{8}", str(root))
        or root.stat().st_mode & 0o777 != 0o700
        or os.environ.get("ROXI_QA_TUS_PROXY_HANDOFF") != "1"
        or os.environ.get("ROXI_QA_TRANSPORT") != "live"
        or os.environ.get("ROXI_QA_REAL_SERVICES") != "1"
        or state.resolve() != state or state.name != "roxifile-sharing-qa"
        or state.stat().st_mode & 0o777 != 0o700):
    raise SystemExit("Private dedicated live handoff required")
upstream = json.loads((state/"config.json").read_text())["proxy_port"]
if type(upstream) is not int or not 1 <= upstream <= 65535:
    raise SystemExit("Invalid approved upstream")
os.umask(0o077)
sockets = {"primary": set(), "fallback": set()}
counts = {name: {"connections": 0, "up": 0, "down": 0} for name in sockets}
cut = False

def record(name, value):
    temp = root/(name+".tmp")
    temp.write_text(json.dumps(value))
    temp.replace(root/name)

async def bridge(reader, writer, route):
    if route == "primary" and cut:
        writer.transport.abort()
        return
    remote = None
    sockets[route].add(writer)
    try:
        r, remote = await asyncio.wait_for(asyncio.open_connection("127.0.0.1", upstream), 5)
        sockets[route].add(remote)
        counts[route]["connections"] += 1
        async def pump(src, dst, direction):
            while data := await src.read(65536):
                if route == "primary" and cut:
                    return
                dst.write(data)
                await dst.drain()
                counts[route][direction] += len(data)
        tasks = [asyncio.create_task(pump(reader, remote, "up")), asyncio.create_task(pump(r, writer, "down"))]
        await asyncio.wait(tasks, return_when=asyncio.FIRST_COMPLETED)
        for task in tasks:
            task.cancel()
        await asyncio.gather(*tasks, return_exceptions=True)
    except (OSError, asyncio.TimeoutError):
        pass
    finally:
        for stream in (writer, remote):
            if stream is not None:
                sockets[route].discard(stream)
                stream.close()

async def main():
    global cut
    servers = {name: await asyncio.start_server(
        lambda r, w, name=name: bridge(r, w, name), "127.0.0.1", 0) for name in sockets}
    record("handoff-relays.json", {name: server.sockets[0].getsockname()[1] for name, server in servers.items()})
    while True:
        if not cut and (root/"cut-primary").exists() and not (root/"restore-primary").exists():
            active = len(sockets["primary"])
            if not active or not counts["primary"]["up"] or not counts["primary"]["down"]:
                raise RuntimeError("No established bidirectional primary traffic")
            cut = True
            for writer in tuple(sockets["primary"]):
                writer.transport.abort()
            record("primary-cut.json", {"sockets": active, **counts["primary"]})
        if cut and (root/"restore-primary").exists():
            cut = False
        record("handoff-relay-traffic.json", counts)
        await asyncio.sleep(.1)

asyncio.run(main())

