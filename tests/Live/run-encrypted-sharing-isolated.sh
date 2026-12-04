#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
source_root="$PWD"
for binary in php node python3 timeout; do command -v "$binary" >/dev/null; done
if [[ $(id -u) == 0 ]]; then echo "Run as an unprivileged user." >&2; exit 1; fi
chrome=$(command -v "${CHROME_BIN:-chromium}")
umask 077
mode=synthetic
interrupt_direction=
personal=0
pipeline=0
large_mib=0
parallel_parts=1
qos_mode=
qos_load=
dc_diagnostic=0
qa_session=
primary_hash=
time_limit=240s
filter_args=()
framing="${ROXI_QA_FRAMING:-abridged}"
comparison="${ROXI_QA_COMPARE_PROXY_PORT:-}"
media_socket_limit="${ROXI_QA_MEDIA_SOCKET_LIMIT:-1}"
case "$media_socket_limit" in
    1) ;;
    2|4|8)
        if [[ "${1:-}" != --live || ( "${2:-}" != --fixture=pipeline-10-parallel-4 && "${2:-}" != --fixture=pipeline-50-parallel-4 && "${2:-}" != --fixture=pipeline-100-parallel-4 ) || "$framing" != abridged || -n "$comparison" ]]; then
            echo "Media socket comparison requires the isolated 10/50/100 MiB parallel-4 fixture and default proxy/framing." >&2
            exit 2
        fi ;;
    *) echo "Invalid ROXI_QA_MEDIA_SOCKET_LIMIT (1|2|4|8)." >&2; exit 2 ;;
esac

if [[ -n "$comparison" ]]; then
    if [[ "${1:-}" != --live || ( "${2:-}" != --fixture=large && "${2:-}" != --fixture=multi-chunk && "${2:-}" != --fixture=small && "${2:-}" != --fixture=pipeline-ab ) || ! "$comparison" =~ ^[1-9][0-9]{0,4}$ ]] || (( comparison > 65535 )); then
        echo "Comparison requires --live and an explicit small, multi-chunk, large or pipeline-ab fixture and authorized local SOCKS5 port." >&2
        exit 2
    fi
fi
case "$framing" in
    abridged|intermediate) ;;
    *) echo "Invalid ROXI_QA_FRAMING (abridged|intermediate)." >&2; exit 2 ;;
esac
tests=(tests/Live/EncryptedSharingIsolatedTest.php tests/Live/QaMtprotoRuntimeTest.php tests/Live/QaPipelinePartCheckpointTest.php
    tests/Feature/Files/EncryptedGrantTest.php tests/Feature/Settings/SharingDeviceTest.php
    tests/Feature/Settings/SharingContactTest.php tests/Feature/Telegram/RoxiStorageRoundtripTest.php)
