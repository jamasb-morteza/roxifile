<?php

declare(strict_types=1);

use App\Http\Middleware\RequireEncryptedGrantCandidate;
use Tests\Concurrency\PostgresHttpIsolation;
use Tests\TestCase;

require __DIR__.'/PostgresHttpIsolation.php';
$root = PostgresHttpIsolation::root();
$pdo = new PDO('pgsql:host='.$root.'/socket;port=55432;dbname=roxi_concurrency', 'roxi_test', '');
PostgresHttpIsolation::verifyServer($pdo);
$pdo = null;

$loader = require $root.'/http/vendor/autoload.php';
// The dependencies are shared read-only; application and tests must load
// exclusively from the private source copy rather than Composer's original root.
$loader->setPsr4('App\\', [$root.'/http/app']);
$loader->setPsr4('Tests\\', [$root.'/http/tests']);
$loader->setPsr4('Database\\Factories\\', [$root.'/http/database/factories']);
$loader->setPsr4('Database\\Seeders\\', [$root.'/http/database/seeders']);
$map = [];
foreach ($loader->getClassMap() as $class => $path) {
    foreach (['App\\' => 'app/', 'Tests\\' => 'tests/', 'Database\\Factories\\' => 'database/factories/', 'Database\\Seeders\\' => 'database/seeders/'] as $prefix => $directory) {
        if (str_starts_with($class, $prefix)) {
            $candidate = $root.'/http/'.$directory.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (! is_file($candidate)) {
                throw new RuntimeException('Mapped project class missing from private copy: '.$class);
            }
            $map[$class] = $candidate;
            break;
        }
    }
}
$loader->addClassMap($map);
foreach ([TestCase::class, RequireEncryptedGrantCandidate::class] as $class) {
    if (! str_starts_with((new ReflectionClass($class))->getFileName(), $root.'/http/')) {
        throw new RuntimeException('Original project class loaded in disposable test.');
    }
}
