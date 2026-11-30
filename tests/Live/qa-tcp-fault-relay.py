"""QA-only loopback relay; intentionally drops one live download connection."""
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
if not 1 <= upstream <= 65535:
    raise SystemExit("Invalid upstream port")
os.umask(0o077)

THRESHOLD = 65536
BLACKOUT = 2.0
writers = set()
cut_at = None
received_after = 0


def record(name, value):
    temp = state / (name + ".tmp")
    temp.write_text(str(value))
    temp.replace(state / name)


async def bridge(reader, writer):
    global cut_at, received_after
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

        async def pump(source, dest, downstream):
            global cut_at, received_after
            forwarded = 0
            while data := await source.read(16384):
                if downstream and cut_at is None and (state / "armed").exists():
                    forwarded += len(data)
                    if forwarded >= THRESHOLD:
                        # Some real downstream payload has already been forwarded.
                        # Abort the active TCP sockets, not the shared proxy.
                        cut_at = time.monotonic()
                        record("cut", forwarded)
                        for active in tuple(writers):
                            active.transport.abort()
                        return
                elif downstream:
                    forwarded = 0
                dest.write(data)
                await dest.drain()
                if downstream and cut_at is not None and time.monotonic() - cut_at >= BLACKOUT:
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
