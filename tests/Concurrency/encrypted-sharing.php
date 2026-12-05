<?php

declare(strict_types=1);

use App\Domains\Files\Actions\AccessFileShare;
use App\Domains\Files\Actions\AccessWorkspace;
use App\Domains\Files\Actions\ForwardResumableUploadPart;
use App\Domains\Files\Actions\ManageEncryptedCopyPlans;
use App\Domains\Files\Actions\ManageFileRequests;
use App\Domains\Files\Actions\ManageFileShares;
use App\Domains\Files\Actions\ManageResumableUpload;
use App\Domains\Files\Actions\ManageWorkspaceFolderAccess;
use App\Domains\Files\Actions\ManageWorkspaces;
use App\Domains\Files\Actions\RestoreDirectory;
use App\Domains\Files\Actions\RestoreFile;
use App\Domains\Files\Actions\RevokeEncryptedGrantsForFiles;
use App\Domains\Files\Actions\SaveSharedFile;
use App\Domains\Files\Actions\SetConnectionQuota;
use App\Domains\Files\Actions\SubmitFileRequest;
use App\Domains\Files\Data\ConnectionQuotaData;
use App\Domains\Files\Data\CreateResumableUploadData;
use App\Domains\Files\Data\FileRequestData;
use App\Domains\Files\Data\FileShareData;
use App\Domains\Files\Data\SaveSharedFileData;
use App\Domains\Files\Data\SubmitFileRequestData;
use App\Domains\Files\Data\UploadFileData;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Files\Services\EncryptedGrantTransactions;
use App\Domains\Files\Services\ResumableUploadAdmission;
use App\Domains\Files\Services\StorageAccounting;
use App\Domains\Identity\Actions\ManageSharingContacts;
use App\Domains\Identity\Actions\ManageSharingDevices;
use App\Domains\Identity\Data\SharingContactCardData;
use App\Domains\Identity\Data\SharingDeviceEnrollmentData;
use App\Domains\Identity\Data\SharingDeviceProofData;
use App\Domains\Identity\Models\User;
use App\Domains\Media\Actions\ManageMediaLibrary;
use App\Domains\Media\Actions\ManageSharedPlaylists;
use App\Domains\Media\Data\SharedPlaylistData;
use App\Domains\Media\Data\UpdateMediaLibraryData;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\OperationLease;
use App\Http\Middleware\RequireEncryptedGrantCandidate;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require __DIR__.'/../../vendor/autoload.php';

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

$root = getenv('ROXI_PG_TEST_ROOT');
check(PHP_SAPI === 'cli' && is_string($root) && preg_match('~^/tmp/roxifile-pg-test\.[A-Za-z0-9]{8}$~D', $root) === 1
    && realpath($root) === $root && (fileperms($root) & 0777) === 0700, 'Private test cluster required.');
check(getenv('APP_ENV') === 'testing' && getenv('DB_HOST') === $root.'/socket' && getenv('DB_DATABASE') === 'roxi_concurrency'
    && getenv('DB_USERNAME') === 'roxi_test' && getenv('DB_PORT') === '55432' && getenv('DB_URL') === '', 'Unsafe database configuration.');

