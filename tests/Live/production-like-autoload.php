<?php

use App\Http\Middleware\RequireEncryptedGrantCandidate;
use Tests\Live\ProductionLikeIsolation;

// Loaded only by the disposable bootstrap, before any application provider.
$qaRoot = __DIR__.'/../..';
$qaRoot = realpath($qaRoot);
require_once $qaRoot.'/tests/Live/ProductionLikeIsolation.php';
if (ProductionLikeIsolation::root() !== $qaRoot) {
    throw new RuntimeException('Unexpected QA bootstrap location.');
}
$qaLoader = require $qaRoot.'/vendor/autoload.php';
$qaPrefixes = ['App\\' => 'app/', 'Tests\\' => 'tests/', 'Database\\Factories\\' => 'database/factories/', 'Database\\Seeders\\' => 'database/seeders/'];
foreach ($qaPrefixes as $qaPrefix => $qaDirectory) {
    $qaLoader->setPsr4($qaPrefix, [$qaRoot.'/'.$qaDirectory]);
}
$qaMap = [];
foreach ($qaLoader->getClassMap() as $qaClass => $qaPath) {
    foreach ($qaPrefixes as $qaPrefix => $qaDirectory) {
        if (str_starts_with($qaClass, $qaPrefix)) {
            $qaCandidate = $qaRoot.'/'.$qaDirectory.str_replace('\\', '/', substr($qaClass, strlen($qaPrefix))).'.php';
            if (! is_file($qaCandidate)) {
                throw new RuntimeException('Missing private source class.');
            }
            $qaMap[$qaClass] = $qaCandidate;
            break;
        }
    }
}
$qaLoader->addClassMap($qaMap);
if ((new ReflectionClass(RequireEncryptedGrantCandidate::class))->getFileName() !== $qaRoot.'/app/Http/Middleware/RequireEncryptedGrantCandidate.php') {
    throw new RuntimeException('Original application source loaded.');
}
