<?php

declare(strict_types=1);

use App\Domains\Files\Actions\ManageResumableUpload;
use App\Domains\Files\Data\CreateResumableUploadData;
use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Files\Services\PipelinedUploadSpool;
use App\Domains\Files\Services\ResumableUploadAdmission;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function pass(string $message): void
{
    echo 'PASS '.$message.PHP_EOL;
}

$root = getenv('ROXI_PG_TEST_ROOT');
check(PHP_SAPI === 'cli' && is_string($root) && preg_match('~^/tmp/roxifile-pg-test\.[A-Za-z0-9]{8}$~D', $root) === 1
    && realpath($root) === $root && fileowner($root) === posix_geteuid() && (fileperms($root) & 0777) === 0700, 'Private test cluster required.');
check(getenv('APP_ENV') === 'testing' && getenv('DB_HOST') === $root.'/socket' && getenv('DB_DATABASE') === 'roxi_concurrency'
    && getenv('DB_USERNAME') === 'roxi_test' && getenv('DB_PORT') === '55432' && getenv('DB_URL') === '', 'Unsafe database configuration.');
$probe = new PDO('pgsql:host='.$root.'/socket;port=55432;dbname=roxi_concurrency', 'roxi_test', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
check($probe->query("SELECT current_database() AS db, current_user AS role, current_setting('data_directory') AS data_dir, current_setting('listen_addresses') AS listen, current_setting('unix_socket_directories') AS socket")->fetch(PDO::FETCH_ASSOC)
    === ['db' => 'roxi_concurrency', 'role' => 'roxi_test', 'data_dir' => $root.'/data', 'listen' => '', 'socket' => $root.'/socket'], 'Wrong PostgreSQL server.');
$probe = null;
$app = require __DIR__.'/../../bootstrap/app.php';
$app->useEnvironmentPath($root);
$app->useStoragePath($root.'/storage');
$app->make(Kernel::class)->bootstrap();
check($app->environment('testing') && DB::connection()->getDatabaseName() === 'roxi_concurrency'
    && DB::connection()->getConfig('host') === $root.'/socket' && storage_path() === $root.'/storage', 'Laravel isolation mismatch.');
Http::preventStrayRequests();
config(['resumable-upload.enabled' => true, 'resumable-upload.allow_plaintext' => true, 'resumable-upload.forward_enabled' => true]);
$target = 'database/migrations/2026_12_04_010000_add_resumable_upload_admission_control.php';
$name = basename($target, '.php');
$paths = array_values(array_filter(glob('database/migrations/*.php'), fn ($path) => $path !== $target));
check(Artisan::call('migrate', ['--path' => $paths, '--force' => true]) === 0, 'Prior migrations failed.');
check(! Schema::hasColumn('resumable_upload_capacity', 'admission_paused'), 'Expected pre-admission schema.');
$connection = TelegramConnection::factory()->connected()->create(['encryption_mode' => 'none']);
$user = User::findOrFail($connection->user_id);
$bytes = 'prior-schema-source';
$upload = ResumableUpload::factory()->create(['telegram_connection_id' => $connection->id, 'length' => strlen($bytes), 'offset' => 5]);
$spool = Storage::disk('local')->path('tus-spool/'.$upload->id);
check(str_starts_with($spool, $root.'/storage/'), 'Private spool mismatch.');
check(mkdir(dirname($spool), 0700, true), 'Cannot create private spool root.');
PipelinedUploadSpool::create($spool, strlen($bytes))->append(0, substr($bytes, 0, 5));
DB::table('resumable_upload_capacity')->where('id', 1)->update(['claim_sequence' => 37]);
$original = (array) DB::table('resumable_uploads')->where('id', $upload->id)->first();
check(Artisan::call('migrate', ['--force' => true]) === 0, 'Admission upgrade failed.');
$admission = app(ResumableUploadAdmission::class);
check(! $admission->paused() && (int) DB::table('resumable_upload_capacity')->where('id', 1)->value('claim_sequence') === 37
    && (array) DB::table('resumable_uploads')->where('id', $upload->id)->first() === $original
    && PipelinedUploadSpool::open($spool)->checkpoint()['offset'] === 5, 'Upgrade changed existing reservation or sequence.');
pass('prior schema upgrade preserves reservation, exact spool and claim sequence');

function refusedRollback(string $name): void
{
    try {
        $rc = Artisan::call('migrate:rollback', ['--step' => 1, '--force' => true]);
        check($rc !== 0 && str_contains(Artisan::output(), 'Resolve transfers'), 'Unsafe rollback unexpectedly succeeded.');
    } catch (RuntimeException $error) {
        check(str_contains($error->getMessage(), 'Resolve transfers'), 'Unexpected rollback exception.');
    }
    check(Schema::hasColumn('resumable_upload_capacity', 'admission_paused')
        && DB::table('migrations')->where('migration', $name)->exists(), 'Refused rollback changed schema or migration journal.');
}

$admission->setPaused(true);
DB::purge();
check($admission->paused(), 'Pause lost after reconnect.');
try {
    app(ManageResumableUpload::class)->create($user, new CreateResumableUploadData(8, $connection->id, null, 'blocked.bin', ''));
    throw new RuntimeException('Paused creation succeeded.');
} catch (HttpExceptionInterface $error) {
    check($error->getStatusCode() === 503, 'Unexpected admission response.');
}
refusedRollback($name);
$admission->setPaused(false);
refusedRollback($name);
$admission->setPaused(true);
$uploads = app(ManageResumableUpload::class);
$uploads->append($user, $upload->id, 5, substr($bytes, 5));
check($upload->fresh()->checksum === hash('sha256', $bytes) && file_get_contents($spool.'/payload') === $bytes, 'Resume after upgrade failed.');
pass('pause persists across reconnect; rollback refused for paused and pending states; exact existing upload resumes');

$upload->forceFill(['telegram_state' => 'needs_review', 'publication_started_at' => now(), 'publication_random_id' => 78123])->save();
$backupRows = DB::table('resumable_uploads')->orderBy('id')->get()->toJson();
$backupGate = DB::table('resumable_upload_capacity')->first();
$backup = $root.'/admission.dump';
$pg = ['-h', $root.'/socket', '-p', '55432', '-U', 'roxi_test'];
foreach ([
    ['pg_dump', ...$pg, '--format=custom', '--no-owner', '--no-acl', '-f', $backup, 'roxi_concurrency'],
    ['createdb', ...$pg, 'roxi_restore'],
    ['pg_restore', ...$pg, '--exit-on-error', '--single-transaction', '--no-owner', '--no-acl', '-d', 'roxi_restore', $backup],
] as $command) {
    (new Process($command, timeout: 60))->mustRun();
}
check((fileperms($backup) & 0777) === 0600, 'Backup permissions incorrect.');
$restored = new PDO('pgsql:host='.$root.'/socket;port=55432;dbname=roxi_restore', 'roxi_test', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
check($restored->query('SELECT current_database()')->fetchColumn() === 'roxi_restore', 'Wrong restore target.');
check($restored->query('SELECT admission_paused AND claim_sequence = 37 FROM resumable_upload_capacity WHERE id=1')->fetchColumn() === true, 'Restored gate mismatch.');
check($restored->query("SELECT count(*) FROM resumable_uploads WHERE telegram_state='needs_review' AND publication_random_id=78123")->fetchColumn() === 1, 'Uncertain publication lost in backup.');
$exactRows = 'SELECT jsonb_agg(to_jsonb(r) ORDER BY id)::text FROM resumable_uploads r';
check($restored->query($exactRows)->fetchColumn() === DB::connection()->getPdo()->query($exactRows)->fetchColumn(), 'Restored reservation fields differ.');

check(DB::table('resumable_uploads')->orderBy('id')->get()->toJson() === $backupRows
    && DB::table('resumable_upload_capacity')->first() == $backupGate, 'Backup mutated original database.');
// All writers are quiescent in this isolated rehearsal. Pair the logical
// database snapshot with an exact copy of the corresponding private spool.
$spoolBackup = $root.'/spool-backup';
$spoolRestore = $root.'/spool-restore';
foreach ([$spoolBackup, $spoolRestore] as $copyRoot) {
    check(mkdir($copyRoot, 0700), 'Cannot create private spool snapshot root.');
    $source = $copyRoot === $spoolBackup ? $spool : $spoolBackup;
    foreach (['payload', 'checkpoint', 'writer.lock'] as $entry) {
        check(copy($source.'/'.$entry, $copyRoot.'/'.$entry) && chmod($copyRoot.'/'.$entry, 0600), 'Cannot copy private spool entry.');
    }
}
$snapshot = $restored->query('SELECT length, "offset", checksum FROM resumable_uploads')->fetch(PDO::FETCH_ASSOC);
$restoredSpool = PipelinedUploadSpool::open($spoolRestore);
check($restoredSpool->checkpoint() === ['length' => (int) $snapshot['length'], 'offset' => (int) $snapshot['offset']]
    && hash_file('sha256', $spoolRestore.'/payload') === $snapshot['checksum']
    && file_get_contents($spoolRestore.'/payload') === $bytes, 'Restored spool does not match restored database.');
check(file_get_contents($spool.'/payload') === $bytes && $admission->paused(), 'Original source or gate changed during restore.');
$restored = null;
pass('paired quiescent database and private spool snapshot restored byte-exact; uncertain publication identity preserved');

// Synthetic fixture only: model completed review using an actual confirmed
// receipt shape. No remote call, no manual production reconciliation.
$upload->forceFill(['state' => 'cleaned', 'telegram_state' => 'published',
    'telegram_acked_bytes' => strlen($bytes), 'publication_document_id' => 741,
    'publication_message_id' => 97, 'publication_file_id' => 42,
    'telegram_lease_token' => (string) Str::uuid(), 'telegram_lease_expires_at' => now()->addMinute()])->save();
$admission->setPaused(false);
refusedRollback($name);
$upload->forceFill(['telegram_lease_token' => null, 'telegram_lease_expires_at' => null, 'publication_file_id' => null])->save();
refusedRollback($name);
$upload->forceFill(['publication_file_id' => 42])->save();
// Restore a real confirmed receipt shape and let the normal cleanup command
// perform the actual disk retirement before considering the drain complete.
$upload->forceFill(['state' => 'received'])->save();
check(Artisan::call('files:cleanup-resumable-uploads') === 0 && $upload->fresh()->state === 'cleaned'
    && ! file_exists($spool), 'Confirmed fixture cleanup failed.');

$receipt = (array) DB::table('resumable_uploads')->where('id', $upload->id)->first();
$admission->setPaused(true);
check($admission->status()['drained'], 'Clean receipt incorrectly blocks drain.');
refusedRollback($name);
$admission->setPaused(false);
check(Artisan::call('migrate:rollback', ['--step' => 1, '--force' => true]) === 0
    && ! Schema::hasColumn('resumable_upload_capacity', 'admission_paused')
    && ! DB::table('migrations')->where('migration', $name)->exists(), 'Quiesced rollback failed.');
check((array) DB::table('resumable_uploads')->where('id', $upload->id)->first() === $receipt, 'Rollback changed retained receipt.');
check(Artisan::call('migrate', ['--force' => true]) === 0 && ! $admission->paused()
    && (array) DB::table('resumable_uploads')->where('id', $upload->id)->first() === $receipt, 'Reapply changed receipt.');
pass('active lease and ambiguous publication block rollback; quiesced rollback and reapply preserve receipt');
echo "Admission rollout rehearsal PASSED\n";
