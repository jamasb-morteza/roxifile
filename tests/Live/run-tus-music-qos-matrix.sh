#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
dc=2
auto_dc=0
pilot=0
pilot_v2=0
preflight_only=0
resume_stamp=
for arg in "$@"; do
    case "$arg" in
        --dc=2) dc=2 ;;
        --dc=auto) auto_dc=1 ;;
        --dc=4) echo "Use --dc=auto for the authorized account DC; explicit DC4 pin is not supported." >&2; exit 2 ;;
        --pilot) pilot=1 ;;
        --pilot-v2) pilot_v2=1 ;;
        --preflight-only) preflight_only=1 ;;
        --resume=*) resume_stamp="${arg#--resume=}" ;;
        *) echo "Usage: $0 [--dc=2|--dc=auto] [--pilot|--pilot-v2|--preflight-only] [--resume=YYYYMMDDTHHMMSSZ]" >&2; exit 2 ;;
    esac
done
if [[ -n "$resume_stamp" && ! "$resume_stamp" =~ ^[0-9]{8}T[0-9]{6}Z$ ]]; then
    echo "Invalid resume stamp." >&2; exit 2
fi
if (( pilot && pilot_v2 )); then echo "Choose one pilot." >&2; exit 2; fi
export ROXI_QA_PROFILE=dc2 ROXI_QA_AUTO_DC=0
profile_dir=roxifile-sharing-qa-dc2
if (( auto_dc )); then
    export ROXI_QA_PROFILE=default ROXI_QA_AUTO_DC=1
    profile_dir=roxifile-sharing-qa
fi
state="$(php -r 'echo posix_getpwuid(posix_geteuid())["dir"];')/.local/share/$profile_dir"
umask 077
if [[ ! -d "$state" || -L "$state" || "$(realpath "$state")" != "$state" || "$(stat -c '%u:%a' "$state")" != "$(id -u):700" ]]; then
    echo "Dedicated private QA profile missing or unsafe. Run the private setup first." >&2; exit 1
fi
if [[ -L "$state/benchmark-matrix.lock" || -L "$state/benchmarks" ]]; then
    echo "Unsafe QA matrix state." >&2; exit 1
fi
assert_clean() {
    [[ -f "$state/config.json" && ! -L "$state/config.json" && -d "$state/session" && ! -L "$state/session" && -f "$state/session/safe.php" && ! -L "$state/session/safe.php" && ! -e "$state/pending.json" && ! -L "$state/pending.json" && ! -L "$state/session.roxi-activity" && ! -L "$state/qa.lock" && ! -L "$state/session.roxi-owner.lock" ]] &&
        { [[ ! -e "$state/session.roxi-activity" ]] || [[ "$(cat "$state/session.roxi-activity")" == clean ]]; } &&
        flock -n "$state/qa.lock" true &&
        flock -n "$state/session.roxi-owner.lock" true
}
if ! assert_clean; then echo "Dedicated QA session not ready. Run the matching private setup first." >&2; exit 1; fi
exec 9>"$state/benchmark-matrix.lock"
if ! flock -n 9; then echo "Benchmark already running." >&2; exit 1; fi
out="$state/benchmarks"
mkdir -p "$out"
stamp="${resume_stamp:-$(date -u +%Y%m%dT%H%M%SZ)}"
export ROXI_QA_MEDIA_SOCKET_LIMIT=1 ROXI_QA_FRAMING=abridged ROXI_QA_COMPARE_PROXY_PORT=
route_tag=
if (( auto_dc )); then
    export ROXI_QA_MEDIA_DC= ROXI_QA_REQUIRE_PAIRED_DC=0
    discovery="$out/$stamp-auto-discovery-$(date -u +%H%M%S).log"
    if ! ./tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=qa-transport-verify >"$discovery" 2>&1 9>&-; then
        echo "Auto DC discovery failed: $discovery" >&2; exit 1
    fi
    dc="$(python3 - "$discovery" <<'PYDC'
import json,sys
rows=[json.loads(l[len("QA DC ROUTING "):]) for l in open(sys.argv[1]) if l.startswith("QA DC ROUTING ")]
if len(rows)!=1 or rows[0]["authorized_session_dc"] not in (2,4) or rows[0]["file_part_dc"]!=rows[0]["authorized_session_dc"]:
    raise SystemExit("Unsupported or mismatched paired QA route")
print(rows[0]["authorized_session_dc"])
PYDC
)"
    assert_clean
    route_tag=-auto
    echo "Auto DC discovered authenticated route: DC$dc (no media pin)."
fi
prefix="$out/$stamp-dc$dc$route_tag-qos"
scope=matrix
if (( pilot )); then scope=pilot; fi
if (( pilot_v2 )); then scope=pilot-v2; fi
if (( preflight_only )); then scope=preflight; fi
# A resumed benchmark must use the exact same workload and source snapshot.
manifest="$prefix-manifest"
source_fingerprint="$( { git ls-files -z --cached --others --exclude-standard -- app config tests/Live tests/Feature/Files resources/js/components/TusTransferManager.vue; } | sort -zu | xargs -0 sha256sum | sha256sum | cut -d' ' -f1 )"
manifest_value="$scope:$dc:$auto_dc:$source_fingerprint"
if [[ -n "$resume_stamp" ]]; then
    [[ -f "$manifest" && ! -L "$manifest" && "$(cat "$manifest")" == "$manifest_value" ]] || { echo "Resume manifest missing or source/workload changed." >&2; exit 1; }
