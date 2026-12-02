"""QA-only loopback relay; intentionally drops one live transfer connection."""
import asyncio
import os
import pathlib
import re
import sys
import time

root = pathlib.Path(os.environ.get("ROXI_SHARING_QA_ROOT", ""))
if (
    not re.fullmatch(r"/tmp/roxifile-sharing-qa\.[A-Za-z0-9]{8}", str(root))
    or root.resolve() != root
    or root.stat().st_uid != os.getuid()
    or root.stat().st_mode & 0o777 != 0o700
    or pathlib.Path.cwd() != root
    or os.getuid() == 0
):
    raise SystemExit("Private isolated QA root required")
state = root / "tcp-fault"
if state.is_symlink() or state.stat().st_mode & 0o777 != 0o700:
    raise SystemExit("Private relay state required")
upstream = int(sys.argv[1])
direction = sys.argv[2]
if direction not in ("upload", "download") or not 1 <= upstream <= 65535:
    raise SystemExit("Invalid upstream port")
os.umask(0o077)

THRESHOLD = 65536
BLACKOUT = 2.0
writers = set()
cut_at = None
received_after = 0
connections = 0
forwarded_total = {"up": 0, "down": 0}
armed_bytes = 0
cut_count = 0


def record(name, value):
    temp = state / (name + ".tmp")
    temp.write_text(str(value))
    temp.replace(state / name)


async def bridge(reader, writer):
    global cut_at, received_after, connections, armed_bytes
    if cut_at is not None and time.monotonic() - cut_at < BLACKOUT:
        writer.transport.abort()
        return
    remote = None
    writers.add(writer)
    try:
        upstream_reader, remote = await asyncio.wait_for(
            asyncio.open_connection("127.0.0.1", upstream), timeout=5
        )
        writers.add(remote)
        connections += 1
        record("connections", connections)

        async def pump(source, dest, downstream):
            global cut_at, received_after, armed_bytes, cut_count
            key = "down" if downstream else "up"
            selected = downstream == (direction == "download")
            while data := await source.read(16384):
                if cut_at is not None and time.monotonic() - cut_at < BLACKOUT:
                    return
                dest.write(data)
                await dest.drain()
                forwarded_total[key] += len(data)
                record("forwarded-" + key, forwarded_total[key])
                if selected and (cut_at is None or time.monotonic() - cut_at >= BLACKOUT) and (state / "armed").exists():
                    armed_bytes += len(data)
                    if armed_bytes >= THRESHOLD:
                        # Count only bytes actually forwarded before aborting sockets.
                        (state / "armed").unlink()
                        cut_count += 1
                        record("cut-count", cut_count)
                        received_after = 0
                        (state / "recovered").unlink(missing_ok=True)
                        cut_at = time.monotonic()
                        record("cut", armed_bytes)
                        armed_bytes = 0
                        record("cut-connections", connections)
                        for active in tuple(writers):
                            active.transport.abort()
                        return
                elif selected and cut_at is not None and time.monotonic() - cut_at >= BLACKOUT:
                    received_after += len(data)
                    if received_after >= THRESHOLD and not (state / "recovered").exists():
                        record("recovered", received_after)

        tasks = [
            asyncio.create_task(pump(reader, remote, False)),
            asyncio.create_task(pump(upstream_reader, writer, True)),
        ]
        await asyncio.wait(tasks, return_when=asyncio.FIRST_COMPLETED)
        for task in tasks:
            task.cancel()
        await asyncio.gather(*tasks, return_exceptions=True)
    except (OSError, asyncio.TimeoutError):
        pass
    finally:
        for active in (writer, remote):
            if active is not None:
                writers.discard(active)
                active.close()


async def main():
    parent = os.getppid()
    server = await asyncio.start_server(bridge, "127.0.0.1", 0)
    record("port", server.sockets[0].getsockname()[1])
    async with server:
        while os.getppid() == parent and parent != 1 and state.is_dir():
            await asyncio.sleep(0.25)


asyncio.run(main())
