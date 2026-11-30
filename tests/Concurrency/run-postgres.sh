#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
for binary in initdb pg_ctl createdb php python3; do
    command -v "$binary" >/dev/null
done
if [[ $(id -u) == 0 ]]; then echo "Run as an unprivileged user." >&2; exit 1; fi
umask 077
root=$(mktemp -d /tmp/roxifile-pg-test.XXXXXXXX)
cleanup() {
    if [[ -s "$root/data/postmaster.pid" ]]; then
        pg_ctl -D "$root/data" -m fast -w stop >/dev/null || return 1
    fi
    python3 -c 'import shutil,sys; shutil.rmtree(sys.argv[1])' "$root"
}
trap cleanup EXIT
mkdir "$root/socket" "$root/storage"
initdb -D "$root/data" -U roxi_test --auth-local=trust --auth-host=reject --no-locale --encoding=UTF8 >"$root/init.log"
pg_ctl -D "$root/data" -l "$root/postgres.log" -o "-c listen_addresses='' -c unix_socket_directories='$root/socket' -c unix_socket_permissions=0700 -c port=55432 -c lock_timeout=8000 -c statement_timeout=15000 -c deadlock_timeout=200" -w start >/dev/null
env -i PATH="$PATH" HOME="$HOME" createdb -h "$root/socket" -p 55432 -U roxi_test roxi_concurrency
env -i PATH="$PATH" HOME="$HOME" APP_ENV=testing APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')" APP_DEBUG=false APP_CONFIG_CACHE="$root/config.php" APP_ROUTES_CACHE="$root/routes.php" APP_EVENTS_CACHE="$root/events.php" APP_PACKAGES_CACHE="$root/packages.php" APP_SERVICES_CACHE="$root/services.php" DB_CONNECTION=pgsql DB_DATABASE=roxi_concurrency DB_URL= DB_HOST="$root/socket" DB_PORT=55432 DB_USERNAME=roxi_test DB_PASSWORD= CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync BROADCAST_CONNECTION=null MAIL_MAILER=array LOG_CHANNEL=stderr BCRYPT_ROUNDS=4 ROXI_PG_TEST_ROOT="$root" php tests/Concurrency/encrypted-sharing.php
