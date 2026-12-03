#!/usr/bin/env python3
import json
import sys

if len(sys.argv) not in (2, 3) or (len(sys.argv) == 3 and sys.argv[2] not in ("2", "4")):
    raise SystemExit("usage: verify-tus-concurrency-run.py LOG [2|4]")
dc = int(sys.argv[2]) if len(sys.argv) == 3 else 2
forward = routing = verification = legacy = None
for line in open(sys.argv[1], errors="replace"):
    if line.startswith("QA LARGE FORWARD "):
        forward = json.loads(line[len("QA LARGE FORWARD "):])
    elif line.startswith("QA DC ROUTING "):
        routing = json.loads(line[len("QA DC ROUTING "):])
    elif line.startswith("QA AB LEGACY {"):
        legacy = json.loads(line[len("QA AB LEGACY "):])
    elif line.startswith("QA LARGE VERIFIED "):
        verification = json.loads(line[len("QA LARGE VERIFIED "):])
if not routing or not forward or not forward.get("source_sha256"):
    raise SystemExit("Missing completed benchmark record")
if routing.get("authorized_session_dc") != dc or routing.get("file_part_dc") != dc or abs(int(forward.get("telegram_dc", 0))) != dc:
    raise SystemExit(f"File-part RPC did not stay on DC{dc}")
if not verification or verification.get("bytes") != forward.get("bytes") or not all(
    verification.get(key) is True for key in ("sha256", "decrypt", "cleanup")
):
    raise SystemExit("Missing successful remote verification")
if not legacy or legacy.get("authorized_dc") != dc or legacy.get("document_dc") != dc or legacy.get("source_sha256") != forward["source_sha256"] or legacy.get("bytes") != forward["bytes"] or legacy.get("sha256") is not True:
    raise SystemExit("Missing same-payload same-DC verified legacy baseline")
print(forward["source_sha256"], abs(int(forward["telegram_dc"])))
