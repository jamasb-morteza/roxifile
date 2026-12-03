#!/usr/bin/env python3
"""Reject incomplete or unmatched live QoS evidence; never infer playback QoS."""
import argparse
import collections
import json
import math
import re
import statistics
import subprocess
import sys
from pathlib import Path

MODES = ("sequential", "fixed", "adaptive", "adaptive-v2")
LOADS = ("idle", "music")
OFFSETS = [512 * 1024, 1536 * 1024, 2560 * 1024]


def require(condition, message):
    if not condition:
        raise ValueError(message)


def record(path, prefix):
    records = [json.loads(line[len(prefix):]) for line in path.read_text(errors="replace").splitlines() if line.startswith(prefix)]
    require(len(records) == 1, f"{path.name}: expected one {prefix.strip()} record")
    return records[0]

def optional_record(path, marker, prefix):
    records = [json.loads(line[len(prefix):]) for line in path.read_text(errors="replace").splitlines() if line.startswith(marker)]
    require(len(records) <= 1, f"{path.name}: duplicate {marker.strip()} record")
    return records[0] if records else None


def digest(value):
    return isinstance(value, str) and re.fullmatch(r"[a-f0-9]{64}", value)


def interval(value):
    start, end = value["started_ns"], value["ended_ns"]
    require(isinstance(start, int) and isinstance(end, int) and 0 < start <= end, "invalid monotonic interval")
    return start, end


def overlap(a, b):
    return max(0, min(a[1], b[1]) - max(a[0], b[0]))


def percentile(values, p):
    return sorted(values)[math.ceil(len(values) * p) - 1] if values else None


