<?php

namespace Tests\Concurrency;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

/** Test-only safety boundary for the disposable PostgreSQL HTTP source copy. */
final class PostgresHttpIsolation
{
    public static function root(): string
    {
        $root = getenv('ROXI_PG_TEST_ROOT');
        if (PHP_SAPI !== 'cli' || ! is_string($root)
            || ! preg_match('~^/tmp/roxifile-pg-test\.[A-Za-z0-9]{8}$~D', $root)
            || realpath($root) !== $root || fileowner($root) !== posix_geteuid()
            || (fileperms($root) & 0777) !== 0700 || getcwd() !== $root.'/http'
            || getenv('APP_BASE_PATH') !== $root.'/http' || getenv('APP_ENV') !== 'testing'
            || getenv('DB_HOST') !== $root.'/socket' || getenv('DB_DATABASE') !== 'roxi_concurrency'
            || getenv('DB_USERNAME') !== 'roxi_test' || getenv('DB_PORT') !== '55432'
            || getenv('DB_URL') !== '' || is_file($root.'/http/.env')
            || is_link($root.'/socket') || is_link($root.'/data')) {
            throw new RuntimeException('Private PostgreSQL HTTP test launcher required.');
        }

        return $root;
    }

    public static function verifyServer(PDO $pdo): void
    {
        $root = self::root();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql'
            || $pdo->query("SELECT current_database() AS db, current_user AS role, current_setting('data_directory') AS data_dir, current_setting('listen_addresses') AS listen, current_setting('unix_socket_directories') AS socket")->fetch(PDO::FETCH_ASSOC)
                !== ['db' => 'roxi_concurrency', 'role' => 'roxi_test', 'data_dir' => $root.'/data', 'listen' => '', 'socket' => $root.'/socket']) {
            throw new RuntimeException('Unexpected PostgreSQL test server.');
        }
    }

    public static function verifyApplication(Application $app): void
    {
        $root = self::root();
        if (! $app->environment('testing') || $app->basePath() !== $root.'/http'
            || $app->environmentPath() !== $root.'/http' || $app->storagePath() !== $root.'/http/storage'
            || config('database.default') !== 'pgsql' || config('database.connections.pgsql.url')
            || config('database.connections.pgsql.host') !== $root.'/socket'
            || config('database.connections.pgsql.database') !== 'roxi_concurrency'
            || config('database.connections.pgsql.username') !== 'roxi_test'
            || (string) config('database.connections.pgsql.port') !== '55432'
            || config('queue.default') !== 'sync' || config('cache.default') !== 'array'
            || config('session.driver') !== 'array' || config('telegram.app_id') || config('telegram.api_hash')
            || config('telegram.database.host') !== 'test-database-disabled') {
            throw new RuntimeException('Unexpected PostgreSQL HTTP application configuration.');
        }

        self::verifyServer(DB::connection()->getPdo());
    }
}
