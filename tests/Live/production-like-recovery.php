<?php

use App\Domains\Files\Actions\ManageOfflineRecoveryAnchor;
use App\Domains\Files\Models\File;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\OfflineScope;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Models\TelegramProxy;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Tests\Live\ProductionLikeIsolation;

require __DIR__.'/production-like-autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
ProductionLikeIsolation::verify();
if (getenv('ROXI_QA_TRANSPORT') !== 'synthetic' || getenv('ROXI_QA_RECOVERY') !== '1' || ! is_file(ProductionLikeIsolation::root().'/browser-passed')) {
    throw new RuntimeException('Completed isolated synthetic backup fixture required.');
}
$mode = $argv[1] ?? '';
if (! in_array($mode, ['seed', 'original', 'restored'], true)) {
    throw new RuntimeException('Unexpected recovery fixture mode.');
}

if ($mode === 'restored') {
    // Bootstrap against the verified source cluster first, then connect to
    // the separately restored database through that exact private socket.
    DB::purge('pgsql');
    config(['database.connections.pgsql.database' => 'roxi_restored']);
    $identity = DB::selectOne("select current_database() as db, current_user as role, current_setting('data_directory') as data_dir, current_setting('listen_addresses') as listen, current_setting('unix_socket_directories') as socket");
    $root = ProductionLikeIsolation::root();
    if ((array) $identity !== ['db' => 'roxi_restored', 'role' => 'roxi_test', 'data_dir' => $root.'/pg-data', 'listen' => '', 'socket' => $root.'/pg-socket']) {
        throw new RuntimeException('Unexpected restored database.');
    }
}

$user = User::query()->where('email', 'sender@qa.invalid')->sole();
$scope = app(OfflineScope::class)->forUser($user);
$manifest = '5f041634-fef8-4e15-8d70-cbdf2eb17587';
$digest = hash('sha256', 'synthetic-recovery-anchor');
$fixture = hash('sha256', 'synthetic-credential-fixture-only');
if ($mode === 'seed') {
    TelegramProxy::factory()->create(['name' => 'QA backup proxy', 'username' => 'fixture-only', 'password' => $fixture]);
    TelegramAccount::factory()->forUser($user)->bot()->create(['name' => 'QA backup account', 'credentials' => $fixture]);
    $anchor = app(ManageOfflineRecoveryAnchor::class);
    $anchor->update($user->id, $scope['account'], $manifest, null, $digest, false);
    $anchor->update($user->id, $scope['account'], $manifest, $digest, $digest, true);
}

$proxy = TelegramProxy::query()->where('name', 'QA backup proxy')->sole();
$account = TelegramAccount::query()->where('name', 'QA backup account')->sole();
$grant = DB::table('encrypted_file_grants')->sole();
$anchor = app(ManageOfflineRecoveryAnchor::class)->read($user->id, $scope['account'], $manifest);
$vaults = TelegramConnection::query()->whereNotNull('vault_envelope')->orderBy('id')->get()->map(fn ($connection) => [
    'id' => $connection->id,
    'scope' => $connection->encryption_mode,
    'envelope' => $connection->vault_envelope,
]);
$files = File::query()->where('status', 'uploaded')->orderBy('id')->get()->map(fn ($file) => [
    'id' => $file->id,
    'checksum' => $file->checksum,
    'header' => $file->encryption_header,
    'metadata' => $file->metadata['protected_metadata'] ?? null,
]);
if ($proxy->username !== 'fixture-only' || $proxy->password !== $fixture || $account->credentials !== $fixture
    || $proxy->getRawOriginal('password') === $fixture || $account->getRawOriginal('credentials') === $fixture
    || $anchor !== ['digest' => $digest, 'revoked' => true]
    || $grant->signed_envelope !== '' || $grant->revoked_at === null || (int) $grant->download_count !== 1
    || DB::table('encrypted_grant_challenges')->count() !== 0 || $vaults->count() !== 2 || $files->count() !== 2
    || $files->contains(fn ($file) => ! $file['checksum'] || ! $file['header'] || ! $file['metadata'])) {
    throw new RuntimeException('Recovered application invariants failed.');
}

try {
    (new Encrypter(random_bytes(32), 'AES-256-CBC'))->decrypt($proxy->getRawOriginal('password'), false);
    throw new RuntimeException('Wrong application key decrypted a credential.');
} catch (DecryptException) {
    // The wrong key must fail closed.
}

// A database-only restore with a changed application key also breaks
// account-scoped recovery identifiers, even if APP_PREVIOUS_KEYS can decrypt.
$key = config('app.key');
config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
try {
    if (app(OfflineScope::class)->forUser($user) === $scope) {
        throw new RuntimeException('Wrong key preserved an offline scope.');
    }
} finally {
    config(['app.key' => $key]);
}
echo json_encode([
    'scope' => hash('sha256', json_encode($scope, JSON_THROW_ON_ERROR)),
    'vaults' => hash('sha256', json_encode($vaults, JSON_THROW_ON_ERROR)),
    'files' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR)),
    'credentials' => true,
    'retired_grant' => true,
    'revoked_anchor' => true,
    'wrong_key_denied' => true,
], JSON_THROW_ON_ERROR).PHP_EOL;