def load_trial(path, dc):
    subprocess.run([sys.executable, str(Path(__file__).with_name("verify-tus-concurrency-run.py")), str(path), str(dc)], check=True, stdout=subprocess.DEVNULL)
    forward = record(path, "QA LARGE FORWARD ")
    legacy = optional_record(path, "QA AB LEGACY {", "QA AB LEGACY ")
    legacy_skipped = optional_record(path, "QA AB LEGACY SKIPPED ", "QA AB LEGACY SKIPPED ")
    require((legacy is None) != (legacy_skipped is None), "missing or ambiguous legacy baseline status")
    qos = record(path, "QA MUSIC QOS ")
    mode, load = qos["mode"], qos["load"]
    require(mode in MODES and load in LOADS, "unknown workload")
    require(forward["bytes"] == 10 * 1024 * 1024 and qos["source_sha256"] == forward["source_sha256"] and digest(qos["source_sha256"]), "payload mismatch")
    cap = 1 if mode == "sequential" else 4
    require(forward["parallel_parts"] == cap, "wrong configured width")
    bounds = (qos["forward_started_ns"], qos["forward_ended_ns"])
    require(bounds[0] < bounds[1] and qos["windows"], "missing forward windows")
    calls = []
    accepted_calls = 0
    previous_end = bounds[0]
    peak_inflight = 0
    pressured_widths = []
    music_signal_caps = []
    post_pressure_widths = []
    widths = []
    for window in qos["windows"]:
        start, end = interval(window)
        require(previous_end <= start <= end <= bounds[1], "overlapping or out-of-bounds parent windows")
        previous_end = end
        require(window["parts"] == len(window["calls"]) and 0 <= window["peak_inflight"] <= window["parts"] <= cap, "invalid window counts")
        widths.append(window["parts"])
        peak_inflight = max(peak_inflight, window["peak_inflight"])
        if window["music_at_admission"] is True:
            pressured_widths.append(window["parts"])
            if mode == "adaptive":
                require(window["parts"] <= 1, "adaptive music admission exceeded width 1")
            elif mode == "adaptive-v2":
                signal_cap = window.get("music_signal_cap")
                require(type(signal_cap) is int and signal_cap in (1, 2), "missing V2 music signal")
                require(window["parts"] <= signal_cap, "V2 music admission exceeded signal cap")
                music_signal_caps.append(signal_cap)
        elif window["music_at_admission"] is False and pressured_widths:
            post_pressure_widths.append(window["parts"])
        for call in window["calls"]:
            span = interval(call)
            require(start <= span[0] <= span[1] <= end, "RPC outside window")
            require(isinstance(call["success"], bool), "missing RPC outcome")
            accepted_calls += int(call["success"])
            calls.append(span)
    require(accepted_calls >= forward["bytes"] // (512 * 1024), "insufficient successful RPC observations")
    metrics = {}
    ranges = qos["ranges"]
    require(set(ranges) == {"baseline", "mixed", "recovered"}, "unknown range phases")
    if load == "music":
        require(qos["audio_document_dc"] == dc, "audio DC mismatch")
        hashes = {}
        baseline_ttfb = {}
        for phase in ("baseline", "mixed", "recovered"):
            samples = ranges[phase]
            require([s["offset"] for s in samples] == OFFSETS, f"missing {phase} ranges")
            eligible = []
            max_overlap_ms = 0.0
            normalized = []
            for sample in samples:
                span = interval(sample)
                require(span[0] <= sample["first_ns"] <= span[1] and sample["bytes"] == 65536 and digest(sample["sha256"]), "invalid audio sample")
                require(hashes.setdefault(sample["offset"], sample["sha256"]) == sample["sha256"], "audio digest mismatch")
                require(abs(sample["ttfb_ms"] - (sample["first_ns"] - span[0]) / 1e6) <= .001 and abs(sample["total_ms"] - (span[1] - span[0]) / 1e6) <= .001, "inconsistent range timing")
                if phase == "baseline":
                    baseline_ttfb[sample["offset"]] = sample["ttfb_ms"]
                    require(span[1] <= bounds[0], "baseline not idle")
                elif phase == "recovered":
                    require(span[0] >= bounds[1], "recovered sample overlaps upload")
                overlap_ms = max((overlap(span, call) for call in calls), default=0) / 1e6
                max_overlap_ms = max(max_overlap_ms, overlap_ms)
                if phase != "mixed" or overlap_ms > 0:
                    eligible.append(sample["ttfb_ms"])
                    if baseline_ttfb[sample["offset"]] > 0:
                        normalized.append(sample["ttfb_ms"] / baseline_ttfb[sample["offset"]])
            require(eligible, f"no eligible {phase} ranges")
            metrics[phase] = {"samples": len(eligible), "ttfb_p50_ms": statistics.median(eligible), "ttfb_p95_ms": percentile(eligible, .95), "max_single_call_overlap_ms": max_overlap_ms, "median_matched_baseline_ratio": statistics.median(normalized) if normalized else None}
        require(mode not in ("adaptive", "adaptive-v2") or bool(pressured_widths), "no adaptive music admission observed")
        if qos.get("audio_pattern") == "distinct-pcm-v2" or mode == "adaptive-v2":
            require(qos.get("audio_pattern") == "distinct-pcm-v2" and len(set(hashes.values())) == len(OFFSETS), "audio offsets are not distinguishable")
    else:
        require(all(not samples for samples in ranges.values()) and qos["audio_document_dc"] is None, "idle trial included audio")
    if legacy is not None:
        require(legacy.get("authorized_dc") == dc and legacy.get("document_dc") == dc
                and legacy.get("source_sha256") == forward["source_sha256"]
                and legacy.get("bytes") == forward["bytes"] and legacy.get("sha256") is True,
                "legacy baseline is not same-payload and same-DC verified")
        legacy_ratio = forward["bytes_per_second"] / legacy["bytes_per_second"]
    else:
        require(legacy_skipped.get("reason") and legacy_skipped.get("reason") == "MadelineProto legacy uploader uses a different authorized session DC.",
                "invalid reason for skipped legacy baseline")
        legacy_ratio = None
    return {"mode": mode, "load": load, "dc": dc, "source_sha256": qos["source_sha256"],
            "throughput_bytes_per_second": forward["bytes_per_second"],
            "legacy_ratio": legacy_ratio, "legacy_comparison_available": legacy_ratio is not None,
            "legacy_skip_reason": legacy_skipped.get("reason") if legacy_skipped else None,
            "generation": forward["generation"], "retry_transitions": forward["retry_transitions"],
            "peak_backlog_bytes": forward["peak_backlog_bytes"],
            "daemon_rss_bytes": forward["sampled_daemon_rss_peak_bytes"],
            "caller_rss_bytes": forward["sampled_caller_rss_bytes"],
            "widths": widths, "peak_inflight": peak_inflight, "accepted_calls": accepted_calls, "music_admission_widths": pressured_widths,
            "post_pressure_widths": post_pressure_widths, "music_signal_caps": music_signal_caps,
            "part_call_p95_ms": percentile([(end-start)/1e6 for start, end in calls], .95),
            "ranges": metrics,
            "audio_hashes": {str(k): v for k, v in hashes.items()} if load == "music" else {},
            "log": path.name}


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--dc", type=int, choices=(2, 4), default=2)
    pilot_group = parser.add_mutually_exclusive_group()
    pilot_group.add_argument("--pilot", action="store_true")
    pilot_group.add_argument("--pilot-v2", action="store_true")
    parser.add_argument("--single", action="store_true")
    parser.add_argument("--output", type=Path)
    parser.add_argument("logs", nargs="+", type=Path)
    args = parser.parse_args()
    trials = [load_trial(path, args.dc) for path in args.logs]
    require(len({t["source_sha256"] for t in trials}) == 1, "different source payloads")
    audio = [t["audio_hashes"] for t in trials if t["load"] == "music"]
    require(not audio or all(h == audio[0] for h in audio), "different audio payloads")
    if args.single:
        require(len(trials) == 1 and not args.output and not args.pilot and not args.pilot_v2, "invalid single mode")
        print(json.dumps(trials[0], sort_keys=True))
        return
    expected = collections.Counter({(m, l): 2 for m in MODES for l in LOADS})
    if args.pilot:
        expected = collections.Counter({("fixed", "music"): 1, ("adaptive", "music"): 1})
    if args.pilot_v2:
        expected = collections.Counter({("adaptive", "music"): 1, ("adaptive-v2", "music"): 1})
    require(collections.Counter((t["mode"], t["load"]) for t in trials) == expected, "incomplete matrix")
    require(args.output is not None, "output path required")
    groups = {}
    for mode, load in expected:
        subset = [t for t in trials if t["mode"] == mode and t["load"] == load]
        groups[f"{mode}-{load}"] = {
            "mean_throughput_bytes_per_second": statistics.mean(t["throughput_bytes_per_second"] for t in subset),
            "legacy_ratios": [t["legacy_ratio"] for t in subset],
            "legacy_comparison_available": all(t["legacy_comparison_available"] for t in subset),
            "mixed_ttfb_p95_per_trial_ms": [t["ranges"]["mixed"]["ttfb_p95_ms"] for t in subset if load == "music"],
            "mixed_baseline_ratios_per_trial": [t["ranges"]["mixed"]["median_matched_baseline_ratio"] for t in subset if load == "music"],
        }
    report = {"groups": groups, "scope": "pilot-v2" if args.pilot_v2 else ("pilot" if args.pilot else "repeated-matrix"), "release_gate": "open", "browser_playback_measured": False, "trials": trials}
    with args.output.open("x") as f:
        json.dump(report, f, indent=2)
        f.write("\n")
    print(json.dumps({"scope": report["scope"], "trials": len(trials), "release_gate": "open"}))


if __name__ == "__main__":
    try:
        main()
    except (ValueError, KeyError, TypeError, ZeroDivisionError, subprocess.CalledProcessError) as error:
        raise SystemExit(f"QoS evidence rejected: {error}")
