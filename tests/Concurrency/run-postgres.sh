#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
source_root="$PWD"
mode="${1:-}"
if [[ $# -gt 1 || ( -n "$mode" && "$mode" != --http && "$mode" != --admission-rollout && "$mode" != --storage-copy-live && "$mode" != --storage-copy-live-native && "$mode" != --storage-copy-live-native-legacy ) ]]; then echo "Usage: $0 [--http|--admission-rollout|--storage-copy-live|--storage-copy-live-native|--storage-copy-live-native-legacy]" >&2; exit 2; fi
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
if [[ "$mode" == --http || "$mode" == --storage-copy-live || "$mode" == --storage-copy-live-native || "$mode" == --storage-copy-live-native-legacy ]]; then
    mkdir -p "$root/http"/{bootstrap/cache,database,storage/app/private,storage/framework/cache,storage/framework/sessions,storage/framework/views,storage/logs,public,home,tmp}
    cp -a app config routes resources lang tests composer.json package.json phpunit.xml "$root/http/"
    cp -a bootstrap/app.php bootstrap/providers.php "$root/http/bootstrap/"
    cp -a database/migrations database/factories database/seeders "$root/http/database/"
    ln -s "$source_root/vendor" "$root/http/vendor"
    # Snapshot generated assets; do not share a mutable build directory with a parallel build.
    if [[ -d "$source_root/public/build" ]]; then cp -a "$source_root/public/build" "$root/http/public/build"; fi
    touch "$root/http/.env.testing"
    python3 tests/Concurrency/prepare-postgres-http.py "$root"
    cd "$root/http"
    if [[ "$mode" == --storage-copy-live || "$mode" == --storage-copy-live-native || "$mode" == --storage-copy-live-native-legacy ]]; then
        native=0; legacy=0; filter="^(?!.*test_live_native_tus_encrypted_migration)"
        if [[ "$mode" == --storage-copy-live-native || "$mode" == --storage-copy-live-native-legacy ]]; then native=1; filter=test_live_native_tus_encrypted_migration; fi
        if [[ "$mode" == --storage-copy-live-native-legacy ]]; then legacy=1; fi
        primary_hash=$(cd "$source_root" && php tests/Live/qa-primary-username-hash.php)
        env -i PATH="$PATH" HOME="$root/http/home" TMPDIR="$root/http/tmp" APP_BASE_PATH="$root/http" LARAVEL_STORAGE_PATH="$root/http/storage" \
            APP_ENV=testing APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')" APP_DEBUG=false APP_URL=http://127.0.0.1 \
            DB_CONNECTION=pgsql DB_DATABASE=roxi_concurrency DB_URL= DB_HOST="$root/socket" DB_PORT=55432 DB_USERNAME=roxi_test DB_PASSWORD= \
            CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync BROADCAST_CONNECTION=null MAIL_MAILER=array LOG_CHANNEL=stderr BCRYPT_ROUNDS=4 \
            TELEGRAM_APP_ID= TELEGRAM_API_HASH= TELEGRAM_DB_HOST=test-database-disabled TELEGRAM_DB_DATABASE=qa-disabled TELEGRAM_DB_USERNAME= TELEGRAM_DB_PASSWORD= TELEGRAM_UPLOAD_BRIDGE_URL=http://127.0.0.1:1 \
            ROXI_TEST_STORAGE_COPY_LIVE=1 ROXI_TEST_NATIVE_MIGRATION_LIVE="$native" ROXI_TEST_NATIVE_LEGACY_MIGRATION_LIVE="$legacy" ROXI_QA_PERSONAL="$native" ROXI_LIVE_QA_HOME="$HOME" ROXI_QA_PROTECTED_USERNAME_HASH="$primary_hash" ROXI_QA_WORKSPACE=1 ROXI_QA_COPY=1 ROXI_QA_REAL_SERVICES=1 ROXI_QA_TRANSPORT=live ROXI_PG_TEST_ROOT="$root" \
            php -d variables_order=EGPCS vendor/bin/phpunit --configuration "$root/http/phpunit.xml" --do-not-cache-result --filter "$filter" tests/Live/StorageCopyLiveTest.php
        exit
    fi
    env -i PATH="$PATH" HOME="$root/http/home" TMPDIR="$root/http/tmp" APP_BASE_PATH="$root/http" LARAVEL_STORAGE_PATH="$root/http/storage" \
        APP_ENV=testing APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')" APP_DEBUG=false APP_URL=http://127.0.0.1 \
        DB_CONNECTION=pgsql DB_DATABASE=roxi_concurrency DB_URL= DB_HOST="$root/socket" DB_PORT=55432 DB_USERNAME=roxi_test DB_PASSWORD= \
        CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync BROADCAST_CONNECTION=null MAIL_MAILER=array LOG_CHANNEL=stderr BCRYPT_ROUNDS=4 \
        TELEGRAM_APP_ID= TELEGRAM_API_HASH= TELEGRAM_DB_HOST=test-database-disabled TELEGRAM_DB_DATABASE=qa-disabled TELEGRAM_DB_USERNAME= TELEGRAM_DB_PASSWORD= TELEGRAM_UPLOAD_BRIDGE_URL=http://127.0.0.1:1 \
        ROXI_TEST_PDF_SANDBOX="${ROXI_TEST_PDF_SANDBOX:-}" ROXI_PG_TEST_ROOT="$root" php -d variables_order=EGPCS vendor/bin/phpunit --configuration "$root/http/phpunit.xml" --do-not-cache-result \
        --filter '^(?!.*test_gate_rejects_a_database_url_and_an_attached_database_even_with_test_configuration)' \
        tests/Feature/GuestSharedPlaylistTest.php tests/Feature/SharedPlaylistTest.php tests/Feature/SharedPlaylistCopyTest.php tests/Feature/SharedPlaylistListeningTest.php tests/Feature/SharedSmartPlaylistTest.php tests/Feature/Files/FileSharingTest.php tests/Feature/Files/SaveSharedFileTest.php tests/Feature/Files/WorkspaceTest.php tests/Feature/Files/FileRequestTest.php tests/Feature/Files/EncryptedGrantTest.php tests/Feature/Settings/SharingDeviceTest.php tests/Feature/Settings/SharingContactTest.php tests/Feature/Files/TusIngressTest.php tests/Feature/Settings/TelegramProxyProbeTest.php tests/Feature/Telegram/PersonalPublicationRecoveryTest.php tests/Feature/Telegram/TelegramWorkerStreamAdmissionTest.php tests/Feature/Telegram/HealthStatusTest.php tests/Feature/Telegram/TransferMetricsHistoryTest.php tests/Feature/Telegram/AdaptiveWorkerCapacityTest.php tests/Feature/Telegram/TransferRouteHealthTest.php tests/Feature/Telegram/BotTelegramStorageDriverTest.php tests/Feature/Settings/TelegramProxyManagementTest.php tests/Feature/Files/BulkFileManagementTest.php tests/Feature/Files/DuplicateFileSearchTest.php tests/Feature/Files/ImportDirectoriesTest.php tests/Feature/Files/FileVersionTest.php tests/Feature/Files/TextVersionTest.php tests/Feature/Files/DuplicateCleanupTest.php tests/Feature/Files/PersonalOrganizationTest.php tests/Feature/Files/PdfPreviewTest.php tests/Feature/Files/StorageDashboardTest.php tests/Feature/Files/StorageLimitsTest.php tests/Feature/Files/ConnectionQuotaTest.php tests/Feature/Telegram/OwnerImportTest.php tests/Feature/Files/StoragePlacementTest.php tests/Feature/Files/StorageCopyTest.php tests/Feature/Telegram/OperationRecoveryTest.php tests/Feature/Files/IndependentCopyTest.php tests/Feature/Files/DownloadDeleteTest.php tests/Feature/Files/DirectoryActionsTest.php
    exit
fi
fixture=tests/Concurrency/encrypted-sharing.php
if [[ "$mode" == --admission-rollout ]]; then
    for binary in pg_dump pg_restore; do command -v "$binary" >/dev/null; done
    fixture=tests/Concurrency/admission-rollout.php
fi
env -i PATH="$PATH" HOME="$HOME" APP_ENV=testing APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')" APP_DEBUG=false APP_CONFIG_CACHE="$root/config.php" APP_ROUTES_CACHE="$root/routes.php" APP_EVENTS_CACHE="$root/events.php" APP_PACKAGES_CACHE="$root/packages.php" APP_SERVICES_CACHE="$root/services.php" DB_CONNECTION=pgsql DB_DATABASE=roxi_concurrency DB_URL= DB_HOST="$root/socket" DB_PORT=55432 DB_USERNAME=roxi_test DB_PASSWORD= CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync BROADCAST_CONNECTION=null MAIL_MAILER=array LOG_CHANNEL=stderr BCRYPT_ROUNDS=4 ROXI_PG_TEST_ROOT="$root" php "$fixture"
