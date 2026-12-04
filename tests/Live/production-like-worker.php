<?php

use App\Domains\Files\Actions\ManageWorkspaces;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\OfflineScope;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\OperationLease;
use App\Domains\Telegram\Runtime\RoxiRuntime;
use App\Domains\Telegram\Runtime\TelegramQueueConsumer;
use App\Domains\Telegram\Runtime\WorkerHealth;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Revolt\EventLoop;
use Tests\Live\ProductionLikeIsolation;
use Tests\Live\QaMtprotoRuntime;
use Tests\Live\QaMtprotoSession;
use Tests\Live\QaSyntheticMtprotoClient;

require __DIR__.'/production-like-autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
ProductionLikeIsolation::verify();
$root = ProductionLikeIsolation::root();
$live = getenv('ROXI_QA_TRANSPORT') === 'live';
$direction = getenv('ROXI_QA_INTERRUPT_DIRECTION') ?: null;
$workspaceQa = getenv('ROXI_QA_WORKSPACE') === '1';
$requestQa = getenv('ROXI_QA_REQUEST') === '1';
$copyQa = getenv('ROXI_QA_COPY') === '1';
$shareQa = getenv('ROXI_QA_SHARE') === '1';
$playlistQa = getenv('ROXI_QA_PLAYLIST') === '1';
$shareRecovery = $shareQa && getenv('ROXI_QA_SHARE_RECOVERY') === '1';
$copyRecovery = $copyQa && getenv('ROXI_QA_COPY_RECOVERY') === '1';
$requestRecovery = $requestQa && getenv('ROXI_QA_REQUEST_RECOVERY') === '1';
if (($requestRecovery || $copyRecovery || $shareRecovery) && $live) {
    throw new RuntimeException('Recovery injection requires synthetic transport.');
}
$session = null;
$runtime = null;
$consumer = null;
$health = app(WorkerHealth::class);
try {
    if ($live) {
        $state = getenv('ROXI_QA_SESSION_ROOT');
        if (! is_string($state) || file_exists($state.'/pending.json')) {
            throw new RuntimeException('Live QA session or cleanup required.');
        }
        $session = new QaMtprotoSession($state);
        $session->connect(false, getenv('ROXI_QA_PROTECTED_USERNAME_HASH') ?: null, interruptDirection: $direction, fixtureBytes: $playlistQa ? strlen(QaMtprotoRuntime::playlistBytes()) : ($workspaceQa ? strlen(QaMtprotoRuntime::WORKSPACE_BYTES) : ($direction ? 1048593 : 73)));
        $chats = $session->destinations();
        $journal = $state.'/pending.json';
    } else {
        $chats = ['sender' => -1000000000101, 'recipient' => -1000000000102];
        $journal = $root.'/pending.json';
    }
    $runtime = new QaMtprotoRuntime($session ?? new QaSyntheticMtprotoClient(failFirstUpload: $requestRecovery, failFirstDownload: $copyRecovery || $shareRecovery), $chats, $journal, realpath(Storage::disk('local')->path('telegram-download')));
    $app->instance(RoxiRuntime::class, $runtime);
    $identities = [];
    $credentials = [];
    foreach ($chats as $role => $chat) {
        $password = bin2hex(random_bytes(24));
        $user = User::factory()->create(['email' => $role.'@qa.invalid', 'password' => Hash::make($password)]);
        $connection = TelegramConnection::factory()->group()->create(['user_id' => $user->id, 'method' => 'invite', 'chat_username' => null, 'chat_id' => $chat, 'chat_type' => 'channel', ...($workspaceQa ? ['encryption_mode' => 'none'] : [])]);
        $identities[$role] = [...app(OfflineScope::class)->forUser($user), 'userId' => $user->id, 'connectionId' => $connection->id];
        $credentials[$role] = ['email' => $user->email, 'password' => $password];
    }
    $workspace = null;
    if ($workspaceQa) {
        $owner = User::findOrFail($identities['sender']['userId']);
        $workspace = app(ManageWorkspaces::class)->create($owner, ['name' => 'Workspace QA', 'connection_id' => $identities['sender']['connectionId']]);
        $rootFolder = Directory::findOrFail(DB::table('workspaces')->where('id', $workspace)->value('directory_id'));
        $restricted = Directory::factory()->forParent($rootFolder)->create(['name' => 'QA restricted']);
        $open = Directory::factory()->forParent($rootFolder)->create(['name' => 'QA open']);
        $movable = Directory::factory()->forParent($rootFolder)->create(['name' => 'QA movable']);
        $outside = Directory::factory()->create(['user_id' => $owner->id, 'name' => 'QA outside']);
        $workspace = ['id' => $workspace, 'root' => $rootFolder->id, 'restricted' => $restricted->id, 'open' => $open->id, 'movable' => $movable->id, 'outside' => $outside->id];
        if ($shareQa) {
            for ($i = 1; $i <= 51; $i++) {
                Directory::factory()->forParent($open)->create(['name' => sprintf('QA page %02d', $i)]);
            }
        }
        if ($copyQa) {
            $destination = Directory::factory()->create(['user_id' => $identities['recipient']['userId'], 'name' => 'QA library', 'path' => 'QA library']);
            $workspace['destination'] = $destination->id;
        }
        $password = bin2hex(random_bytes(24));
        $foreign = User::factory()->create(['email' => 'foreign@qa.invalid', 'password' => Hash::make($password)]);
        $identities['foreign'] = ['userId' => $foreign->id];
        $credentials['foreign'] = ['email' => $foreign->email, 'password' => $password];
    }
    $health->register(true);
    $health->heartbeat(true, true);
    $consumer = app(TelegramQueueConsumer::class);
    $lease = app(OperationLease::class);
    $tick = EventLoop::repeat(0.15, static fn () => $consumer->tick());
    $heartbeat = EventLoop::repeat(5, static function () use ($health, $lease): void {
        if (! $lease->refresh()) {
            throw new RuntimeException('QA worker lost operation lease.');
        }
        $health->heartbeat(true, true);
    });
    file_put_contents($root.'/ready.tmp', json_encode(compact('identities', 'credentials', 'workspace'), JSON_THROW_ON_ERROR));
    rename($root.'/ready.tmp', $root.'/ready.json');
    fwrite(STDERR, "QA worker ready; real Redis consumer and PostgreSQL heartbeat active.\n");
    while (! is_file($root.'/stop')) {
        \Amp\delay(0.2);
    }
    // Stop taking new jobs only after queued operation/broadcast jobs drain.
    $deadline = microtime(true) + 120;
    while ((! $consumer->isDrained() || Queue::connection('redis')->size('telegram') !== 0) && microtime(true) < $deadline) {
        \Amp\delay(0.2);
    }
    $consumer->stop();
    EventLoop::cancel($tick);
    EventLoop::cancel($heartbeat);
    if (! $consumer->isDrained() || Queue::connection('redis')->size('telegram') !== 0) {
        throw new RuntimeException('QA queue did not drain.');
    }
    if ($shareQa && is_file($root.'/browser-passed')) {
        $file = File::query()->where('user_id', $identities['sender']['userId'])->where('name', QaMtprotoRuntime::WORKSPACE_NAME)->sole();
        $digest = hash('sha256', QaMtprotoRuntime::WORKSPACE_BYTES);
        $share = DB::table('file_shares')->where('name', 'QA public file')->sole();
        $folderShare = DB::table('file_shares')->where('name', 'QA updated folder')->sole();
        if ($file->checksum !== $digest || $runtime->downloadedDigest((int) $file->telegram_chat_id) !== $digest
            || FileOperation::query()->where('file_id', $file->id)->where('status', 'completed')->count() !== 2
            || $share->revoked_at === null || (int) $share->download_count !== 1
            || DB::table('file_share_events')->where('file_share_id', $share->id)->where('event', 'preview')->count() !== 1
            || (int) $folderShare->download_count !== 1 || $folderShare->permission !== 'downloader'
            || DB::table('file_share_events')->where('file_share_id', $folderShare->id)->where('event', 'download')->count() !== 1) {
            throw new RuntimeException('File sharing persisted invariants failed.');
        }
        $download = FileOperation::query()->where('file_id', $file->id)->where('operation', 'download')->sole();
        $path = $download->metadata['downloaded_path'];
        if ($download->attempts !== ($shareRecovery ? 2 : 1)
            || $download->reserved_temp_bytes !== $file->size
            || Storage::disk('local')->files('telegram-download') !== [$path]) {
            throw new RuntimeException('Share retry or temporary cache invariants failed.');
        }
        $download->update(['metadata' => [...$download->metadata, 'expires_at' => now()->subMinute()->toIso8601String()]]);
        if (Artisan::call('telegram:cleanup-uploads') !== 0
            || Storage::disk('local')->exists($path) || $download->refresh()->reserved_temp_bytes !== 0) {
            throw new RuntimeException('Share expired cache cleanup failed.');
        }
        fwrite(STDERR, 'Share verified: exact fixture digest, one charged preview and one independent folder download, matching audits and revoked link; download attempts='.$download->attempts.", expired cache and reservation released.\n");
    } elseif ($playlistQa && is_file($root.'/browser-passed')) {
        $file = File::query()->where('user_id', $identities['sender']['userId'])->where('name', QaMtprotoRuntime::PLAYLIST_NAME)->sole();
        $digest = hash('sha256', QaMtprotoRuntime::playlistBytes());
        if ($file->checksum !== $digest || $runtime->downloadedDigest((int) $file->telegram_chat_id) !== $digest
            || FileOperation::query()->where('file_id', $file->id)->where('status', 'completed')->count() !== 2
            || ! DB::table('shared_playlists')->whereNotNull('revoked_at')->exists()) {
            throw new RuntimeException('Playlist persisted transfer invariants failed.');
        }
        fwrite(STDERR, "Playlist verified: real uploaded audio fixture, prepared digest, revoked playlist and completed operations.\n");
    } elseif ($copyQa && is_file($root.'/browser-passed')) {
        $source = File::withTrashed()->where('user_id', $identities['sender']['userId'])->where('name', QaMtprotoRuntime::WORKSPACE_NAME)->sole();
        $copy = File::query()->where('user_id', $identities['recipient']['userId'])->where('name', QaMtprotoRuntime::WORKSPACE_NAME)->sole();
        $operation = FileOperation::query()->where('file_id', $copy->id)->where('operation', 'copy')->sole();
        $grant = DB::table('shared_file_copies')->where('file_operation_id', $operation->id)->sole();
        $share = DB::table('file_shares')->where('id', $grant->file_share_id)->sole();
        $digest = hash('sha256', QaMtprotoRuntime::WORKSPACE_BYTES);
        if (! $source->trashed() || $share->revoked_at === null || (int) $share->download_count !== 1
            || $copy->directory_id !== $workspace['destination'] || $source->telegram_chat_id === $copy->telegram_chat_id
            || $copy->checksum !== $digest || $source->checksum !== $digest
            || $runtime->downloadedDigest((int) $source->telegram_chat_id) !== $digest
            || $runtime->downloadedDigest((int) $copy->telegram_chat_id) !== $digest
            || $copy->status->value !== 'uploaded' || $operation->status->value !== 'completed'
            || $operation->reserved_temp_bytes !== 0 || ! empty($operation->metadata['temp_path'])
            || $operation->attempts !== ($copyRecovery ? 2 : 1)
            || DB::table('shared_file_copies')->count() !== 1
            || FileOperation::query()->where('file_id', $copy->id)->where('status', 'completed')->count() !== 2
            || FileOperation::query()->where('file_id', $source->id)->where('operation', 'upload')->where('status', 'completed')->count() !== 1) {
            throw new RuntimeException('Independent copy persisted invariants failed.');
        }
        fwrite(STDERR, "Independent copy verified: distinct owners/chats, source trashed, share revoked, both digests match, one grant, cleared staging and expected attempts.\n");
    } elseif ($requestQa && is_file($root.'/browser-passed')) {
        $file = File::query()->where('user_id', $identities['sender']['userId'])->where('name', QaMtprotoRuntime::WORKSPACE_NAME)->sole();
        $digest = hash('sha256', QaMtprotoRuntime::WORKSPACE_BYTES);
        $receipt = DB::table('file_request_submissions')->where('file_id', $file->id)->sole();
        $request = DB::table('file_requests')->where('id', $receipt->file_request_id)->sole();
        if ($file->checksum !== $digest || $file->directory_id !== $workspace['root']
            || $runtime->downloadedDigest((int) $file->telegram_chat_id) !== $digest
            || FileOperation::query()->where('file_id', $file->id)->count() !== 2
            || FileOperation::query()->where('file_id', $file->id)->where('status', 'completed')->count() !== 2
            || (int) $request->submission_count !== 1 || (int) $request->submitted_bytes !== strlen(QaMtprotoRuntime::WORKSPACE_BYTES)
            || $request->revoked_at === null || (int) $receipt->size !== strlen(QaMtprotoRuntime::WORKSPACE_BYTES)) {
            throw new RuntimeException('Request persisted transfer, receipt or quota invariants failed.');
        }
        fwrite(STDERR, "Request persisted upload/download digest, receipt, quota and revocation verified.\n");
        if ($requestRecovery) {
            $upload = FileOperation::query()->where('file_id', $file->id)->where('operation', 'upload')->sole();
            if ($upload->attempts !== 2) {
                throw new RuntimeException('Expected exactly one pre-publication failure and one successful retry.');
            }
            fwrite(STDERR, "Request recovery verified: two upload attempts, one completed file and one charged receipt.\n");
        }
    } elseif ($workspaceQa && is_file($root.'/browser-passed')) {
        $file = File::query()->where('user_id', $identities['sender']['userId'])->where('name', QaMtprotoRuntime::WORKSPACE_NAME)->sole();
        $digest = hash('sha256', QaMtprotoRuntime::WORKSPACE_BYTES);
        if ($file->checksum !== $digest || $runtime->downloadedDigest((int) $file->telegram_chat_id) !== $digest
            || FileOperation::query()->where('file_id', $file->id)->count() !== 3
            || FileOperation::query()->where('file_id', $file->id)->where('status', 'completed')->count() !== 3
            || FileOperation::query()->where('file_id', $file->id)->where('operation', 'metadata')->where('status', 'completed')->count() !== 1
            || ! DB::table('workspaces')->where('id', $workspace['id'])->whereNotNull('archived_at')->exists()) {
            throw new RuntimeException('Workspace persisted transfer or archive invariants failed.');
        }
        fwrite(STDERR, "Workspace persisted upload/download digest, metadata edit and archive invariants verified.\n");
    } elseif (is_file($root.'/browser-passed')) {
        $files = File::query()->where('status', 'uploaded')->get();
        $operations = FileOperation::query()->get();
        $grant = DB::table('encrypted_file_grants')->sole();
        $valid = $files->count() === 2 && $files->pluck('checksum')->unique()->count() === 2
            && $operations->count() === 4 && $operations->every(fn ($op) => $op->status->value === 'completed')
            && DB::table('sharing_devices')->count() === 2 && DB::table('sharing_contact_cards')->count() === 2
            && (int) $grant->download_count === 1 && $grant->signed_envelope === ''
            && DB::table('encrypted_grant_challenges')->count() === 0;
        foreach ($files as $file) {
            $valid = $valid && $file->checksum === $runtime->downloadedDigest($file->telegram_chat_id);
        }
        if (! $valid || ($direction !== null && ! $session?->interruptionRecovered())) {
            throw new RuntimeException('PostgreSQL/Telegram final invariants failed.');
        }
        fwrite(STDERR, 'QA persisted invariants passed; operations='.json_encode($operations->map(fn ($op) => ['type' => $op->operation->value, 'attempts' => $op->attempts, 'status' => $op->status->value])->all(), JSON_THROW_ON_ERROR)."\n");
    }
} finally {
    try {
        // Never delete confirmed remote documents while a transfer fiber is
        // still running; retain the private publication journal for review.
        if ($consumer !== null && ! $consumer->isDrained()) {
            throw new RuntimeException('QA worker is still active; remote cleanup requires review.');
        }
        $runtime?->cleanup();
    } finally {
        if ($consumer === null || $consumer->isDrained()) {
            $session?->restoreTransport();
        }
        $health->markStopped();
    }
}
