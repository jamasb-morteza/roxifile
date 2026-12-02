<?php

namespace Tests\Live;

use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

/** Safety boundary for the disposable, real-service QA source copy. */
final class ProductionLikeIsolation
{
    public static function root(): string
    {
        $root = getenv('ROXI_SHARING_QA_ROOT');
        if (! is_string($root) || ! preg_match('~^/tmp/roxifile-sharing-qa\.[A-Za-z0-9]{8}$~D', $root)
            || realpath($root) !== $root || fileowner($root) !== posix_geteuid()
            || (fileperms($root) & 0777) !== 0700 || getenv('ROXI_QA_REAL_SERVICES') !== '1'
            || ! in_array(getcwd(), [$root, $root.'/public'], true) || getenv('APP_BASE_PATH') !== $root || getenv('APP_ENV') !== 'testing'
            || getenv('DB_HOST') !== $root.'/pg-socket' || getenv('DB_DATABASE') !== 'roxi_e2e'
            || getenv('REDIS_HOST') !== $root.'/redis.sock' || getenv('DB_URL') !== ''
            || is_file($root.'/.env') || is_link($root.'/pg-socket') || is_link($root.'/redis.sock')) {
            throw new RuntimeException('Private real-service QA launcher required.');
        }

        return $root;
    }

    public static function verify(): void
    {
        $root = self::root();
        if (! app()->environment('testing') || base_path() !== $root || storage_path() !== $root.'/storage'
            || config('database.default') !== 'pgsql' || config('database.connections.pgsql.url')
            || config('database.connections.pgsql.host') !== $root.'/pg-socket'
            || config('database.connections.pgsql.database') !== 'roxi_e2e'
            || config('database.connections.pgsql.username') !== 'roxi_test'
            || config('queue.default') !== 'redis' || config('queue.connections.redis.driver') !== 'redis'
            || config('session.driver') !== 'redis' || config('cache.default') !== 'redis'
            || config('broadcasting.default') !== 'reverb'
            || config('broadcasting.connections.reverb.options.host') !== '127.0.0.1'
            || config('reverb.servers.reverb.host') !== '127.0.0.1'
            || config('telegram.app_id') || config('telegram.api_hash')
            || config('telegram.database.host') !== 'test-database-disabled') {
            throw new RuntimeException('Unsafe real-service QA application configuration.');
        }
        foreach (['default', 'cache'] as $name) {
            if (config("database.redis.$name.url") || config("database.redis.$name.host") !== $root.'/redis.sock') {
                throw new RuntimeException('Unexpected Redis connection.');
            }
        }
        $pdo = DB::connection()->getPdo();
        $row = $pdo->query("SELECT current_database() AS db, current_user AS role, current_setting('data_directory') AS data_dir, current_setting('listen_addresses') AS listen, current_setting('unix_socket_directories') AS socket")->fetch(PDO::FETCH_ASSOC);
        if ($row !== ['db' => 'roxi_e2e', 'role' => 'roxi_test', 'data_dir' => $root.'/pg-data', 'listen' => '', 'socket' => $root.'/pg-socket']) {
            throw new RuntimeException('Unexpected PostgreSQL server.');
        }
        $redis = new \Redis;
        if (! $redis->connect($root.'/redis.sock', 0, 2) || $redis->config('GET', 'unixsocket') !== ['unixsocket' => $root.'/redis.sock']
            || $redis->config('GET', 'port') !== ['port' => '0']) {
            throw new RuntimeException('Unexpected Redis server.');
        }
        $redis->close();
    }
}
