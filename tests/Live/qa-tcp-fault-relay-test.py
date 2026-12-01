"""Loopback-only verification of the fault relay, without Telegram or credentials."""
import os
import pathlib
import re
import socket
import socketserver
import subprocess
import sys
import tempfile
import threading
import time
import unittest

RELAY = pathlib.Path(__file__).with_name("qa-tcp-fault-relay.py").resolve()


class Handler(socketserver.BaseRequestHandler):
    def handle(self):
        try:
            while data := self.request.recv(16384):
                self.request.sendall(data)
        except OSError:
            pass


class EchoServer(socketserver.ThreadingTCPServer):
    daemon_threads = True


class FaultRelayTest(unittest.TestCase):
    def wait_for(self, predicate, timeout=5):
        deadline = time.monotonic() + timeout
        while time.monotonic() < deadline:
            if predicate():
                return
            time.sleep(0.02)
        self.fail("Timed out waiting for relay evidence")

    def exchange(self, port, payload):
        with socket.create_connection(("127.0.0.1", port), timeout=3) as client:
            client.sendall(payload)
            response = bytearray()
            while len(response) < len(payload):
                chunk = client.recv(min(65536, len(payload) - len(response)))
                if not chunk:
                    break
                response.extend(chunk)
            return bytes(response)

    def verify_direction(self, direction):
        # Match the launcher’s mktemp naming contract. Python tempfile
        # may generate underscores, which the production QA guard rejects.
        temporary = tempfile.TemporaryDirectory(prefix="roxifile-sharing-qa.", dir="/tmp")
        while not re.fullmatch(r"/tmp/roxifile-sharing-qa\.[A-Za-z0-9]{8}", temporary.name):
            temporary.cleanup()
            temporary = tempfile.TemporaryDirectory(prefix="roxifile-sharing-qa.", dir="/tmp")
        with temporary as name:
            root = pathlib.Path(name)
            state = root / "tcp-fault"
            state.mkdir(mode=0o700)
            with EchoServer(("127.0.0.1", 0), Handler) as upstream:
                thread = threading.Thread(target=upstream.serve_forever, daemon=True)
                thread.start()
                try:
                    env = {"PATH": os.environ["PATH"], "ROXI_SHARING_QA_ROOT": name}
                    with subprocess.Popen(
                        [sys.executable, str(RELAY), str(upstream.server_address[1]), direction],
                        cwd=root,
                        env=env,
                        stdout=subprocess.DEVNULL,
                        stderr=None,
                    ) as process:
                        try:
                            self.wait_for(lambda: (state / "port").is_file())
                            port = int((state / "port").read_text())
                            self.assertEqual(self.exchange(port, b"ready"), b"ready")
                            self.wait_for(lambda: (state / "forwarded-down").is_file() and (state / "forwarded-up").is_file())
                            self.assertEqual(int((state / "connections").read_text()), 1)
                            self.assertGreater(int((state / "forwarded-up").read_text()), 0)
                            self.assertGreater(int((state / "forwarded-down").read_text()), 0)
                            (state / "armed").touch()
                            payload = b"x" * (256 * 1024)
                            try:
                                response = self.exchange(port, payload)
                            except (ConnectionResetError, BrokenPipeError):
                                response = b""
                            self.assertLess(len(response), len(payload))
                            self.wait_for(lambda: (state / "cut").is_file())
                            self.assertGreaterEqual(int((state / "cut").read_text()), 65536)
                            self.assertFalse((state / "recovered").exists())
                            time.sleep(2.1)
                            self.assertEqual(self.exchange(port, payload), payload)
                            self.wait_for(lambda: (state / "recovered").is_file())
                            self.assertGreaterEqual(int((state / "recovered").read_text()), 65536)
                            self.assertGreater(
                                int((state / "connections").read_text()),
                                int((state / "cut-connections").read_text()),
                            )
                            # Exactly one cut: subsequent transfers stay intact.
                            self.assertEqual(self.exchange(port, payload), payload)
                        finally:
                            process.terminate()
                            process.wait(timeout=5)
                finally:
                    upstream.shutdown()
                    thread.join(timeout=3)

    def test_download_interruption(self):
        self.verify_direction("download")

    def test_upload_interruption(self):
        self.verify_direction("upload")


if __name__ == "__main__":
    unittest.main()
