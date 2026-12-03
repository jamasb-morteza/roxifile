#!/usr/bin/env python3
"""Summarize private paired real-Telegram concurrency QA logs."""
import argparse
import json
import math
from statistics import median
from pathlib import Path
import sys


def read_record(line: str, prefix: str):
    if not line.startswith(prefix):
        return None
    return json.loads(line[len(prefix):])


def percentile(values, percentile):
    values = sorted(values)
    if not values:
        return None
    return values[math.ceil(len(values) * percentile) - 1]


def summarize(path: Path, dc=2):
    content = path.read_text(errors="replace")
    legacy = None
    legacy_skipped = None
    routing = None
    forward = None
    verification = None
    samples = []
    for line in content.splitlines():
        item = read_record(line, "QA AB LEGACY ") if line.startswith("QA AB LEGACY {") else None
        if item is not None:
            legacy = item
        item = read_record(line, "QA AB LEGACY SKIPPED ")
        if item is not None:
            legacy_skipped = item
        item = read_record(line, "QA DC ROUTING ")
        if item is not None:
            routing = item
        item = read_record(line, "QA LARGE FORWARD ")
        if item is not None:
            forward = item
        item = read_record(line, "QA LARGE VERIFIED ")
        if item is not None:
            verification = item
        item = read_record(line, "QA PART TIMING ")
        if item is not None:
            phase = "part_rpc_ipc" if item.get("scope") == "personal_window_transport" else "payload_rpc_ipc"
            if item.get("scope") in ("personal_window_transport", "personal_transport"):
                samples.extend(item.get("samples_ms", {}).get(phase, {}).get("values_ms", []))
    if forward is None or routing is None:
        raise SystemExit(f"Missing successful benchmark record in {path}")
    if routing.get("authorized_session_dc") != dc or routing.get("file_part_dc") != dc or abs(int(forward.get("telegram_dc", 0))) != dc:
        raise SystemExit(f"File-part RPC did not stay on DC{dc} in {path}")
    if not forward.get("source_sha256"):
        raise SystemExit(f"Missing deterministic source digest in {path}")
    if not verification or verification.get("bytes") != forward.get("bytes") or not all(
        verification.get(key) is True for key in ("sha256", "decrypt", "cleanup")
    ):
        raise SystemExit(f"Missing successful remote hash/decryption/cleanup verification in {path}")
    if not legacy or legacy.get("authorized_dc") != dc or legacy.get("document_dc") != dc or legacy.get("source_sha256") != forward["source_sha256"] or legacy.get("bytes") != forward["bytes"] or legacy.get("sha256") is not True:
        raise SystemExit(f"Missing same-payload same-DC verified legacy baseline in {path}")
    if not samples:
        raise SystemExit(f"Missing part RPC samples in {path}")
    return {
        "log": path.name,
        "width": forward["parallel_parts"],
        "bytes": forward["bytes"],
        "source_sha256": forward["source_sha256"],
        "telegram_dc": abs(int(forward["telegram_dc"])),
        "authorized_session_dc": routing["authorized_session_dc"],
        "legacy_baseline": legacy if legacy is not None else None,
        "legacy_skip_reason": legacy_skipped.get("reason") if legacy_skipped else None,
        "tus_forward_seconds": forward["forward_seconds"],
        "tus_end_to_end_seconds": forward["end_to_end_seconds"],
        "tus_bytes_per_second": forward["bytes_per_second"],
        "part_rpc_samples": len(samples),
        "part_rpc_p50_ms": percentile(samples, 0.50),
        "part_rpc_p95_ms": percentile(samples, 0.95),
        "part_rpc_max_ms": max(samples) if samples else None,
        "php_peak_bytes": forward["php_peak_bytes"],
        "caller_rss_peak_bytes": forward["sampled_caller_rss_bytes"],
        "daemon_rss_sampled_peak_bytes": forward["sampled_daemon_rss_peak_bytes"],
        "proxy_tcp_sampled_peak": forward["sampled_daemon_proxy_tcp_peak"],
        "peak_backlog_bytes": forward["peak_backlog_bytes"],
        "spool_allocated_bytes": forward["spool_allocated_bytes"],
        "max_part_attempts_seen": forward["max_part_attempts_seen"],
        "retry_transitions": forward["retry_transitions"],
        "retry_kinds": forward["retry_kinds"],
        "sha256_verified": True,
        "decryption_verified": True,
        "cleanup_verified": True,
    }


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--dc", type=int, choices=[2, 4], default=2)
    parser.add_argument("output", type=Path)
    parser.add_argument("logs", nargs="+", type=Path)
    args = parser.parse_args()
    output = args.output
    runs = [summarize(item, args.dc) for item in args.logs]
    if sorted(run["width"] for run in runs) != [1, 1, 2, 2, 4, 4, 8, 8]:
        raise SystemExit("Matrix requires two trials of each width 1/2/4/8.")
    if any(run["bytes"] != 10 * 1024 * 1024 for run in runs):
        raise SystemExit("Matrix requires 10 MiB in every trial.")
    digests = {item["source_sha256"] for item in runs}
    dcs = {item["telegram_dc"] for item in runs}
    if len(digests) != 1:
        raise SystemExit("Paired source payload digest differs between trials.")
    if dcs != {args.dc}:
        raise SystemExit(f"All TUS file-part RPCs must remain on DC{args.dc}.")
    sequential = [run["tus_bytes_per_second"] for run in runs if run["width"] == 1]
    if len(sequential) < 2:
        raise SystemExit("Need at least two sequential width-1 trials for a paired baseline.")
    baseline = median(sequential)
    for run in runs:
        run["sequential_width1_baseline_bytes_per_second"] = baseline
        run["throughput_vs_sequential_percent"] = round(100 * run["tus_bytes_per_second"] / baseline, 2)
        legacy = run["legacy_baseline"]
        run["throughput_vs_legacy_percent"] = (
            round(100 * run["tus_bytes_per_second"] / legacy["bytes_per_second"], 2)
            if legacy and legacy.get("authorized_dc") == run["telegram_dc"] and legacy.get("sha256") is True
            else None
        )
    report = {
        "fixture": f"10 MiB deterministic encrypted TUS source; same dedicated account, same DC{args.dc} file-part route",
        "runs": runs,
        "paired_source": next(iter(digests)),
        "file_part_dc": args.dc,
        "authorized_session_dc": sorted({run["authorized_session_dc"] for run in runs}),
        "sequential_width1_baseline_bytes_per_second": baseline,
        "legacy_comparison": "Verified legacy document and source digest on the explicitly selected authorized QA DC.",
        "legacy_target_percent": 90,
        "legacy_target_pass_by_width": {
            str(width): (
                all(run["throughput_vs_legacy_percent"] >= 90 for run in runs if run["width"] == width)
                if all(run["throughput_vs_legacy_percent"] is not None for run in runs if run["width"] == width)
                else None
            )
            for width in sorted({run["width"] for run in runs})
        },
        "note": "Sequential comparison is diagnostic only; no substitute for the legacy release gate. RPC latency samples include failures.",
    }
    output.write_text(json.dumps(report, indent=2) + "\n")
    output.chmod(0o600)
    print(json.dumps(report, indent=2))


if __name__ == "__main__":
    main()