else
    ( set -o noclobber; printf '%s\n' "$manifest_value" > "$manifest" )
fi

seed_file="$prefix-seed"
if [[ -n "$resume_stamp" ]]; then
    [[ -f "$seed_file" && ! -L "$seed_file" ]] || { echo "Resume seed is missing: $seed_file" >&2; exit 1; }
    ROXI_QA_BENCHMARK_SEED="$(<"$seed_file")"
    [[ "$ROXI_QA_BENCHMARK_SEED" =~ ^[a-f0-9]{64}$ ]] || { echo "Invalid persisted benchmark seed." >&2; exit 1; }
else
    ROXI_QA_BENCHMARK_SEED="$(openssl rand -hex 32)"
    printf '%s\n' "$ROXI_QA_BENCHMARK_SEED" > "$seed_file"
    chmod 600 "$seed_file"
fi
export ROXI_QA_EXPECTED_DC="$dc" ROXI_QA_REQUIRE_PAIRED_DC=1
if (( auto_dc )); then export ROXI_QA_MEDIA_DC=; else export ROXI_QA_MEDIA_DC="DC $dc"; fi
export ROXI_QA_MEDIA_SOCKET_LIMIT=1 ROXI_QA_FRAMING=abridged ROXI_QA_COMPARE_PROXY_PORT=
preflight_suffix=
if [[ -n "$resume_stamp" ]]; then preflight_suffix="-resume-$(date -u +%H%M%S)"; fi
preflight="$prefix-preflight$preflight_suffix.log"
if ! ./tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=qa-transport-verify >"$preflight" 2>&1 9>&-; then
    echo "Authenticated DC preflight failed: $preflight" >&2; exit 1
fi
grep '^QA PAIRED DC PREFLIGHT PASSED' "$preflight"
assert_clean
canary="$prefix-canary$preflight_suffix.log"
if ! ./tests/Live/run-encrypted-sharing-isolated.sh --live --fixture=pipeline-ab-parallel-2 >"$canary" 2>&1 9>&-; then
    echo "DC$dc real 2 MiB canary failed; matrix not started: $canary" >&2; exit 1
fi
grep -q '^QA AB LEGACY {' "$canary"
python3 tests/Live/verify-tus-concurrency-run.py "$canary" "$dc" >/dev/null
assert_clean
echo "DC$dc real 2 MiB paired canary verified (SHA-256/decrypt/cleanup)."
if (( preflight_only )); then exit 0; fi
export ROXI_QA_BENCHMARK_SEED ROXI_QA_PART_TIMING=1 ROXI_QA_PART_TIMING_OUTPUT=1
# Two repetitions, reversed second order; a pilot is explicitly incomplete.
cases=(sequential-idle fixed-idle adaptive-idle adaptive-v2-idle adaptive-v2-music adaptive-music fixed-music sequential-music sequential-music fixed-music adaptive-music adaptive-v2-music adaptive-v2-idle adaptive-idle fixed-idle sequential-idle)
if (( pilot )); then cases=(fixed-music adaptive-music); fi
if (( pilot_v2 )); then cases=(adaptive-music adaptive-v2-music); fi
logs=()
index=0
for case_name in "${cases[@]}"; do
    index=$((index+1))
    log="$prefix-$(printf '%02d' "$index")-$case_name.log"
    if [[ -f "$log" ]]; then
        if grep -q '^QA AB LEGACY {' "$log" && python3 tests/Live/verify-tus-concurrency-run.py "$log" "$dc" >/dev/null 2>&1 &&
            python3 tests/Live/summarize-tus-music-qos.py --dc "$dc" --single "$log" >/dev/null 2>&1; then
            echo "QA QoS trial $index/${#cases[@]}: $case_name; reusing verified log=$log"
            assert_clean
            logs+=("$log")
            continue
        fi
        failed="$log.failed-$(date -u +%H%M%S)"
        mv "$log" "$failed"
        echo "Preserved invalid prior attempt: $failed"
    fi
    echo "QA QoS trial $index/${#cases[@]}: $case_name; log=$log"
    if ! ./tests/Live/run-encrypted-sharing-isolated.sh --live --fixture="pipeline-qos-$case_name" >"$log" 2>&1 9>&-; then
        echo "Trial failed: $log" >&2; echo "Resume with the same options and --resume=$stamp" >&2; exit 1
    fi
    grep -q '^QA AB LEGACY {' "$log"
    python3 tests/Live/verify-tus-concurrency-run.py "$log" "$dc"
    python3 tests/Live/summarize-tus-music-qos.py --dc "$dc" --single "$log"
    assert_clean
    logs+=("$log")
done
report="$prefix-report.json"
if [[ -L "$report" ]]; then echo "Unsafe report path" >&2; exit 1; fi
args=()
if (( pilot )); then args+=(--pilot); fi
if (( pilot_v2 )); then args+=(--pilot-v2); fi
python3 tests/Live/summarize-tus-music-qos.py --dc "$dc" "${args[@]}" --output "$report" "${logs[@]}"
echo "QOS_REPORT=$report"
