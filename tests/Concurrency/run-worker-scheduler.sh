#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
source_root="$PWD"
if [[ $# != 0 || $(id -u) == 0 ]]; then echo "Run without arguments as an unprivileged user." >&2; exit 2; fi
for binary in initdb pg_ctl createdb redis-server redis-cli php python3; do command -v "$binary" >/dev/null; done
umask 077
root=$(mktemp -d /tmp/roxifile-worker-qa.XXXXXXXX)
redis_pid=
cleanup() {
    if [[ -n "$redis_pid" ]]; then kill "$redis_pid" 2>/dev/null || true; wait "$redis_pid" 2>/dev/null || true; fi
    if [[ -s "$root/data/postmaster.pid" ]]; then pg_ctl -D "$root/data" -m fast -w stop >/dev/null || return 1; fi
    python3 -c 'import shutil,sys; shutil.rmtree(sys.argv[1])' "$root"
}
trap cleanup EXIT
mkdir -p "$root/socket" "$root/app"/{home,tmp,bootstrap/cache,database,storage/app/private,storage/framework/cache,storage/framework/sessions,storage/framework/views,storage/logs,public}
initdb -D "$root/data" -U roxi_test --auth-local=trust --auth-host=reject --no-locale --encoding=UTF8 >"$root/init.log"
pg_ctl -D "$root/data" -l "$root/postgres.log" -o "-c listen_addresses='' -c unix_socket_directories='$root/socket' -c unix_socket_permissions=0700 -c port=55432" -w start >/dev/null
createdb -h "$root/socket" -p 55432 -U roxi_test roxifile_concurrency_test
redis-server --port 0 --unixsocket "$root/redis.sock" --unixsocketperm 700 --save '' --appendonly no --dir "$root" >"$root/redis.log" 2>&1 &
redis_pid=$!
for ((i=0;i<100;i++)); do
    if [[ -S "$root/redis.sock" ]] && redis-cli -s "$root/redis.sock" ping >/dev/null 2>&1; then break; fi
    sleep .05
done
redis-cli -s "$root/redis.sock" ping | grep -qx PONG
cp -a app config routes resources lang tests composer.json package.json phpunit.xml "$root/app/"
cp -a bootstrap/app.php bootstrap/providers.php "$root/app/bootstrap/"
cp -a database/migrations database/factories database/seeders "$root/app/database/"
ln -s "$source_root/vendor" "$root/app/vendor"
if [[ -d "$source_root/public/build" ]]; then cp -a "$source_root/public/build" "$root/app/public/build"; fi
touch "$root/app/.env.testing"
# Never bind the checked-out worker's configured or default port.
bridge_port=$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1]); s.close()')
cd "$root/app"
env -i PATH="$PATH" HOME="$root/app/home" TMPDIR="$root/app/tmp" APP_BASE_PATH="$root/app" LARAVEL_STORAGE_PATH="$root/app/storage" \
  APP_ENV=testing APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')" APP_DEBUG=false APP_URL=http://127.0.0.1 \
  ROXIFILE_PROCESS_TESTS=1 ROXIFILE_TEST_PG_HOST="$root/socket" ROXIFILE_TEST_PG_PORT=55432 ROXIFILE_TEST_PG_DATABASE=roxifile_concurrency_test ROXIFILE_TEST_PG_USERNAME=roxi_test \
  ROXIFILE_TEST_REDIS_HOST="$root/redis.sock" ROXIFILE_TEST_REDIS_PORT=-1 \
  DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= DB_HOST=test-database-disabled DB_USERNAME= DB_PASSWORD= \
  TELEGRAM_APP_ID= TELEGRAM_API_HASH= TELEGRAM_DB_HOST=test-database-disabled TELEGRAM_DB_DATABASE=qa-disabled TELEGRAM_DB_USERNAME= TELEGRAM_DB_PASSWORD= TELEGRAM_UPLOAD_BRIDGE_ADDRESS="127.0.0.1:$bridge_port" TELEGRAM_UPLOAD_BRIDGE_URL="http://127.0.0.1:$bridge_port" \
  LOG_CHANNEL=stderr php -d variables_order=EGPCS vendor/bin/phpunit --configuration "$root/app/phpunit.xml" --do-not-cache-result \
  --filter 'test_(fair_redis_.*|scheduler_serves_tus_before_backlogged_redis_jobs_can_monopolize_the_worker|queue_consumer_enforces_the_limit_and_drains_before_stopping|bot_only_worker_renews_ownership_during_a_job_and_drains_after_sigterm)' \
  tests/Feature/Telegram/ProcessConcurrencyTest.php

