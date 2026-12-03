#!/usr/bin/env python3
"""Synthetic report validation only; does not launch Telegram."""
import importlib.util
import json
import tempfile
import unittest
from pathlib import Path

spec = importlib.util.spec_from_file_location("qos", Path(__file__).with_name("summarize-tus-music-qos.py"))
qos = importlib.util.module_from_spec(spec)
spec.loader.exec_module(qos)


class ReportTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.path = Path(self.temp.name) / "trial.log"
        digest = "a" * 64
        size = 10 * 1024 * 1024
        self.routing = {"authorized_session_dc": 4, "file_part_dc": 4}
        self.forward = {"bytes": size, "telegram_dc": -4, "source_sha256": digest,
                        "parallel_parts": 4, "bytes_per_second": 500000, "generation": 1,
                        "retry_transitions": 0, "peak_backlog_bytes": size,
                        "sampled_daemon_rss_peak_bytes": 10000000, "sampled_caller_rss_bytes": 10000000}
        self.legacy = {"authorized_dc": 4, "document_dc": 4, "source_sha256": digest,
                       "bytes": size, "bytes_per_second": 600000, "sha256": True}
        self.verified = {"bytes": size, "sha256": True, "decrypt": True, "cleanup": True}
        self.report = {"mode": "adaptive", "load": "music", "source_sha256": digest,
                       "audio_document_dc": 4, "forward_started_ns": 10_000_000_000,
                       "forward_ended_ns": 20_000_000_000, "windows": [{
                           "started_ns": 11_000_000_000, "ended_ns": 19_000_000_000,
                           "parts": 1, "peak_inflight": 1, "music_at_admission": True,
                           "calls": [{"started_ns": 12_000_000_000, "ended_ns": 18_000_000_000, "success": True}]
                       }], "ranges": {}}
        # 20 successful part calls required for the 10 MiB fixture.
        window = self.report["windows"][0]
        window["started_ns"] = 10_000_000_000
        window["ended_ns"] = 10_300_000_000
        window["calls"][0].update(started_ns=10_050_000_000, ended_ns=10_250_000_000)
        for i in range(1, 20):
            start = 10_000_000_000 + i * 400_000_000
            self.report["windows"].append({
                "started_ns": start, "ended_ns": start + 300_000_000,
                "parts": 1, "peak_inflight": 1, "music_at_admission": True,
                "calls": [{"started_ns": start + 50_000_000, "ended_ns": start + 250_000_000, "success": True}]
            })
        for phase, base in (("baseline", 1_000_000_000), ("mixed", 12_000_000_000), ("recovered", 21_000_000_000)):
            self.report["ranges"][phase] = [
                {"offset": offset, "started_ns": base + i * 1_000_000_000,
                 "first_ns": base + i * 1_000_000_000 + 200_000_000,
                 "ended_ns": base + i * 1_000_000_000 + 300_000_000,
                 "sha256": digest, "bytes": 65536, "ttfb_ms": 200.0, "total_ms": 300.0}
                for i, offset in enumerate(qos.OFFSETS)
            ]

    def run_trial(self, dc=4):
        records = [("QA DC ROUTING ", self.routing), ("QA LARGE FORWARD ", self.forward)]
        if self.legacy is not None:
            records.append(("QA AB LEGACY ", self.legacy))
        else:
            records.append(("QA AB LEGACY SKIPPED ", {"reason": "MadelineProto legacy uploader uses a different authorized session DC."}))
        records.extend([("QA LARGE VERIFIED ", self.verified), ("QA MUSIC QOS ", self.report)])
        self.path.write_text("".join(prefix + json.dumps(value) + "\n" for prefix, value in records))
        return qos.load_trial(self.path, dc)

    def test_valid(self):
        result = self.run_trial()
        self.assertEqual(result["ranges"]["mixed"]["samples"], 3)
        self.assertEqual(result["ranges"]["mixed"]["median_matched_baseline_ratio"], 1.0)


    def test_dc2_media_route_with_auth_on_dc4_skips_unpaired_legacy(self):
        self.routing = {"authorized_session_dc": 4, "file_part_dc": 2}
        self.forward["telegram_dc"] = -2
        self.report["audio_document_dc"] = 2
        self.legacy = None
        result = self.run_trial(dc=2)
        self.assertIsNone(result["legacy_ratio"])
        self.assertFalse(result["legacy_comparison_available"])
        self.assertIn("different authorized session DC", result["legacy_skip_reason"])

    def test_music_over_admission_rejected(self):
        window = self.report["windows"][0]
        window["parts"] = 2
        window["calls"] *= 2
        with self.assertRaisesRegex(ValueError, "exceeded width"):
            self.run_trial()

    def test_no_overlap_rejected(self):
        for i, sample in enumerate(self.report["ranges"]["mixed"]):
            start = 18_000_000_000 + i * 400_000_000
            sample.update(started_ns=start, first_ns=start+200_000_000, ended_ns=start+300_000_000)
        with self.assertRaisesRegex(ValueError, "no eligible mixed"):
            self.run_trial()

    def test_missing_part_observations_rejected(self):
        self.report["windows"].pop()
        with self.assertRaisesRegex(ValueError, "insufficient successful RPC"):
            self.run_trial()

    def test_v2_signal_cap_and_distinct_ranges(self):
        self.report["mode"] = "adaptive-v2"
        self.report["audio_pattern"] = "distinct-pcm-v2"
        for phase in self.report["ranges"].values():
            for i, sample in enumerate(phase):
                sample["sha256"] = str(i+1) * 64
        for window in self.report["windows"]:
            window["music_signal_cap"] = 1
        self.assertEqual(self.run_trial()["music_signal_caps"], [1]*20)
        window = self.report["windows"][0]
        window["parts"] = 2
        window["calls"] *= 2
        with self.assertRaisesRegex(ValueError, "exceeded signal cap"):
            self.run_trial()
        window["music_signal_cap"] = 2
        self.assertEqual(self.run_trial()["music_admission_widths"][0], 2)

    def test_v2_rejects_indistinguishable_audio(self):
        self.report["mode"] = "adaptive-v2"
        self.report["audio_pattern"] = "distinct-pcm-v2"
        for window in self.report["windows"]:
            window["music_signal_cap"] = 2
        with self.assertRaisesRegex(ValueError, "not distinguishable"):
            self.run_trial()

    def test_wrong_range_digest_rejected(self):
        self.report["ranges"]["mixed"][0]["sha256"] = "b" * 64
        with self.assertRaisesRegex(ValueError, "audio digest mismatch"):
            self.run_trial()

    def test_invalid_timing_rejected(self):
        self.report["ranges"]["mixed"][0]["ttfb_ms"] = 1
        with self.assertRaisesRegex(ValueError, "inconsistent range timing"):
            self.run_trial()

    def test_wrong_audio_dc_rejected(self):
        self.report["audio_document_dc"] = 2
        with self.assertRaisesRegex(ValueError, "audio DC mismatch"):
            self.run_trial()


if __name__ == "__main__":
    unittest.main()