case "${1:-}" in
    '') ;;
    --live)
        if [[ $# -gt 2 ]]; then exit 2; fi
        mode=live
        if [[ $# == 2 ]]; then
            case "$2" in
                --fixture=empty) filter_args=(--filter 'with data set "empty"') ;;
                --fixture=small) filter_args=(--filter 'with data set "small"') ;;
                --fixture=large) filter_args=(--filter 'large-four-chunk') ;;
                --fixture=bridge-cancel) filter_args=(--filter test_live_bridge_cancellation_fixture) ;;
                --fixture=direct-stream) filter_args=(--filter 'multi-chunk-with-failure-retry-and-expiry') ;;
                --fixture=multi-chunk) filter_args=(--filter 'multi-chunk-with-failure-retry-and-expiry') ;;
                --fixture=interrupted-download) interrupt_direction=download; filter_args=(--filter 'multi-chunk-with-failure-retry-and-expiry') ;;
                --fixture=pipeline-crash) pipeline=7; personal=1; filter_args=(--filter test_pipeline_real_part_process_crash) ;;
                --fixture=pipeline-publication) pipeline=6; personal=1; filter_args=(--filter 'test_pipeline_worker_reconciles_real_publication') ;;
                --fixture=pipeline-publication-interrupted) pipeline=6; personal=1; interrupt_direction=upload; filter_args=(--filter 'test_pipeline_worker_reconciles_real_publication') ;;
                --fixture=pipeline-qos-sequential-idle|--fixture=pipeline-qos-sequential-music|--fixture=pipeline-qos-fixed-idle|--fixture=pipeline-qos-fixed-music|--fixture=pipeline-qos-adaptive-idle|--fixture=pipeline-qos-adaptive-music|--fixture=pipeline-qos-adaptive-v2-idle|--fixture=pipeline-qos-adaptive-v2-music)
                    pipeline=8; personal=1; large_mib=10; qos_load=${2##*-}
                    qos_mode=${2#--fixture=pipeline-qos-}; qos_mode=${qos_mode%-*}
                    if [[ "$qos_mode" != sequential ]]; then parallel_parts=4; fi
                    if [[ "${ROXI_QA_REQUIRE_PAIRED_DC:-0}" != 1 || ! "${ROXI_QA_BENCHMARK_SEED:-}" =~ ^[a-f0-9]{64}$ || ( "${ROXI_QA_MEDIA_DC:-}" != "DC ${ROXI_QA_EXPECTED_DC:-2}" && "${ROXI_QA_AUTO_DC:-0}" != 1 ) ]]; then
                        echo "QoS requires deterministic seed and explicit paired DC guard." >&2; exit 2
                    fi
                    filter_args=(--filter test_pipeline_large_file_performance) ;;
                --fixture=pipeline-ab) pipeline=8; personal=1; large_mib=2; filter_args=(--filter test_pipeline_large_file_performance) ;;
                --fixture=pipeline-50-parallel-4|--fixture=pipeline-100-parallel-4) pipeline=8; personal=1; large_mib=${2#--fixture=pipeline-}; large_mib=${large_mib%%-*}; parallel_parts=4; filter_args=(--filter test_pipeline_large_file_performance) ;;
                --fixture=pipeline-10-parallel-1|--fixture=pipeline-10-parallel-2|--fixture=pipeline-10-parallel-4|--fixture=pipeline-10-parallel-8) pipeline=8; personal=1; large_mib=10; parallel_parts=${2##*-}; filter_args=(--filter test_pipeline_large_file_performance) ;;
                --fixture=pipeline-ab-parallel-2|--fixture=pipeline-ab-parallel-4|--fixture=pipeline-ab-parallel-8) pipeline=8; personal=1; large_mib=2; parallel_parts=${2##*-}; filter_args=(--filter test_pipeline_large_file_performance) ;;
                --fixture=pipeline-large-10|--fixture=pipeline-large-12|--fixture=pipeline-large-50|--fixture=pipeline-large-100) pipeline=8; personal=1; large_mib=${2##*-}; filter_args=(--filter test_pipeline_large_file_performance) ;;
                --fixture=pipeline-worker-expiry) pipeline=5; personal=1; filter_args=(--filter 'test_pipeline_worker_commits_real_telegram_parts') ;;
                --fixture=pipeline-worker-route-change) pipeline=5; personal=1; interrupt_direction=upload; filter_args=(--filter 'test_pipeline_worker_commits_real_telegram_parts') ;;
                --fixture=pipeline-worker-outage) pipeline=5; personal=1; interrupt_direction=upload; filter_args=(--filter 'test_pipeline_worker_commits_real_telegram_parts') ;;
                --fixture=pipeline-worker-repeated) pipeline=5; personal=1; interrupt_direction=upload; filter_args=(--filter 'test_pipeline_worker_commits_real_telegram_parts') ;;
                --fixture=pipeline-worker-interrupted) pipeline=5; personal=1; interrupt_direction=upload; filter_args=(--filter 'test_pipeline_worker_commits_real_telegram_parts') ;;
                --fixture=pipeline-worker) pipeline=5; personal=1; filter_args=(--filter 'test_pipeline_worker_commits_real_telegram_parts') ;;
                --fixture=pipeline-worker-plain) pipeline=5; personal=1; filter_args=(--filter 'test_pipeline_worker_commits_real_telegram_parts') ;;
                --fixture=pipeline-benchmark) pipeline=4; personal=1; filter_args=(--filter 'test_pipeline_live_benchmark') ;;
                --fixture=qa-dc-diagnose) pipeline=9; personal=1; dc_diagnostic=1; filter_args=(--filter test_dedicated_qa_baseline_transport_restored) ;;
                --fixture=qa-transport-verify) pipeline=9; personal=1; filter_args=(--filter test_dedicated_qa_baseline_transport_restored) ;;
                --fixture=pipeline-restart) pipeline=3; personal=1; filter_args=(--filter 'test_pipeline_low_level_stable_part_ids') ;;
                --fixture=pipeline-parts) pipeline=2; personal=1; filter_args=(--filter 'test_pipeline_low_level_stable_part_ids') ;;
                --fixture=pipeline) pipeline=1; personal=1; filter_args=(--filter 'test_pipeline_ack_before_ingress_complete') ;;
                --fixture=personal-cleanup) personal=cleanup; filter_args=(--filter 'test_personal_qa_cleanup') ;;
                --fixture=personal-interrupted-upload) personal=1; interrupt_direction=upload; filter_args=(--filter 'test_personal_ipc_roundtrip') ;;
                --fixture=personal-interrupted-download) personal=1; interrupt_direction=download; filter_args=(--filter 'test_personal_ipc_roundtrip') ;;
                --fixture=interrupted-upload) interrupt_direction=upload; filter_args=(--filter 'multi-chunk-with-failure-retry-and-expiry') ;;
                *) echo "Invalid fixture; choose empty, small, multi-chunk, large, interrupted-download, interrupted-upload, personal-interrupted-upload, personal-interrupted-download, personal-cleanup, pipeline, pipeline-parts, pipeline-restart, pipeline-benchmark, pipeline-worker, pipeline-worker-plain, pipeline-worker-interrupted, pipeline-worker-repeated, pipeline-worker-outage, pipeline-worker-expiry, pipeline-worker-route-change, pipeline-publication, pipeline-publication-interrupted or pipeline-crash." >&2; exit 2 ;;
            esac
        fi
        if [[ "${ROXI_QA_AUTO_DC:-0}" == 1 ]]; then
            if [[ "${ROXI_QA_PROFILE:-default}" != default || -n "${ROXI_QA_MEDIA_DC:-}" || ( "$pipeline" != 8 && "$pipeline" != 9 ) || "$dc_diagnostic" == 1 ]]; then
                echo "Auto DC QA requires the default isolated profile and no media pin." >&2; exit 2
            fi
        fi
        case "${ROXI_QA_PROFILE:-default}" in
            default) qa_profile_dir=roxifile-sharing-qa ;;
            dc2)
                if [[ "${ROXI_QA_EXPECTED_DC:-2}" != 2 || "${ROXI_QA_MEDIA_DC:-}" != 'DC 2' || "${ROXI_QA_REQUIRE_PAIRED_DC:-0}" != 1 || ( "$pipeline" != 8 && "$pipeline" != 9 ) ]]; then
                    echo "DC2 QA profile requires an explicit paired DC2 benchmark fixture." >&2; exit 2
                fi
                qa_profile_dir=roxifile-sharing-qa-dc2 ;;
            *) echo "Invalid QA profile." >&2; exit 2 ;;
        esac
        qa_session="$(php -r 'echo posix_getpwuid(posix_geteuid())["dir"];')/.local/share/$qa_profile_dir"
        if [[ ! -f "$qa_session/config.json" || ! -f "$qa_session/session/safe.php" || ( -e "$qa_session/pending.json" && "$personal" != cleanup ) ]]; then
            echo "Live QA refused: dedicated session not configured or prior cleanup unresolved." >&2
            echo "Run php tests/Live/setup-qa-mtproto.php (add --profile=dc2 for DC2) in your own private terminal." >&2
            exit 1
        fi
        primary_hash=$(php tests/Live/qa-primary-username-hash.php)
        # Each live fixture has its own browser budget; reserve cleanup time.
        time_limit=6600s
        if [[ ${#filter_args[@]} -gt 0 ]]; then time_limit=1200s; fi
        if [[ "${2:-}" == --fixture=large ]]; then time_limit=2800s; fi
        if (( large_mib > 0 )); then time_limit=7800s; fi
        if [[ -n "$qos_mode" || "${ROXI_QA_PROFILE:-default}" == dc2 ]]; then time_limit=900s; fi
        if [[ "${2:-}" == --fixture=qa-transport-verify || "${2:-}" == --fixture=qa-dc-diagnose ]]; then
            if [[ "$framing" != abridged || "$media_socket_limit" != 1 || -n "$comparison" ]]; then exit 2; fi
            time_limit=180s
        fi
        tests=(tests/Live/EncryptedSharingIsolatedTest.php)
        ;;
    *) echo "Usage: $0 [--live [--fixture=empty|small|multi-chunk|large|interrupted-download|interrupted-upload|personal-interrupted-upload|personal-interrupted-download|personal-cleanup|pipeline|pipeline-parts|pipeline-restart|pipeline-benchmark|pipeline-worker|pipeline-worker-plain|pipeline-worker-interrupted|pipeline-worker-repeated|pipeline-worker-outage|pipeline-worker-expiry|pipeline-worker-route-change|pipeline-publication|pipeline-publication-interrupted|pipeline-crash]]" >&2; exit 2 ;;
esac
root=$(mktemp -d /tmp/roxifile-sharing-qa.XXXXXXXX)
cleanup() {
    python3 -c 'import shutil,sys; shutil.rmtree(sys.argv[1])' "$root"
}
trap cleanup EXIT
mkdir -p "$root"/{home,tmp,bootstrap/cache,database,storage/app/private,storage/framework/cache,storage/framework/sessions,storage/framework/views,storage/logs,public}
# Copy only source. The dedicated MTProto session stays outside the browser's
# temporary project; the primary .env, storage, databases and session never enter it.
cp -a app config routes resources lang tests composer.json package.json phpunit.xml "$root/"
cp -a bootstrap/app.php bootstrap/providers.php "$root/bootstrap/"
cp -a database/migrations database/factories database/seeders "$root/database/"
ln -s "$source_root/vendor" "$root/vendor"
ln -s "$source_root/node_modules" "$root/node_modules"
touch "$root/.env.testing"
cd "$root"
key=$(php -r 'echo base64_encode(random_bytes(32));')
instance=$(php -r 'echo bin2hex(random_bytes(32));')
echo "Isolated encrypted sharing QA ($mode transport)."
env -i PATH="$PATH" HOME="$root/home" TMPDIR="$root/tmp" \
    APP_BASE_PATH="$root" LARAVEL_STORAGE_PATH="$root/storage" \
    APP_ENV=testing APP_KEY="base64:$key" APP_DEBUG=false APP_URL=http://127.0.0.1 \
    ROXIFILE_OFFLINE_INSTANCE_ID="$instance" ROXI_SHARING_QA_ROOT="$root" \
    ROXI_QA_AUTO_DC="${ROXI_QA_AUTO_DC:-0}" ROXI_QA_DC_DIAGNOSTIC="$dc_diagnostic" ROXI_QA_QOS_MODE="$qos_mode" ROXI_QA_QOS_LOAD="$qos_load" \
    ROXI_QA_MEDIA_SOCKET_LIMIT="$media_socket_limit" ROXI_QA_PARALLEL_PARTS="$parallel_parts" ROXI_QA_LARGE_MIB="$large_mib" \
    ROXI_QA_MEDIA_DC="${ROXI_QA_MEDIA_DC:-}" ROXI_QA_REQUIRE_PAIRED_DC="${ROXI_QA_REQUIRE_PAIRED_DC:-0}" ROXI_QA_EXPECTED_DC="${ROXI_QA_EXPECTED_DC:-2}" ROXI_QA_PART_TIMING="${ROXI_QA_PART_TIMING:-0}" ROXI_QA_PART_TIMING_OUTPUT="${ROXI_QA_PART_TIMING_OUTPUT:-0}" ROXI_QA_BENCHMARK_SEED="${ROXI_QA_BENCHMARK_SEED:-}" ROXI_QA_PLAIN="$([[ "${2:-}" == --fixture=pipeline-worker-plain ]] && echo 1 || echo 0)" ROXI_QA_EXPIRY="$([[ "${2:-}" == --fixture=pipeline-worker-expiry ]] && echo 1 || echo 0)" ROXI_QA_ROUTE_CHANGE="$([[ "${2:-}" == --fixture=pipeline-worker-route-change ]] && echo 1 || echo 0)" ROXI_QA_OUTAGE="$([[ "${2:-}" == --fixture=pipeline-worker-outage ]] && echo 1 || echo 0)" ROXI_QA_REPEATED="$([[ "${2:-}" == --fixture=pipeline-worker-repeated || "${2:-}" == --fixture=pipeline-worker-outage ]] && echo 1 || echo 0)" ROXI_QA_WORKER_INTERRUPT="$([[ "${2:-}" == --fixture=pipeline-worker-interrupted || "${2:-}" == --fixture=pipeline-worker-repeated || "${2:-}" == --fixture=pipeline-worker-outage ]] && echo 1 || echo 0)" ROXI_QA_BRIDGE_CANCEL="$([[ "${2:-}" == --fixture=bridge-cancel ]] && echo 1 || echo 0)" ROXI_QA_DIRECT_STREAM="$([[ "${2:-}" == --fixture=direct-stream || "${2:-}" == --fixture=bridge-cancel ]] && echo 1 || echo 0)" ROXI_QA_TRANSPORT="$mode" ROXI_QA_PIPELINE="$pipeline" ROXI_QA_PERSONAL="$personal" ROXI_QA_INTERRUPT_DIRECTION="$interrupt_direction" ROXI_QA_FRAMING="$framing" ROXI_QA_COMPARE_PROXY_PORT="$comparison" ROXI_QA_SESSION_ROOT="$qa_session" ROXI_QA_PROTECTED_USERNAME_HASH="$primary_hash" \
    APP_CONFIG_CACHE="$root/bootstrap/cache/config.testing.php" \
    APP_ROUTES_CACHE="$root/bootstrap/cache/routes.php" APP_EVENTS_CACHE="$root/bootstrap/cache/events.php" \
    APP_PACKAGES_CACHE="$root/bootstrap/cache/packages.php" APP_SERVICES_CACHE="$root/bootstrap/cache/services.php" \
    DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= DB_HOST=test-database-disabled DB_USERNAME= DB_PASSWORD= \
    CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync BROADCAST_CONNECTION=null MAIL_MAILER=array \
    TELEGRAM_APP_ID= TELEGRAM_API_HASH= TELEGRAM_DB_HOST=test-database-disabled TELEGRAM_DB_DATABASE=qa-disabled \
    TELEGRAM_DB_USERNAME= TELEGRAM_DB_PASSWORD= TELEGRAM_UPLOAD_BRIDGE_URL=http://127.0.0.1:1 \
    LOG_CHANNEL=stderr CHROME_BIN="$chrome" \
    timeout --kill-after=10s "$time_limit" php -d variables_order=EGPCS vendor/bin/phpunit --configuration "$root/phpunit.xml" \
    --do-not-cache-result --fail-on-empty-test-suite "${filter_args[@]}" "${tests[@]}"