// Validate the actual server before booting Laravel. No application .env is read.
$probe = new PDO('pgsql:host='.$root.'/socket;port=55432;dbname=roxi_concurrency', 'roxi_test', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$actual = $probe->query("SELECT current_database() AS db, current_user AS role, current_setting('data_directory') AS data_dir, current_setting('listen_addresses') AS listen, current_setting('unix_socket_directories') AS socket")->fetch(PDO::FETCH_ASSOC);
check($actual === ['db' => 'roxi_concurrency', 'role' => 'roxi_test', 'data_dir' => $root.'/data', 'listen' => '', 'socket' => $root.'/socket'], 'Wrong PostgreSQL instance.');
$probe = null;
$app = require __DIR__.'/../../bootstrap/app.php';
$app->useEnvironmentPath($root);
$app->useStoragePath($root.'/storage');
$app->make(Kernel::class)->bootstrap();
check($app->environment('testing') && DB::connection()->getDatabaseName() === 'roxi_concurrency'
    && DB::connection()->getConfig('host') === $root.'/socket', 'Laravel database mismatch.');
Http::preventStrayRequests();
Queue::fake();
$tx = app(EncryptedGrantTransactions::class);

function uuid(): string
{
    return (string) Str::uuid();
}
function grant(int $owner, int $recipient, int $file): string
{
    $id = uuid();
    $row = array_fill_keys(['owner_scope', 'recipient_scope', 'sender_fingerprint', 'sender_digest', 'recipient_fingerprint', 'recipient_digest', 'snapshot'], str_repeat('a', 64));
    DB::table('encrypted_file_grants')->insert([...$row, 'id' => $id, 'owner_id' => $owner, 'recipient_id' => $recipient, 'file_id' => $file,
        'signed_envelope' => 'synthetic', 'presentation_manifest' => 'synthetic', 'expires_at' => now()->addHour(), 'download_limit' => 1, 'download_count' => 0, 'created_at' => now()]);

    return $id;
}
function challenge(string $grant): string
{
    $id = uuid();
    DB::table('encrypted_grant_challenges')->insert(['id' => $id, 'grant_id' => $grant, 'operation' => 'download', 'session_binding' => str_repeat('b', 64), 'proof_hash' => hash('sha256', 'fixture-proof'), 'expires_at' => now()->addMinutes(5)]);

    return $id;
}
function lockedGrant(string $id): object
{
    $row = DB::table('encrypted_file_grants')->where('id', $id)->lockForUpdate()->first();
    abort_unless($row && $row->revoked_at === null && $row->download_count < $row->download_limit, 404);

    return $row;
}
function runOperation(array $job): array
{
    $tx = app(EncryptedGrantTransactions::class);
    try {
        // Device proof rejection must commit challenge consumption, not be
        // rolled back by an extra transaction in this test harness.
        if (in_array($job['kind'], ['tus-claim', 'tus-publication-claim'], true)) {
            config(['resumable-upload.enabled' => true, 'resumable-upload.allow_plaintext' => true,
                'resumable-upload.forward_enabled' => true, 'resumable-upload.publication_enabled' => $job['kind'] === 'tus-publication-claim']);
            if (isset($job['capacity'])) {
                config($job['capacity']);
            }
            $claim = app(ForwardResumableUploadPart::class)->claim();
            if ($job['kind'] === 'tus-publication-claim' && $claim !== null && ! ($claim['publication'] ?? false)) {
                throw new RuntimeException('Unexpected part claim instead of publication.');
            }

            return ['status' => $claim === null ? 409 : 200];
        }
        if ($job['kind'] === 'encrypted-plan-upload') {
            $owner = User::findOrFail($job['user']);
            $connection = TelegramConnection::findOrFail($job['connection']);
            $bytes = 'ROXIF001'.str_repeat($job['salt'], 32).pack('JJNN', 7, $connection->id, 1048576, 0).str_repeat($job['salt'], 23);
            app(ManageEncryptedCopyPlans::class)->upload($owner, $job['batch'], 0,
                new UploadFileData(UploadedFile::fake()->createWithContent('fixture.bin', $bytes), $connection, null, true), hash('sha256', $bytes));

            return ['status' => 202];
        }
        if ($job['kind'] === 'encrypted-plan-tus') {
            config(['resumable-upload.enabled' => true, 'resumable-upload.allow_encrypted' => true,
                'resumable-upload.forward_enabled' => true, 'resumable-upload.publication_enabled' => true]);
            $owner = User::findOrFail($job['user']);
            $connection = TelegramConnection::findOrFail($job['connection']);
            $header = 'ROXIF001'.str_repeat($job['salt'], 32).pack('JJNN', 7, $connection->id, 1048576, 0);
            $bytes = $header.str_repeat($job['salt'], 23);
            app(ManageEncryptedCopyPlans::class)->registerTus($owner, $job['batch'], 0,
                new CreateResumableUploadData(strlen($bytes), $connection->id, null, 'fixture.bin', '', base64_encode($header), hash('sha256', $bytes)));

            return ['status' => 201];
        }
        if ($job['kind'] === 'retirement-review-lease') {
            $lease = app(OperationLease::class);

            return ['status' => $lease->acquire($job['operation']) ? 200 : 409];
        }
        if ($job['kind'] === 'restore-deleting-file') {
            $stale = File::withTrashed()->findOrFail($job['file']);
            app(RestoreFile::class)->handle($stale);

            return ['status' => 200];
        }
        if ($job['kind'] === 'restore-purging-directory') {
            $stale = Directory::withTrashed()->findOrFail($job['directory']);
            app(RestoreDirectory::class)->handle($stale);

            return ['status' => 200];
        }
        if ($job['kind'] === 'encrypted-plan-cancel') {
            app(ManageEncryptedCopyPlans::class)->cancel(User::findOrFail($job['user']), $job['batch']);

            return ['status' => 204];
        }
        if ($job['kind'] === 'playlist-order') {
            app(ManageSharedPlaylists::class)->order(User::findOrFail($job['actor']), $job['token'],
                new SharedPlaylistData(['entry_ids' => $job['entries'], 'revision' => $job['revision']]));

            return ['status' => 204];
        }
        if ($job['kind'] === 'playlist-copy') {
            app(SaveSharedFile::class)->fromPlaylist(User::findOrFail($job['actor']), $job['token'], $job['entry'],
                new SaveSharedFileData($job['destination'], null, 'playlist-copy.wav', $job['request']));

            return ['status' => 202];
        }
        if ($job['kind'] === 'file-request-submit') {
            config(['telegram.storage.upload_retry_mode' => 'all']);
            $request = Request::create('/', 'POST');
            $file = UploadedFile::fake()->createWithContent('receipt.txt', str_repeat('x', $job['bytes']));
            app(SubmitFileRequest::class)->submit($job['token'], $request, new SubmitFileRequestData($file, null));

            return ['status' => 202];
        }
        if ($job['kind'] === 'workspace-folder-edit') {
            app(AccessWorkspace::class)->editFolder(User::findOrFail($job['actor']), $job['workspace'], $job['folder'], ['name' => $job['name']]);

            return ['status' => 204];
        }
        if ($job['kind'] === 'workspace-folder-download') {
            app(AccessWorkspace::class)->transfer(User::findOrFail($job['actor']), $job['workspace'], $job['file'], false, 'status');

            return ['status' => 200];
        }
        if ($job['kind'] === 'workspace-folder-rule') {
            app(ManageWorkspaceFolderAccess::class)->set(User::findOrFail($job['actor']), $job['workspace'], $job['folder'], $job['member'], $job['cap']);

            return ['status' => 204];
        }
        if ($job['kind'] === 'workspace-invite-accept') {
            app(ManageWorkspaces::class)->respondToInvitation(User::findOrFail($job['recipient']), $job['invitation'], 'accept');

            return ['status' => 204];
        }
        if ($job['kind'] === 'plain-share-transfer') {
            $request = Request::create('/', 'POST');
            if ($job['mode'] === 'prepare') {
                app(AccessFileShare::class)->prepare($job['token'], $request, $job['file'], false);

                return ['status' => 202];
            }
            if ($job['mode'] === 'copy') {
                $request->setUserResolver(fn () => User::findOrFail($job['recipient']));
                if (isset($job['max_bytes'])) {
                    config(['telegram.storage.max_user_bytes' => $job['max_bytes']]);
                }
                app(SaveSharedFile::class)->fromLink($request, $job['token'], $job['file'],
                    new SaveSharedFileData($job['destination'], null, $job['name'] ?? 'copy.txt', $job['request']));
            } else {
                app(AccessFileShare::class)->download($job['token'], $request, $job['file'], $job['mode'] === 'preview');
            }

            return ['status' => 200];
        }
        if ($job['kind'] === 'tus-retry') {
            config(['resumable-upload.enabled' => true, 'resumable-upload.allow_plaintext' => true,
                'resumable-upload.forward_enabled' => true]);
            app(ManageResumableUpload::class)->retryForwarding(User::findOrFail($job['user']), $job['upload']);

            return ['status' => 204];
        }
        if (in_array($job['kind'], ['tus-create', 'tus-patch'], true)) {
            config(['resumable-upload.allow_plaintext' => true, 'resumable-upload.max_global_bytes' => $job['global_bytes'] ?? 10]);
            $action = app(ManageResumableUpload::class);
            $user = User::findOrFail($job['user']);
            if ($job['kind'] === 'tus-create') {
                $action->create($user, new CreateResumableUploadData(8, $job['connection'], null, 'fixture.bin', ''));

                return ['status' => 201];
            }
            $action->append($user, $job['upload'], 0, 'abcd');

            return ['status' => 204];
        }
        if ($job['kind'] === 'device-finish') {
            app(ManageSharingDevices::class)->finish(
                User::findOrFail($job['user']), $job['scope'], $job['session'],
                new SharingDeviceProofData($job['challenge'], $job['proof']),
            );

            return ['status' => 200];
        }
        if ($job['kind'] === 'contact-change') {
            app(ManageSharingContacts::class)->change(
                User::findOrFail($job['user']), $job['scope'],
                new SharingContactCardData($job['fingerprint'], $job['expected'], $job['digest']),
            );

            return ['status' => 200];
        }

        $result = DB::transaction(function () use ($tx, $job) {
            $tx->lockAccounts(...$job['accounts']);
            if (isset($job['collection'])) {
                $collection = DB::table('encrypted_collections')->where('id', $job['collection'])->whereNull('revoked_at')->lockForUpdate()->first();
                abort_unless($collection, 404);
            }

            return match ($job['kind']) {
                'accounts' => true,
                'invite' => DB::table('encrypted_collection_members')->insert(['id' => $job['member'], 'collection_id' => $job['collection'], 'user_id' => $job['recipient'], 'role' => 'reader', 'account_scope' => str_repeat('b', 64), 'created_at' => now()]),
                'retire' => (function () use ($tx, $job) {
                    $tx->retire([$job['grant']], $job['actor'], 'collection_retired');

                    return true;
                })(),
                'consume' => (function () use ($tx, $job) {
                    lockedGrant($job['grant']);

                    return $tx->consumeProof($job['grant'], $job['challenge'], 'download', str_repeat('b', 64), $job['proof'] ?? 'fixture-proof') !== null;
                })(),
                'atomic-charge' => (function () use ($tx, $job) {
                    $tx->chargeDownload($job['grant'], $job['recipient']);

                    return true;
                })(),
                'charge' => (function () use ($tx, $job) {
                    lockedGrant($job['grant']);
                    $tx->chargeDownload($job['grant'], $job['recipient']);

                    return true;
                })(),
                default => throw new LogicException('Unknown operation'),
            };
        });

        return ['status' => $result === false ? 422 : 200];
    } catch (InvalidArgumentException $e) {
        return ['status' => 422];
    } catch (ValidationException $e) {
        return ['status' => 422];
    } catch (ModelNotFoundException $e) {
        return ['status' => 404];
    } catch (HttpExceptionInterface $e) {
        return ['status' => $e->getStatusCode()];
    }
}
if (($argv[1] ?? '') === 'worker') {
    $job = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    echo json_encode(['pid' => DB::selectOne('SELECT pg_backend_pid() AS pid')->pid]).PHP_EOL;
    flush();
    echo json_encode(runOperation($job)).PHP_EOL;
    exit;
}

function worker(array $job): array
{
    $process = proc_open([PHP_BINARY, __FILE__, 'worker'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    check(is_resource($process), 'Unable to start worker.');
    fwrite($pipes[0], json_encode($job, JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    stream_set_timeout($pipes[1], 15);
    $line = fgets($pipes[1]);
    if (! is_string($line)) {
        proc_terminate($process);
        throw new RuntimeException('Worker failed to start: '.stream_get_contents($pipes[2]));
    }

    return [$process, $pipes, json_decode($line, true, flags: JSON_THROW_ON_ERROR)['pid']];
}
function waitBlocked(array $worker): void
{
    $deadline = microtime(true) + 5;
    do {
        $row = DB::selectOne('SELECT cardinality(pg_blocking_pids(?)) AS blockers', [$worker[2]]);
        if ((int) $row->blockers > 0) {
            return;
        }
        usleep(20000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Worker did not contend on a real PostgreSQL lock.');
}
function finish(array $worker): int
{
    [$proc,$pipes] = $worker;
    $line = fgets($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $rc = proc_close($proc);
    check($rc === 0 && is_string($line), 'Worker failed: '.$err);

    return json_decode($line, true, flags: JSON_THROW_ON_ERROR)['status'];
}
function race(array $jobs, Closure $lock): array
{
    $workers = [];
    DB::beginTransaction();
    try {
        $lock();
        foreach ($jobs as $job) {
            $workers[] = worker($job);
        }
        foreach ($workers as $worker) {
            waitBlocked($worker);
        }
        DB::commit();
    } catch (Throwable $e) {
        DB::rollBack();
        foreach ($workers as $worker) {
            proc_terminate($worker[0]);
            foreach ([1, 2] as $i) {
                fclose($worker[1][$i]);
            }
            proc_close($worker[0]);
        }
        throw $e;
    }
    $statuses = array_map(finish(...), $workers);
    sort($statuses);

    return $statuses;
}
function pass(string $name): void
{
    echo 'PASS '.$name.PHP_EOL;
}

echo 'PostgreSQL '.DB::selectOne('SHOW server_version')->server_version.PHP_EOL;
config(['encrypted-sharing.test_candidate' => true]);
try {
    RequireEncryptedGrantCandidate::enforce();
    throw new RuntimeException('Gate accepted PostgreSQL');
} catch (HttpExceptionInterface $e) {
    check($e->getStatusCode() === 404, 'Unexpected gate status');
}
pass('unmodified candidate gate rejects PostgreSQL even in testing');
config(['encrypted-sharing.test_candidate' => false]);
check(Artisan::call('migrate', ['--force' => true]) === 0, 'Migration failed: '.Artisan::output());
pass('complete application migrations on fresh private cluster');

// Plain link preview, download and accepted copy compete for the same final
// permit through the actual production actions in separate PostgreSQL sessions.
$plainOwner = User::factory()->create();
$plainRecipient = User::factory()->create();
$plainSource = TelegramConnection::factory()->connected()->create(['user_id' => $plainOwner->id, 'encryption_mode' => 'none']);
$plainDestination = TelegramConnection::factory()->connected()->create(['user_id' => $plainRecipient->id, 'encryption_mode' => 'none']);
$plainFile = File::factory()->uploaded()->create(['user_id' => $plainOwner->id, 'telegram_connection_id' => $plainSource->id,
    'telegram_account_id' => $plainSource->telegram_account_id, 'name' => 'fixture.txt', 'mime_type' => 'text/plain',
    'file_type' => 'text', 'size' => 7, 'checksum' => hash('sha256', 'content')]);
$plainPath = 'telegram-download/plain-race-fixture';
check(Storage::disk('local')->put($plainPath, 'content'), 'Could not create isolated ready file.');
FileOperation::factory()->create(['user_id' => $plainOwner->id, 'file_id' => $plainFile->id,
    'operation' => 'download', 'status' => 'completed', 'metadata' => ['downloaded_path' => $plainPath, 'expires_at' => now()->addMinutes(15)->toIso8601String()]]);
$plainShare = app(ManageFileShares::class)->save($plainOwner, new FileShareData([
    'name' => 'race', 'audience' => 'link', 'permission' => 'downloader', 'kind' => 'files', 'file_ids' => [$plainFile->id], 'download_limit' => 1,
]));
$plainJob = ['kind' => 'plain-share-transfer', 'token' => basename($plainShare['url']), 'file' => $plainFile->id,
    'recipient' => $plainRecipient->id, 'destination' => $plainDestination->id, 'request' => uuid()];
check(race(array_map(fn ($mode) => [...$plainJob, 'mode' => $mode], ['preview', 'download', 'copy']),
    fn () => User::query()->whereKey($plainOwner->id)->lockForUpdate()->first()) === [200, 403, 403], 'Plain share transfer race exceeded quota.');
check((int) DB::table('file_shares')->where('id', $plainShare['id'])->value('download_count') === 1
    && DB::table('file_share_events')->where('file_share_id', $plainShare['id'])->whereIn('event', ['preview', 'download', 'save_requested'])->count() === 1,
    'Plain share permit or audit count differs.');
pass('plain share last permit: preview, download and accepted copy race atomically, one charge and audit');

$prepareFile = File::factory()->uploaded()->create(['user_id' => $plainOwner->id, 'telegram_connection_id' => $plainSource->id,
    'telegram_account_id' => $plainSource->telegram_account_id, 'name' => 'prepare-race.txt', 'mime_type' => 'text/plain', 'size' => 7]);
$prepareShare = app(ManageFileShares::class)->save($plainOwner, new FileShareData([
    'name' => 'prepare race', 'audience' => 'link', 'permission' => 'downloader', 'kind' => 'files', 'file_ids' => [$prepareFile->id],
]));
$prepareJob = [...$plainJob, 'mode' => 'prepare', 'token' => basename($prepareShare['url']), 'file' => $prepareFile->id];
check(race([$prepareJob], function () use ($plainOwner, $prepareShare): void {
    User::query()->whereKey($plainOwner->id)->lockForUpdate()->first();
    DB::table('file_shares')->where('id', $prepareShare['id'])->update(['revoked_at' => now()]);
}) === [404], 'Revoked public share admitted preparation.');
check(FileOperation::query()->where('file_id', $prepareFile->id)->count() === 0, 'Revoked share reserved a download.');
pass('plain share: committed revocation fences waiting preparation before quota reservation');

$folderRoot = Directory::factory()->create(['user_id' => $plainOwner->id, 'name' => 'Prepare root']);
$folderChild = Directory::factory()->forParent($folderRoot)->create(['name' => 'Prepare child']);
$prepareFile->update(['directory_id' => $folderChild->id]);
$folderShare = app(ManageFileShares::class)->save($plainOwner, new FileShareData([
    'name' => 'prepare folder race', 'audience' => 'link', 'permission' => 'downloader', 'kind' => 'folder', 'directory_id' => $folderRoot->id,
]));
$folderJob = [...$prepareJob, 'token' => basename($folderShare['url'])];
check(race([$folderJob], function () use ($plainOwner, $prepareFile): void {
    User::query()->whereKey($plainOwner->id)->lockForUpdate()->first();
    $prepareFile->update(['directory_id' => null]);
}) === [404], 'Moved file admitted preparation outside share root.');
check(FileOperation::query()->where('file_id', $prepareFile->id)->count() === 0, 'Moved file reserved a download.');
pass('plain share: committed move outside folder fences waiting preparation');

// A dedicated recipient avoids assumptions about the winning operation above.
$copyRecipient = User::factory()->create();
$copyDestination = TelegramConnection::factory()->connected()->create(['user_id' => $copyRecipient->id, 'encryption_mode' => 'none']);
$copySettings = ['name' => 'Copy concurrency', 'kind' => 'files', 'file_ids' => [$plainFile->id], 'audience' => 'link', 'permission' => 'downloader'];
$copyShare = app(ManageFileShares::class)->save($plainOwner, new FileShareData([...$copySettings, 'download_limit' => 1]));
$copyJob = [...$plainJob, 'mode' => 'copy', 'token' => basename($copyShare['url']), 'recipient' => $copyRecipient->id,
    'destination' => $copyDestination->id, 'request' => uuid(), 'name' => 'deduplicated.txt'];
$copyLock = fn () => User::query()->whereKey($plainOwner->id)->lockForUpdate()->first();
check(race(array_fill(0, 4, $copyJob), $copyLock) === [200, 200, 200, 200], 'Concurrent idempotent copy failed.');
check(DB::table('shared_file_copies')->where('recipient_id', $copyRecipient->id)->count() === 1
    && (int) DB::table('file_shares')->where('id', $copyShare['id'])->value('download_count') === 1
    && FileOperation::query()->where('user_id', $copyRecipient->id)->where('operation', 'copy')->count() === 1,
    'Idempotent copy created duplicate charge or operation.');
pass('copy: four identical UUID submissions produce one grant, one charge and one operation');
$quotaShare = app(ManageFileShares::class)->save($plainOwner, new FileShareData($copySettings));
$quotaJob = [...$copyJob, 'token' => basename($quotaShare['url']), 'max_bytes' => 14];
check(race([
    [...$quotaJob, 'request' => uuid(), 'name' => 'quota-a.txt'],
    [...$quotaJob, 'request' => uuid(), 'name' => 'quota-b.txt'],
], $copyLock) === [200, 422], 'Recipient quota oversubscribed.');
check((int) File::query()->where('user_id', $copyRecipient->id)->sum('size') === 14
    && (int) DB::table('file_shares')->where('id', $quotaShare['id'])->value('download_count') === 1,
    'Failed quota reservation charged a transfer.');
pass('copy: recipient quota reservation is atomic and failed reservation rolls back source charge');
// Two independent real copy reservations contend on one Storage Chat.
$limitedRecipient = User::factory()->create();
$limitedDestination = TelegramConnection::factory()->connected()->create(['user_id' => $limitedRecipient->id, 'encryption_mode' => 'none']);
$limitedDestination->forceFill(['storage_limit_bytes' => 7])->save();
$limitedShare = app(ManageFileShares::class)->save($plainOwner, new FileShareData($copySettings));
$limitedJob = [...$copyJob, 'token' => basename($limitedShare['url']), 'recipient' => $limitedRecipient->id, 'destination' => $limitedDestination->id];
check(race([
    [...$limitedJob, 'request' => uuid(), 'name' => 'chat-quota-a.txt'],
    [...$limitedJob, 'request' => uuid(), 'name' => 'chat-quota-b.txt'],
], $copyLock) === [200, 422], 'Destination chat quota oversubscribed.');
check((int) File::query()->where('user_id', $limitedRecipient->id)->sum('size') === 7
    && (int) DB::table('file_shares')->where('id', $limitedShare['id'])->value('download_count') === 1,
    'Failed chat reservation charged a transfer.');
pass('connection quota: two independent shared copy contenders, exactly one admitted');
app(SetConnectionQuota::class)->handle($limitedRecipient, $limitedDestination->id, new ConnectionQuotaData(14, 80, 0));
check(race([[...$limitedJob, 'request' => uuid(), 'name' => 'lowered-quota.txt']], function () use ($limitedRecipient, $limitedDestination, $plainOwner): void {
    User::query()->whereIn('id', [$plainOwner->id, $limitedRecipient->id])->orderBy('id')->lockForUpdate()->get();
    app(SetConnectionQuota::class)->handle($limitedRecipient, $limitedDestination->id, new ConnectionQuotaData(3, 70, 1));
}) === [422], 'A waiting transfer ignored a committed lower destination limit.');
check((int) File::query()->where('user_id', $limitedRecipient->id)->sum('size') === 7, 'Lowering quota changed existing files.');
pass('connection quota: committed quota edit fences waiting copy and preserves accepted bytes');

$revokeShare = app(ManageFileShares::class)->save($plainOwner, new FileShareData($copySettings));
$revokeJob = [...$copyJob, 'token' => basename($revokeShare['url']), 'request' => uuid(), 'name' => 'revoked.txt'];
check(race([$revokeJob], fn () => app(ManageFileShares::class)->revoke($plainOwner, $revokeShare['id'])) === [404],
    'Revocation did not fence waiting copy reservation.');
check(DB::table('shared_file_copies')->where('file_share_id', $revokeShare['id'])->count() === 0, 'Revoked copy left a grant.');
pass('copy: committed share revocation fences a waiting reservation');

$musicOwner = User::factory()->create();
$musicRecipient = User::factory()->create();
$musicStorage = TelegramConnection::factory()->connected()->create(['user_id' => $musicOwner->id, 'encryption_mode' => 'none']);
$musicDest = TelegramConnection::factory()->connected()->create(['user_id' => $musicRecipient->id, 'encryption_mode' => 'none']);
$musicFiles = collect(['A.wav', 'B.wav'])->map(fn ($name) => File::factory()->uploaded()->create([
    'user_id' => $musicOwner->id, 'telegram_connection_id' => $musicStorage->id, 'telegram_account_id' => $musicStorage->telegram_account_id,
    'name' => $name, 'file_type' => 'audio', 'mime_type' => 'audio/wav', 'size' => 7, 'checksum' => hash('sha256', 'content'),
]));
$musicSource = app(ManageMediaLibrary::class)->createPlaylist(new UpdateMediaLibraryData($musicOwner->id, ['name' => 'QA music', 'file_ids' => $musicFiles->pluck('id')->all()]));
$music = app(ManageSharedPlaylists::class);
$musicShare = $music->save($musicOwner, new SharedPlaylistData(['name' => 'QA music', 'visibility' => 'private', 'source_playlist_id' => $musicSource]));
$musicToken = basename($musicShare['url']);
$music->member($musicOwner, $musicToken, new SharedPlaylistData(['email' => $musicRecipient->email, 'role' => 'collaborator']));
$musicIds = DB::table('shared_playlist_entries')->where('shared_playlist_id', $musicShare['id'])->orderBy('position')->pluck('id')->all();
$musicRevision = DB::table('shared_playlists')->where('id', $musicShare['id'])->value('revision');
check(count($musicIds) === 2, 'Expected two playlist fixtures.');
$musicLock = fn () => DB::table('shared_playlists')->where('id', $musicShare['id'])->lockForUpdate()->first();
$musicJob = ['kind' => 'playlist-order', 'actor' => $musicOwner->id, 'token' => $musicToken, 'entries' => array_reverse($musicIds), 'revision' => $musicRevision];
check(race([$musicJob, [...$musicJob, 'actor' => $musicRecipient->id, 'entries' => $musicIds]], $musicLock) === [204, 409], 'Concurrent reorder accepted stale revision.');
check((int) DB::table('shared_playlists')->where('id', $musicShare['id'])->value('revision') === $musicRevision + 1
    && DB::table('shared_playlist_entries')->where('shared_playlist_id', $musicShare['id'])->pluck('position')->sort()->values()->all() === [1, 2], 'Playlist order invariant failed.');
pass('playlist: competing reorder revisions serialize; one succeeds and one conflicts');
$music->copyPermission($musicOwner, $musicToken, $musicIds[0], true);
$musicCopy = ['kind' => 'playlist-copy', 'actor' => $musicRecipient->id, 'token' => $musicToken, 'entry' => $musicIds[0], 'destination' => $musicDest->id, 'request' => uuid()];
check(race([$musicCopy], fn () => $music->copyPermission($musicOwner, $musicToken, $musicIds[0], false)) === [403], 'Committed consent withdrawal failed to fence copy.');
check(DB::table('shared_file_copies')->where('recipient_id', $musicRecipient->id)->count() === 0, 'Denied playlist copy left a grant.');
pass('playlist: committed contributor consent withdrawal fences waiting copy reservation');

$requestOwner = User::factory()->create();
$requestConnection = TelegramConnection::factory()->connected()->create(['user_id' => $requestOwner->id, 'encryption_mode' => 'none']);
$requestFolder = Directory::factory()->create(['user_id' => $requestOwner->id]);
$requestManager = app(ManageFileRequests::class);
$requestSettings = ['name' => 'Race fixture', 'directory_id' => $requestFolder->id, 'connection_id' => $requestConnection->id,
    'expires_at' => now()->addHour()->toIso8601String(), 'max_files' => 1, 'max_file_mib' => 1, 'max_total_mib' => 1];
$requestLink = $requestManager->save($requestOwner, new FileRequestData($requestSettings));
$requestJob = ['kind' => 'file-request-submit', 'token' => basename($requestLink['url']), 'bytes' => 32];
$requestLock = fn () => User::query()->whereKey($requestOwner->id)->lockForUpdate()->first();
check(race(array_fill(0, 4, $requestJob), $requestLock) === [202, 422, 422, 422], 'Concurrent request exceeded final count permit.');
check(DB::table('file_request_submissions')->where('file_request_id', $requestLink['id'])->count() === 1
    && (int) DB::table('file_requests')->where('id', $requestLink['id'])->value('submitted_bytes') === 32,
    'Concurrent receipt and counters diverged.');
pass('file request: four guests contend for final submission; exactly one reservation');
$byteLink = $requestManager->save($requestOwner, new FileRequestData([...$requestSettings, 'max_files' => 4]));
$byteJob = [...$requestJob, 'token' => basename($byteLink['url']), 'bytes' => 700000];
check(race([$byteJob, $byteJob], $requestLock) === [202, 422], 'Concurrent request exceeded aggregate byte limit.');
check((int) DB::table('file_requests')->where('id', $byteLink['id'])->value('submitted_bytes') === 700000
    && DB::table('file_request_submissions')->where('file_request_id', $byteLink['id'])->count() === 1,
    'Aggregate byte reservation accounting diverged.');
pass('file request: aggregate byte reservation is atomic');
$revokedLink = $requestManager->save($requestOwner, new FileRequestData($requestSettings));
$revokedJob = [...$requestJob, 'token' => basename($revokedLink['url'])];
check(race([$revokedJob], fn () => $requestManager->revoke($requestOwner, $revokedLink['id'])) === [404], 'Waiting guest bypassed committed revocation.');
check(DB::table('file_request_submissions')->where('file_request_id', $revokedLink['id'])->count() === 0, 'Revoked guest left a receipt.');
pass('file request: committed revocation fences a waiting reservation');

$workspaces = app(ManageWorkspaces::class);
$workspace = $workspaces->create($plainOwner, ['name' => 'Invite race', 'connection_id' => $plainSource->id]);
$invite = $workspaces->setMember($plainOwner, $workspace, ['email' => $plainRecipient->email, 'role' => 'viewer']);
$job = ['kind' => 'workspace-invite-accept', 'recipient' => $plainRecipient->id, 'invitation' => $invite];
check(race([$job, $job], fn () => User::query()->whereKey($plainOwner->id)->lockForUpdate()->first()) === [204, 204], 'Concurrent acceptance not idempotent.');
check(DB::table('workspace_members')->where('workspace_id', $workspace)->where('user_id', $plainRecipient->id)->count() === 1
    && DB::table('workspace_events')->where('workspace_id', $workspace)->where('event', 'invitation_accepted')->count() === 1,
    'Concurrent invitation acceptance duplicated membership or audit.');
$workspaces->removeMember($plainOwner, $workspace, $plainRecipient->id);
$next = $workspaces->setMember($plainOwner, $workspace, ['email' => $plainRecipient->email, 'role' => 'editor']);
check(race([[...$job, 'invitation' => $next]], fn () => $workspaces->revokeInvitation($plainOwner, $workspace, $next)) === [409], 'Waiting accept bypassed revocation.');
check(! DB::table('workspace_members')->where('workspace_id', $workspace)->where('user_id', $plainRecipient->id)->exists(),
    'Revoked invitation restored membership.');
pass('workspace invitation: duplicate acceptance is idempotent; committed revocation fences a waiting accept');

// Exercise actual ACL and folder operations across independent PostgreSQL
// sessions. The parent commits the revocation while requests wait on its lock.
$aclInvite = $workspaces->setMember($plainOwner, $workspace, ['email' => $plainRecipient->email, 'role' => 'editor']);
$workspaces->respondToInvitation($plainRecipient, $aclInvite, 'accept');
$aclRoot = Directory::findOrFail(DB::table('workspaces')->where('id', $workspace)->value('directory_id'));
$aclFolder = Directory::factory()->forParent($aclRoot)->create(['name' => 'Restricted']);
$aclChild = Directory::factory()->forParent($aclFolder)->create(['name' => 'Child']);
$plainFile->update(['directory_id' => $aclChild->id]);
$acl = app(ManageWorkspaceFolderAccess::class);
$editJob = ['kind' => 'workspace-folder-edit', 'actor' => $plainRecipient->id, 'workspace' => $workspace, 'folder' => $aclChild->id, 'name' => 'Allowed'];
$downloadJob = ['kind' => 'workspace-folder-download', 'actor' => $plainRecipient->id, 'workspace' => $workspace, 'file' => $plainFile->id];
$ruleJob = ['kind' => 'workspace-folder-rule', 'actor' => $plainOwner->id, 'workspace' => $workspace, 'folder' => $aclFolder->id, 'member' => $plainRecipient->id, 'cap' => 'none'];
check(race([$editJob, $downloadJob], fn () => $acl->set($plainOwner, $workspace, $aclFolder->id, $plainRecipient->id, 'none')) === [404, 404], 'Waiting operation bypassed inherited ACL revocation.');
check($aclChild->fresh()->name === 'Child' && ! DB::table('workspace_events')->where('workspace_id', $workspace)->where('event', 'folder_renamed')->exists(), 'Denied operation mutated content or audit.');
pass('workspace ACL: inherited deny fences waiting folder mutation and download status after commit');
$acl->set($plainOwner, $workspace, $aclFolder->id, $plainRecipient->id, null);
check(race([$ruleJob], fn () => app(AccessWorkspace::class)->editFolder($plainRecipient, $workspace, $aclChild->id, ['name' => 'Allowed'])) === [204], 'Owner ACL write did not serialize behind mutation.');
check($aclChild->fresh()->name === 'Allowed' && runOperation($downloadJob)['status'] === 404, 'Mutation-before-revocation ordering differs.');
pass('workspace ACL: mutation committed before queued revocation; subsequent access denied');

$owner = User::factory()->create();
$recipient = User::factory()->create();
$admin = User::factory()->create();
$conn = TelegramConnection::factory()->connected()->create(['user_id' => $owner->id, 'encryption_mode' => 'contents_and_metadata']);
$file = File::factory()->uploaded()->create(['user_id' => $owner->id, 'telegram_connection_id' => $conn->id, 'telegram_account_id' => $conn->telegram_account_id]);
$a = $owner->id;
$b = $recipient->id;
$c = $admin->id;
$lock = fn () => $tx->lockAccounts($a, $b);
$id = grant($a, $b, $file->id);
$proof = challenge($id);
$job = ['kind' => 'consume', 'accounts' => [$a, $b], 'grant' => $id, 'challenge' => $proof];
check(race([$job, $job], $lock) === [200, 404], 'Proof replay race accepted twice.');
check(! DB::table('encrypted_grant_challenges')->where('id', $proof)->exists(), 'Consumed proof remains.');
pass('concurrent replay: exactly one proof consumed');

$id = grant($a, $b, $file->id);
$job = ['kind' => 'charge', 'accounts' => [$a, $b], 'grant' => $id, 'recipient' => $b];
check(race([$job, $job, $job, $job], $lock) === [200, 404, 404, 404], 'Quota race exceeded limit.');
check((int) DB::table('encrypted_file_grants')->where('id', $id)->value('download_count') === 1, 'Quota not one.');
check(DB::table('encrypted_grant_events')->where('grant_id', $id)->where('event', 'download_started')->count() === 1, 'Audit count mismatch.');
pass('four concurrent quota contenders: exactly one accepted');

$id = grant($a, $b, $file->id);
$proof = challenge($id);
$job = ['kind' => 'charge', 'accounts' => [$a, $b], 'grant' => $id, 'recipient' => $b];
check(race([$job], function () use ($tx, $a, $b, $id) {
    $tx->lockAccounts($a, $b);
    $tx->retire([$id], $a, 'revoked');
}) === [404], 'Revoked grant charged.');
check(DB::table('encrypted_grant_challenges')->where('grant_id', $id)->count() === 0, 'Revocation left proof.');
check(DB::table('encrypted_file_grants')->where('id', $id)->value('signed_envelope') === '', 'Envelope not erased.');
pass('revocation commits before waiting delivery: denied and erased');

$id = grant($a, $b, $file->id);
$proof = challenge($id);
$job = ['kind' => 'consume', 'accounts' => [$a, $b], 'grant' => $id, 'challenge' => $proof, 'proof' => 'invalid'];
check(race([$job, $job], $lock) === [404, 422], 'Bad proof was not consumed.');
pass('concurrent invalid proof: consumed once, replay denied');

$id = grant($a, $b, $file->id);
$job = ['kind' => 'charge', 'accounts' => [$a, $b], 'grant' => $id, 'recipient' => $b];
DB::beginTransaction();
$lock();
$tx->chargeDownload($id, $b);
DB::rollBack();
check((int) DB::table('encrypted_file_grants')->where('id', $id)->value('download_count') === 0 && DB::table('encrypted_grant_events')->where('grant_id', $id)->count() === 0, 'Rollback leaked charge/audit.');
check(race([$job], $lock) === [200], 'Failed to charge after rollback.');
pass('transaction rollback keeps quota and audit atomic');

check(race([['kind' => 'accounts', 'accounts' => [$a, $b]], ['kind' => 'accounts', 'accounts' => [$b, $a]]], $lock) === [200, 200], 'Opposite direction lock order failed.');
pass('opposite-direction account acquisition uses stable order');

$collection = uuid();
DB::table('encrypted_collections')->insert(['id' => $collection, 'owner_id' => $c, 'kind' => 'playlist', 'label' => 'Fixture', 'created_at' => now()]);
$id = grant($a, $b, $file->id);
$proof = challenge($id);
DB::table('encrypted_file_grants')->where('id', $id)->update(['collection_id' => $collection]);
$job = ['kind' => 'charge', 'accounts' => [$a, $b], 'collection' => $collection, 'grant' => $id, 'recipient' => $b];
check(race([$job], function () use ($tx, $c, $collection, $id) {
    $tx->lockAccounts($c);
    DB::table('encrypted_collections')->where('id', $collection)->lockForUpdate()->first();
    $tx->retire([$id], $c, 'collection_retired');
}) === [404], 'Cross-owner retirement lost race.');
check(DB::table('encrypted_grant_challenges')->where('grant_id', $id)->count() === 0, 'Retirement left proof.');
pass('cross-contributor administrator retirement blocks waiting recipient');

$collection = uuid();
DB::table('encrypted_collections')->insert(['id' => $collection, 'owner_id' => $c, 'kind' => 'playlist', 'label' => 'Fixture', 'created_at' => now()]);
$job = ['kind' => 'invite', 'accounts' => [$c, $b], 'collection' => $collection, 'recipient' => $b, 'member' => uuid()];
check(race([$job], function () use ($tx, $b, $collection) {
    $tx->lockAccounts($b);
    DB::table('encrypted_collections')->where('id', $collection)->lockForUpdate()->first();
}) === [200], 'Invitation deadlocked against recipient/collection locks.');
pass('invitation account/FK ordering under recipient contention');

// A quota update must remain conditional even if a caller already checked the row.
$id = grant($a, $b, $file->id);
$job = ['kind' => 'atomic-charge', 'accounts' => [], 'grant' => $id, 'recipient' => $b];
check(race([$job, $job], fn () => DB::table('encrypted_file_grants')->where('id', $id)->lockForUpdate()->first()) === [200, 404], 'Conditional final charge exceeded quota.');
check((int) DB::table('encrypted_file_grants')->where('id', $id)->value('download_count') === 1, 'Conditional charge count mismatch.');
pass('conditional final quota update independently rejects exhausted grant');

$id = grant($a, $b, $file->id);
$proof = challenge($id);
$job = ['kind' => 'consume', 'accounts' => [$a, $b], 'grant' => $id, 'challenge' => $proof];
check(race([$job], $lock) === [200], 'First proof transaction failed.');
$job = ['kind' => 'charge', 'accounts' => [$a, $b], 'grant' => $id, 'recipient' => $b];
check(race([$job], function () use ($tx, $a, $file) {
    $tx->lockAccounts($a);
    app(RevokeEncryptedGrantsForFiles::class)->handle($a, File::query()->whereKey($file->id));
}) === [404], 'Delivery after committed proof and source retirement was accepted.');
check((int) DB::table('encrypted_file_grants')->where('id', $id)->value('download_count') === 0, 'Source retirement leaked a charge.');
check(DB::table('encrypted_grant_events')->where('grant_id', $id)->where('event', 'source_deleted')->count() === 1, 'Source retirement audit missing.');
pass('source retirement between committed proof and delivery denies transfer');

$id = grant($a, $b, $file->id);
$job = ['kind' => 'atomic-charge', 'accounts' => [$a, $b], 'grant' => $id, 'recipient' => $b];
check(race([$job], function () use ($tx, $a, $b, $id) {
    $tx->lockAccounts($a, $b);
    DB::table('encrypted_file_grants')->where('id', $id)->update(['expires_at' => now()->subSecond()]);
}) === [404], 'Expired grant charged.');
pass('final conditional charge rejects expiry while waiting');

$collection = uuid();
DB::table('encrypted_collections')->insert(['id' => $collection, 'owner_id' => $c, 'kind' => 'playlist', 'label' => 'Batch fixture', 'created_at' => now()]);
$ids = [];
for ($i = 0; $i < 105; $i++) {
    $id = grant($a, $b, $file->id);
    $ids[] = $id;
    challenge($id);
}
DB::table('encrypted_file_grants')->whereIn('id', $ids)->update(['collection_id' => $collection]);
$selection = DB::table('encrypted_file_grants')->where('collection_id', $collection);
DB::transaction(function () use ($tx, $c, $collection, $selection) {
    $tx->lockAccounts($c);
    DB::table('encrypted_collections')->where('id', $collection)->lockForUpdate()->first();
    $tx->retire($selection, $c, 'collection_retired');
    $tx->retire($selection, $c, 'collection_retired');
});
check((clone $selection)->whereNotNull('revoked_at')->whereNull('presentation_manifest')->whereNull('metadata_sidecar')->where('signed_envelope', '')->count() === 105, 'Batch retirement incomplete.');
check(DB::table('encrypted_grant_challenges')->whereIn('grant_id', $ids)->count() === 0, 'Batch retirement left proofs.');
check(DB::table('encrypted_grant_events')->whereIn('grant_id', $ids)->count() === 105, 'Batch retirement audit is not idempotent.');
pass('105-row retirement crosses batch boundary and is idempotent');

// Use real RSA-OAEP enrollment, not synthetic proof rows, for the
// application-action concurrency cases.
function enrollment(User $user, string $session): array
{
    $devices = app(ManageSharingDevices::class);
    $key = openssl_pkey_new(['config' => '/dev/null', 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072]);
    check($key !== false, 'Fixture key generation failed.');
    $public = preg_replace('/-----[^-]+-----|\s+/', '', openssl_pkey_get_details($key)['key']);
    $fingerprint = hash('sha256', base64_decode($public, true));
    $scope = $devices->scope($user);
    $challenge = $devices->begin($user, $scope, $session, new SharingDeviceEnrollmentData('Concurrency QA', $public, $fingerprint));
    check(openssl_private_decrypt(base64_decode($challenge['ciphertext'], true), $secret, $key, OPENSSL_PKCS1_OAEP_PADDING, 'sha256'), 'Fixture OAEP proof failed.');

    return ['kind' => 'device-finish', 'user' => $user->id, 'scope' => $scope, 'session' => $session,
        'challenge' => $challenge['challenge_id'], 'fingerprint' => $fingerprint,
        'proof' => hash_hmac('sha256', 'roxifile:device-enrollment:v1:'.$challenge['challenge_id'].':'.$scope.':'.$fingerprint, $secret)];
}

$deviceOwner = User::factory()->create();
$session = Str::random(40);
$deviceJob = enrollment($deviceOwner, $session);
$deviceLock = fn () => User::query()->whereKey($deviceOwner->id)->lockForUpdate()->firstOrFail();
check(race(array_fill(0, 6, $deviceJob), $deviceLock) === [200, 404, 404, 404, 404, 404], 'Actual device finish replay accepted more than once.');
check(DB::table('sharing_devices')->where('user_id', $deviceOwner->id)->count() === 1, 'Device replay inserted duplicate.');
check(! DB::table('sharing_device_challenges')->where('id', $deviceJob['challenge'])->exists(), 'Enrollment proof was not consumed.');
pass('real device enrollment action: six-process valid proof replay');

$bad = enrollment($deviceOwner, $session);
$bad['proof'] = str_repeat('0', 64);
check(race([$bad, $bad], $deviceLock) === [404, 422], 'Actual invalid device proof was not consumed.');
check(! DB::table('sharing_device_challenges')->where('id', $bad['challenge'])->exists(), 'Invalid enrollment proof remained.');
pass('real device enrollment action: invalid proof consumed despite rejection');

$capacityOwner = User::factory()->create();
$capacityLock = fn () => User::query()->whereKey($capacityOwner->id)->lockForUpdate()->firstOrFail();
$capacityJobs = [];
for ($i = 0; $i < 9; $i++) {
    $job = enrollment($capacityOwner, $session);
    check(runOperation($job)['status'] === 200, 'Could not establish nine devices.');
}
for ($i = 0; $i < 4; $i++) {
    $capacityJobs[] = enrollment($capacityOwner, $session);
}
check(race($capacityJobs, $capacityLock) === [200, 422, 422, 422], 'Concurrent real enrollment exceeded active capacity.');
check(DB::table('sharing_devices')->where('user_id', $capacityOwner->id)->whereNull('revoked_at')->count() === 10, 'Device capacity mismatch.');
check(DB::table('sharing_device_challenges')->where('user_id', $capacityOwner->id)->count() === 0, 'Capacity losers retained proofs.');
pass('real enrollment capacity: four contenders for one final slot');

$contact = app(ManageSharingContacts::class);
$digest = hash('sha256', 'contact-original');
$contact->change($deviceOwner, $deviceJob['scope'], new SharingContactCardData($deviceJob['fingerprint'], null, $digest));
$rotations = [];
for ($i = 0; $i < 6; $i++) {
    $rotations[] = ['kind' => 'contact-change', 'user' => $deviceOwner->id, 'scope' => $deviceJob['scope'],
        'fingerprint' => $deviceJob['fingerprint'], 'expected' => $digest, 'digest' => hash('sha256', 'rotation-'.$i)];
}
check(race($rotations, $deviceLock) === [200, 409, 409, 409, 409, 409], 'Concurrent contact rotation failed compare-and-swap.');
$cards = DB::table('sharing_contact_cards')->where('fingerprint', $deviceJob['fingerprint']);
check((clone $cards)->count() === 2 && (clone $cards)->whereNull('revoked_at')->count() === 1, 'Contact rotation history is inconsistent.');
pass('real contact rotation: six competing updates leave one active card');

$active = (clone $cards)->whereNull('revoked_at')->value('digest');
$rotation = [...$rotations[0], 'expected' => $active, 'digest' => hash('sha256', 'after-revocation')];
// Exercise actual device retirement against a waiting quota charge and a
// contact rotation. The charge primitive is intentionally used with the
// unmodified, closed production candidate gate.
$deviceGrant = grant($a, $deviceOwner->id, $file->id);
DB::table('encrypted_file_grants')->where('id', $deviceGrant)->update([
    'recipient_scope' => $deviceJob['scope'], 'recipient_fingerprint' => $deviceJob['fingerprint'], 'recipient_digest' => $active,
]);
$deviceProof = challenge($deviceGrant);
$charge = ['kind' => 'charge', 'accounts' => [$a, $deviceOwner->id], 'grant' => $deviceGrant, 'recipient' => $deviceOwner->id];
check(race([$rotation, $charge], function () use ($deviceOwner, $deviceJob) {
    app(ManageSharingDevices::class)->revoke($deviceOwner, $deviceJob['scope'], $deviceJob['fingerprint']);
}) === [404, 409], 'Revoked device rotated its contact card or allowed delivery.');
$retired = DB::table('encrypted_file_grants')->where('id', $deviceGrant)->first();
check($retired->revoked_at !== null && $retired->signed_envelope === '' && $retired->presentation_manifest === null
    && (int) $retired->download_count === 0, 'Device retirement did not erase grant before the waiting charge.');
check(! DB::table('encrypted_grant_challenges')->where('id', $deviceProof)->exists(), 'Device retirement left a live proof.');
check(DB::table('encrypted_grant_events')->where('grant_id', $deviceGrant)->where('event', 'device_revoked')->count() === 1, 'Device retirement audit missing.');
pass('real device retirement erases delivery material before waiting PostgreSQL charge');
check(! DB::table('sharing_contact_cards')->where('digest', $rotation['digest'])->exists(), 'Revoked device published a card.');
pass('real device revocation blocks waiting contact rotation');

// Real action races with independent PostgreSQL sessions; no HTTP or Telegram.
config(['resumable-upload.allow_plaintext' => true, 'resumable-upload.max_global_bytes' => 10]);
$private = $root.'/storage/app/private';
check(is_dir($private) || mkdir($private, 0700, true), 'Cannot create private fixture spool root.');
check(config('filesystems.disks.local.root') === $private, 'Unexpected local storage path.');
$tusJobs = [];
for ($i = 0; $i < 2; $i++) {
    $user = User::factory()->create();
    $connection = TelegramConnection::factory()->connected()->create(['user_id' => $user->id]);
    $tusJobs[] = ['kind' => 'tus-create', 'user' => $user->id, 'connection' => $connection->id];
}
$admission = app(ResumableUploadAdmission::class);
check(race($tusJobs, fn () => $admission->setPaused(true)) === [503, 503], 'Waiting registrations passed a committed pause.');
check($admission->status()['drained'] && ResumableUpload::query()->count() === 0, 'Paused registration created capacity.');
$admission->setPaused(false);
check(! $admission->paused(), 'Explicit resume did not reopen admission.');
pass('durable TUS admission: committed pause fences waiting independent registrations, resume reopens');
check(race($tusJobs, fn () => DB::table('resumable_upload_capacity')->where('id', 1)->lockForUpdate()->first()) === [201, 507], 'Global tus reservation oversubscribed.');
$upload = ResumableUpload::query()->sole();
check($upload->length === 8 && $upload->offset === 0, 'Unexpected reserved length.');
pass('real native tus admission: two users contend for global spool quota');
$patch = ['kind' => 'tus-patch', 'user' => $upload->user_id, 'upload' => $upload->id];
check(race([$patch, $patch], fn () => User::query()->whereKey($upload->user_id)->lockForUpdate()->firstOrFail()) === [204, 409], 'Concurrent tus PATCH accepted duplicate offset.');
check($upload->fresh()->offset === 4, 'Duplicate writer advanced offset.');
$action = app(ManageResumableUpload::class);
$user = User::findOrFail($upload->user_id);
$action->append($user, $upload->id, 4, 'efgh');
check(hash_file('sha256', $private.'/tus-spool/'.$upload->id.'/payload') === hash('sha256', 'abcdefgh'), 'Resumed payload differs.');
$claimJob = ['kind' => 'tus-claim'];
check(race([$claimJob, $claimJob], fn () => ResumableUpload::query()->whereKey($upload->id)->lockForUpdate()->firstOrFail()) === [200, 409], 'Concurrent part claims acquired same lease.');
check($upload->fresh()->telegram_attempts === 1 && $upload->fresh()->telegram_lease_token !== null, 'Part lease checkpoint mismatch.');
pass('real native pipeline: two competing workers acquire exactly one part lease');
$action->terminate($user, $upload->id);
check($upload->fresh()->state === 'retiring' && file_exists($private.'/tus-spool/'.$upload->id.'/payload'), 'Retirement removed in-flight part source.');
$upload->fresh()->forceFill(['telegram_lease_expires_at' => now()->subSecond()])->save();
$action->expire($upload->id);
check(ResumableUpload::query()->count() === 0 && ! file_exists($private.'/tus-spool/'.$upload->id), 'Retired spool not removed.');
pass('real native tus PATCH: two competing writers, exact resume and retirement');

$ready = $action->create($user, new CreateResumableUploadData(8, $upload->telegram_connection_id, null, 'publication.bin', ''));
$action->append($user, $ready->id, 0, 'abcdefgh');
$ready->refresh()->forceFill(['telegram_state' => 'parts_ready', 'telegram_acked_bytes' => 8,
    'telegram_file_id' => 741, 'telegram_self_id' => 123456, 'telegram_dc' => -4, 'telegram_authorized_media_dc' => -4,
    'telegram_route' => str_repeat('a', 64), 'telegram_started_at' => now(),
    'telegram_part_digests' => [hash('sha256', 'abcdefgh')], 'telegram_source_digests' => [hash('sha256', 'abcdefgh')]])->save();
$publicationJob = ['kind' => 'tus-publication-claim'];
$publicationLock = fn () => ResumableUpload::query()->whereKey($ready->id)->lockForUpdate()->firstOrFail();
check(race([$publicationJob, $publicationJob], $publicationLock) === [200, 409], 'Concurrent publication claims acquired same lease.');
$ready->refresh();
check($ready->publication_random_id !== null && $ready->publication_attempts === 1 && $ready->telegram_state === 'finalizing', 'Publication claim checkpoint mismatch.');
$randomId = $ready->publication_random_id;
$ready->forceFill(['telegram_lease_expires_at' => now()->subSecond()])->save();
check(race([$publicationJob, $publicationJob], $publicationLock) === [200, 409], 'Concurrent recovery claims acquired same lease.');
check($ready->fresh()->publication_random_id === $randomId && $ready->fresh()->publication_attempts === 2, 'Publication random ID changed on lease recovery.');
$action->terminate($user, $ready->id);
$ready->refresh()->forceFill(['telegram_lease_expires_at' => now()->subSecond()])->save();
$action->expire($ready->id);
check(ResumableUpload::query()->count() === 0, 'Publication preflight reservation cleanup failed.');
pass('real native publication: exactly one competing claim and stable random ID after abandoned lease');

// Owner retry is serialized with other retries and fresh worker claims.
$failed = $action->create($user, new CreateResumableUploadData(8, $upload->telegram_connection_id, null, 'retry.bin', ''));
$action->append($user, $failed->id, 0, 'abcdefgh');
$failed->refresh()->forceFill(['telegram_state' => 'failed', 'telegram_error' => 'timeout',
    'telegram_attempts' => 5, 'publication_random_id' => 98765])->save();
$retryJob = ['kind' => 'tus-retry', 'user' => $user->id, 'upload' => $failed->id];
$ownerLock = fn () => User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
check(race([$retryJob, $retryJob], $ownerLock) === [204, 409], 'Concurrent owner retry reset budget twice.');
check($failed->fresh()->telegram_attempts === 0 && $failed->fresh()->publication_random_id === 98765, 'Retry changed reserved publication identity.');
check(race([$retryJob, $claimJob], fn () => ResumableUpload::query()->whereKey($failed->id)->lockForUpdate()->firstOrFail()) === [200, 409], 'Retry bypassed claimed part state.');
$failed->refresh();
check($failed->telegram_attempts === 1 && $failed->telegram_lease_token !== null, 'Retry reset a new worker lease.');
$action->terminate($user, $failed->id);
check($failed->fresh()->state === 'retiring' && file_exists($private.'/tus-spool/'.$failed->id.'/payload'), 'Retirement removed retried source under lease.');
$failed->fresh()->forceFill(['telegram_lease_expires_at' => now()->subSecond()])->save();
$action->expire($failed->id);
check(ResumableUpload::query()->count() === 0, 'Retry reservation cleanup failed.');
pass('real native retry: competing owners, worker lease fencing and deferred retirement');

$quotaOwner = User::factory()->create();
$quotaChat = TelegramConnection::factory()->connected()->create(['user_id' => $quotaOwner->id]);
$quotaChat->forceFill(['storage_limit_bytes' => 10])->save();
$tusQuotaJob = ['kind' => 'tus-create', 'user' => $quotaOwner->id, 'connection' => $quotaChat->id, 'global_bytes' => 100];
check(race([$tusQuotaJob, $tusQuotaJob], fn () => User::query()->whereKey($quotaOwner->id)->lockForUpdate()->firstOrFail()) === [201, 409], 'Concurrent TUS destination quota oversubscribed.');
$quotaUpload = ResumableUpload::query()->where('user_id', $quotaOwner->id)->sole();
check($quotaUpload->length === 8, 'Wrong destination reservation.');
$action->terminate($quotaOwner, $quotaUpload->id);
check(ResumableUpload::query()->count() === 0, 'Destination quota fixture cleanup failed.');
pass('connection quota: competing TUS reservations admit exactly one within destination limit');
$mixedOwner = User::factory()->create();
$mixedChat = TelegramConnection::factory()->connected()->create(['user_id' => $mixedOwner->id, 'encryption_mode' => 'none']);
$mixedChat->forceFill(['storage_limit_bytes' => 10])->save();
$mixedShare = app(ManageFileShares::class)->save($plainOwner, new FileShareData($copySettings));
$mixedCopy = [...$copyJob, 'token' => basename($mixedShare['url']), 'recipient' => $mixedOwner->id,
    'destination' => $mixedChat->id, 'request' => uuid(), 'name' => 'mixed-quota.txt'];
$mixedTus = ['kind' => 'tus-create', 'user' => $mixedOwner->id, 'connection' => $mixedChat->id, 'global_bytes' => 100];
$mixedResults = race([$mixedCopy, $mixedTus], fn () => User::query()->whereKey($mixedOwner->id)->lockForUpdate()->firstOrFail());
check(in_array($mixedResults, [[200, 409], [201, 422]], true), 'Mixed copy and TUS admissions oversubscribed destination.');
$mixedUsed = app(StorageAccounting::class)->totals($mixedOwner, $mixedChat->id)['used_bytes'];
check($mixedUsed === ($mixedResults === [200, 409] ? 7 : 8), 'Mixed reservation accounting mismatch.');
foreach (ResumableUpload::query()->where('user_id', $mixedOwner->id)->get() as $mixedUpload) {
    $action->terminate($mixedOwner, $mixedUpload->id);
}
check(ResumableUpload::query()->count() === 0, 'Mixed quota fixture cleanup failed.');
pass('connection quota: independent shared copy and TUS admissions share the same logical capacity');

// Weighted admission across different uploads/accounts and independent
// PostgreSQL sessions. No transport call or real credentials are involved.
$shared = TelegramConnection::factory()->connected()->create(['user_id' => $user->id]);
$sharedSecond = TelegramConnection::factory()->connected()->create(['user_id' => User::factory()->create()->id,
    'telegram_account_id' => $shared->telegram_account_id]);
$other = TelegramConnection::factory()->connected()->create(['user_id' => $user->id]);
$rows = [];
foreach ([$shared, $sharedSecond, $shared, $other, $other, $other] as $connection) {
    $rows[] = ResumableUpload::factory()->create(['telegram_connection_id' => $connection->id,
        'length' => 4 * 524288, 'offset' => 4 * 524288, 'state' => 'received']);
}
$capacityConfig = ['resumable-upload.parallel_parts' => 4,
    'resumable-upload.max_global_parts' => 8, 'resumable-upload.reserved_global_parts' => 2,
    'resumable-upload.max_account_parts' => 5, 'resumable-upload.reserved_account_parts' => 1];
$weightedJob = ['kind' => 'tus-claim', 'capacity' => $capacityConfig];
$gate = fn () => DB::table('resumable_upload_capacity')->where('id', 1)->lockForUpdate()->first();
check(race(array_fill(0, 6, $weightedJob), $gate) === [200, 200, 409, 409, 409, 409], 'Weighted forwarding admission oversubscribed.');
$leases = ResumableUpload::query()->where('telegram_lease_expires_at', '>', now());
check((int) (clone $leases)->sum('telegram_lease_slots') === 6, 'Global weighted capacity mismatch.');
check((clone $leases)->distinct()->count('telegram_account_id') === 2, 'Saturated account blocked another account.');
check((clone $leases)->selectRaw('telegram_account_id, sum(telegram_lease_slots) AS slots')->groupBy('telegram_account_id')->get()
    ->every(fn ($row) => (int) $row->slots <= 4), 'Account weighted capacity mismatch.');
check(ResumableUpload::query()->whereNull('telegram_lease_token')->where('telegram_attempts', '!=', 0)->doesntExist(), 'Capacity losers consumed attempts.');
pass('weighted TUS admission: six independent contenders, global and per-account budgets, reserved headroom');
$old = (clone $leases)->orderByDesc('telegram_lease_slots')->firstOrFail();
$old->forceFill(['telegram_lease_expires_at' => now()->subSecond()])->save();
check(race(array_fill(0, 4, $weightedJob), $gate) === [200, 409, 409, 409], 'Expired capacity was not reclaimed exactly once.');
check((int) (clone $leases)->sum('telegram_lease_slots') === 6, 'Reclaimed global capacity mismatch.');
check($old->fresh()->telegram_lease_expires_at->lte(now()), 'Oldest unserved upload did not get capacity before abandoned upload.');
check(ResumableUpload::query()->where('telegram_claim_order', '>', 0)->count() === 3, 'Durable fair dispatch order not preserved.');
pass('weighted TUS admission: expired lease recovery and oldest-unserved scheduling');

// Real PostgreSQL row-lock contention on one encrypted migration entry.
$migrationOwner = User::factory()->create();
$migrationFrom = TelegramConnection::factory()->connected()->create(['user_id' => $migrationOwner->id, 'encryption_mode' => 'contents']);
$migrationTo = TelegramConnection::factory()->connected()->create(['user_id' => $migrationOwner->id, 'encryption_mode' => 'contents']);
$sourceHeader = 'ROXIF001'.str_repeat('a', 32).pack('JJNN', 7, $migrationFrom->id, 1048576, 0);
$sourceBytes = $sourceHeader.str_repeat('a', 23);
$migrationSource = File::factory()->uploaded()->create(['user_id' => $migrationOwner->id, 'telegram_connection_id' => $migrationFrom->id,
    'telegram_account_id' => $migrationFrom->telegram_account_id, 'telegram_chat_id' => $migrationFrom->chat_id,
    'telegram_message_id' => 101, 'encryption_header' => base64_encode($sourceHeader), 'size' => strlen($sourceBytes), 'checksum' => hash('sha256', $sourceBytes)]);
$planAction = app(ManageEncryptedCopyPlans::class);
$migrationBatch = uuid();
$migrationEntries = [['source_id' => $migrationSource->id, 'connection_id' => $migrationTo->id]];
$planAction->create($migrationOwner, $migrationBatch, $migrationEntries);
$migrationJob = ['kind' => 'encrypted-plan-upload', 'user' => $migrationOwner->id, 'connection' => $migrationTo->id, 'batch' => $migrationBatch, 'salt' => 'b'];
$migrationLock = fn () => User::query()->whereKey($migrationOwner->id)->lockForUpdate()->firstOrFail();
check(race([$migrationJob, [...$migrationJob, 'salt' => 'c']], $migrationLock) === [202, 409], 'Competing encrypted ciphertext reservations did not fence the loser.');
$receipt = $planAction->show($migrationOwner, $migrationBatch)['entries'][0];
check(FileOperation::query()->where('user_id', $migrationOwner->id)->where('operation', 'upload')->count() === 1
    && File::query()->where('user_id', $migrationOwner->id)->count() === 2 && $receipt['operation_id'] !== null, 'Encrypted plan published more than one receipt.');
pass('encrypted migration: different concurrent ciphertext candidates reserve exactly one file');
$cancelBatch = uuid();
$planAction->create($migrationOwner, $cancelBatch, $migrationEntries);
$cancelJob = ['kind' => 'encrypted-plan-cancel', 'user' => $migrationOwner->id, 'batch' => $cancelBatch];
$results = race([[...$migrationJob, 'batch' => $cancelBatch], $cancelJob], $migrationLock);
check(in_array($results, [[202, 204], [204, 409]], true), 'Unexpected encrypted cancellation/reservation race.');
$cancelledPlan = $planAction->show($migrationOwner, $cancelBatch);
check($cancelledPlan['cancelled'] && ($cancelledPlan['entries'][0]['operation_id'] !== null) === ($results === [202, 204]), 'Cancellation lost or fabricated a committed receipt.');
pass('encrypted migration: competing cancellation preserves only already committed receipts');
$tusBatch = uuid();
$planAction->create($migrationOwner, $tusBatch, $migrationEntries);
$tusMigration = [...$migrationJob, 'kind' => 'encrypted-plan-tus', 'batch' => $tusBatch];
check(race([$tusMigration, [...$tusMigration, 'salt' => 'c']], $migrationLock) === [201, 409], 'Competing migration TUS reservations admitted different ciphertext.');
$tusReceipt = $planAction->show($migrationOwner, $tusBatch)['entries'][0];
check($tusReceipt['tus_id'] === $tusReceipt['tus_candidate'] && ResumableUpload::query()->where('user_id', $migrationOwner->id)->count() === 1, 'Expected exactly one planned TUS reservation.');
pass('encrypted migration TUS: competing different ciphertext reservations use one preallocated receipt');
$transportBatch = uuid();
$planAction->create($migrationOwner, $transportBatch, $migrationEntries);
$transportRace = race([[...$migrationJob, 'batch' => $transportBatch], [...$tusMigration, 'batch' => $transportBatch]], $migrationLock);
check(in_array($transportRace, [[201, 409], [202, 409]], true), 'Mixed transport reservation bypassed migration fence.');
$transportReceipt = $planAction->show($migrationOwner, $transportBatch)['entries'][0];
check(($transportReceipt['operation_id'] !== null) !== isset($transportReceipt['tus_id']), 'Both migration transports admitted a receipt.');
pass('encrypted migration: native TUS and multipart contend for the same entry');
$restoreOwner = User::factory()->create();
$restoreDirectory = Directory::factory()->create(['user_id' => $restoreOwner->id]);
$restoreFile = File::factory()->uploaded()->create(['user_id' => $restoreOwner->id, 'directory_id' => $restoreDirectory->id]);
$restoreFile->delete();
$restoreDirectory->delete();
check(race([['kind' => 'restore-deleting-file', 'file' => $restoreFile->id]], function () use ($restoreOwner, $restoreFile): void {
    User::query()->whereKey($restoreOwner->id)->lockForUpdate()->firstOrFail();
    File::withTrashed()->whereKey($restoreFile->id)->update(['status' => 'deleting']);
}) === [422], 'Stale file restore crossed permanent deletion admission.');
check(File::withTrashed()->findOrFail($restoreFile->id)->trashed(), 'Stale file restore exposed deleted source.');
pass('storage retirement: stale restore cannot cross owner-locked file deletion');
check(race([['kind' => 'restore-purging-directory', 'directory' => $restoreDirectory->id]], function () use ($restoreOwner, $restoreDirectory): void {
    User::query()->whereKey($restoreOwner->id)->lockForUpdate()->firstOrFail();
    Directory::withTrashed()->whereKey($restoreDirectory->id)->update(['purging' => true]);
}) === [422], 'Stale directory restore crossed permanent deletion admission.');
check(Directory::withTrashed()->findOrFail($restoreDirectory->id)->trashed(), 'Stale directory restore exposed deleted folder.');
pass('storage retirement: stale restore cannot cross owner-locked directory purge');
$review = FileOperation::factory()->create(['operation' => 'delete', 'status' => 'retrying', 'available_at' => now()->subSecond(),
    'metadata' => ['storage_retirement' => ['remote_delete_started_at' => now()->subMinutes(5)->toIso8601String(), 'review_requested' => true, 'review_attempts' => 1, 'review_limit' => 3]]]);
$reviewJob = ['kind' => 'retirement-review-lease', 'operation' => $review->id];
check(race([$reviewJob, $reviewJob], fn () => FileOperation::query()->lockForUpdate()->findOrFail($review->id)) === [200, 409], 'Competing retirement probes acquired multiple execution leases.');
check($review->fresh()->lease_expires_at->isFuture(), 'The winning retirement probe did not retain its lease.');
pass('storage retirement: two independent due probe workers admit exactly one lease');
echo 'All PostgreSQL concurrency primitive checks passed.'.PHP_EOL;
