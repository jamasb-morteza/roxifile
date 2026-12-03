#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
dc=2
preflight_only=0
for arg in "$@"; do
    case "$arg" in
        --dc=2|--dc=4) dc="${arg#--dc=}" ;;
        --preflight-only) preflight_only=1 ;;
        *) echo "Usage: $0 [--dc=2|--dc=4] [--preflight-only]" >&2; exit 2 ;;
    esac
done
# Explicit QA-only selection. Default remains DC2; never read production .env.
export ROXI_QA_EXPECTED_DC="$dc"
state="$HOME/.local/share/roxifile-sharing-qa"
if [[ ! -f "$state/config.json" || ! -f "$state/session/safe.php" || -e "$state/pending.json" || -L "$state/pending.json" ]]; then
    echo "Dedicated QA session missing or unresolved publication journal; refusing benchmark." >&2
    exit 1
fi
if [[ "$(cat "$state/session.roxi-activity" 2>/dev/null || true)" != clean ]]; then
    echo "Dedicated QA session is not marked clean; refusing benchmark." >&2
    exit 1
fi
# Keep this lock in the matrix supervisor only; never inherit it in an IPC daemon.
exec 9>"$state/benchmark-matrix.lock"
if ! flock -n 9; then
    echo "Another RoxiFile concurrency matrix is running." >&2
    exit 1
fi
if ! flock -n "$state/qa.lock" true; then
    echo "Another live QA test owns the dedicated session." >&2
    exit 1
fi
if ! flock -n "$state/session.roxi-owner.lock" true; then
    echo "Dedicated MTProto session owner lock is busy." >&2
    exit 1
fi
umask 077
out="$state/benchmarks"
mkdir -p "$out"
chmod 700 "$out"
stamp="$(date -u +%Y%m%dT%H%M%SZ)"
preflight="$out/$stamp-dc$dc-preflight.log"
echo "Checking authenticated QA DC before any benchmark payload."
if ! ROXI_QA_MEDIA_DC="DC $dc" ROXI_QA_REQUIRE_PAIRED_DC=1 \
    ./tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=qa-transport-verify >"$preflight" 2>&1 9>&-; then
    grep -E '^QA DC ROUTING |QA paired benchmark refused' "$preflight" || true
    echo "DC$dc preflight failed. No benchmark upload started. Private log: $preflight" >&2
    exit 1
fi
grep -E '^QA DC ROUTING |^QA PAIRED DC PREFLIGHT PASSED' "$preflight"
if (( preflight_only )); then
    exit 0
fi
# A valid login DC is necessary but not sufficient: verify a small
# real end-to-end file transfer before the larger repeated matrix.
canary="$out/$stamp-dc$dc-canary.log"
if ! ROXI_QA_MEDIA_DC="DC $dc" ROXI_QA_REQUIRE_PAIRED_DC=1 \
    ./tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=pipeline-ab-parallel-2 >"$canary" 2>&1 9>&-; then
    echo "DC$dc transfer canary failed. Matrix not started. Private log: $canary" >&2
    exit 1
fi
python3 tests/Live/verify-tus-concurrency-run.py "$canary" "$dc" >/dev/null
if [[ -e "$state/pending.json" || -L "$state/pending.json" || "$(cat "$state/session.roxi-activity" 2>/dev/null || true)" != clean ]]; then
    echo "QA canary did not return to a clean state." >&2
    exit 1
fi
seed="$(openssl rand -hex 32)"
logs=()
index=0
paired_digest=""
paired_dc=""
# Alternate widths to reduce time-of-day/network drift. Each run has its own
# same-payload TUS sequential baseline and parallel trials on the explicit QA media route.
for width in 1 4 2 8 8 2 4 1; do
    index=$((index + 1))
    log="$out/$stamp-dc$dc-10mib-width-$width-$(printf '%02d' "$index").log"
    logs+=("$log")
    echo "Starting paired 10 MiB DC$dc TUS benchmark, width=$width"
    if ! ROXI_QA_MEDIA_DC="DC $dc" ROXI_QA_REQUIRE_PAIRED_DC=1 ROXI_QA_PART_TIMING=1 ROXI_QA_PART_TIMING_OUTPUT=1 ROXI_QA_BENCHMARK_SEED="$seed" \
        ./tests/Live/run-encrypted-sharing-isolated.sh --live --fixture="pipeline-10-parallel-$width" >"$log" 2>&1 9>&-; then
        echo "Benchmark failed at width=$width; private log retained: $log" >&2
        tail -60 "$log" >&2
        exit 1
    fi
    grep -E '^QA DC ROUTING |^QA AB LEGACY SKIPPED |^QA LARGE FORWARD |^QA LARGE VERIFIED |^Tests:|^OK \(' "$log" | tail -12 || true
    read -r digest dc < <(python3 tests/Live/verify-tus-concurrency-run.py "$log" "$dc")
    if [[ -z "$paired_digest" ]]; then
        paired_digest="$digest"
        paired_dc="$dc"
    elif [[ "$digest" != "$paired_digest" || "$dc" != "$paired_dc" ]]; then
        echo "Deterministic payload or DC file-part route changed between paired trials; stopping." >&2
        exit 1
    fi
    if [[ -e "$state/pending.json" || -L "$state/pending.json" || "$(cat "$state/session.roxi-activity" 2>/dev/null || true)" != clean ]]; then
        echo "QA session did not return to a clean state; stopping matrix." >&2
        exit 1
    fi
done
report="$out/$stamp-dc$dc-10mib-concurrency-matrix.json"
python3 tests/Live/summarize-tus-concurrency-matrix.py --dc "$dc" "$report" "${logs[@]}"
echo "BENCHMARK_REPORT=$report"
