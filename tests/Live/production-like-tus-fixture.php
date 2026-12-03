<?php

use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Enums\TelegramAccountStatus;
use App\Domains\Telegram\Enums\TelegramMethod;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Live\ProductionLikeIsolation;
use Tests\Live\QaMtprotoSession;

require __DIR__.'/production-like-autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
ProductionLikeIsolation::verify();
$live = getenv('ROXI_QA_TUS_LIVE_RECOVERY') === '1' && getenv('ROXI_QA_TRANSPORT') === 'live';
if (getenv('ROXI_QA_TUS') !== '1' || (! $live && getenv('ROXI_QA_TRANSPORT') !== 'synthetic')) {
    throw new RuntimeException('Explicit isolated tus QA required.');
}
if (($argv[1] ?? '') === 'seed') {
    $rows = [];
    $self = null;
    if ($live) {
        $state = getenv('ROXI_QA_SESSION_ROOT');
        $qa = new QaMtprotoSession($state);
        $qa->connect(false, getenv('ROXI_QA_PROTECTED_USERNAME_HASH') ?: null, fixtureBytes: 3145745);
        $self = (int) $qa->personalApi()->getSelf()['id'];
        // First adoption must prove the old daemon stopped before acquiring the fence.
        $qa->stopDedicatedPipelineDaemon();
    }
    $systemAccount = ! $live && getenv('ROXI_QA_TUS_RECOVERY') === '1' ? TelegramAccount::factory()->system()->create() : null;
    foreach (['contents_and_metadata', 'none'] as $mode) {
        $password = bin2hex(random_bytes(24));
        $user = User::factory()->create(['password' => Hash::make($password)]);
        $personal = $live ? TelegramAccount::factory()->forUser($user)->create(['status' => TelegramAccountStatus::Connected]) : null;
        $connection = TelegramConnection::factory()->connected()->create(['user_id' => $user->id, 'encryption_mode' => $mode, ...($systemAccount ? ['telegram_account_id' => $systemAccount->id] : []), ...($personal ? ['telegram_account_id' => $personal->id, 'method' => TelegramMethod::Personal, 'chat_id' => $self] : [])]);
        $rows[] = ['credentials' => ['email' => $user->email, 'password' => $password],
            'identity' => ['connectionId' => $connection->id, 'userId' => $user->id]];
    }
    echo json_encode($rows, JSON_THROW_ON_ERROR);
} elseif (($argv[1] ?? '') === 'stop-dirty-daemon' && $live && getenv('ROXI_QA_TUS_DIRTY_RECOVERY') === '1') {
    // Explicit, isolated operator intervention after observing fail-closed deferral.
    $row = ResumableUpload::query()->sole();
    if ($row->telegram_state !== 'retrying' || $row->telegram_error !== 'session_busy'
        || ! is_file(ProductionLikeIsolation::root().'/dirty-worker-paused')) {
        throw new RuntimeException('Dirty recovery barrier not satisfied.');
    }
    $qa = new QaMtprotoSession(getenv('ROXI_QA_SESSION_ROOT'));
    $qa->connect(false, getenv('ROXI_QA_PROTECTED_USERNAME_HASH') ?: null, fixtureBytes: 3145745);
    $name = $qa->personalApi()->getSessionName();
    if ((int) $qa->personalApi()->getSelf()['id'] !== (int) $row->telegram_chat_id
        || file_get_contents($name.'.roxi-activity') !== "active\n") {
        throw new RuntimeException('Unexpected dirty QA session.');
    }
    $qa->stopDedicatedPipelineDaemon();
    // Never edit the activity marker or database lease.
    echo json_encode(['daemon_stopped' => true], JSON_THROW_ON_ERROR);
} elseif (($argv[1] ?? '') === 'published-file' && getenv('ROXI_QA_TUS_CLEANUP') === '1') {
    $file = File::query()->sole();
    $operation = FileOperation::query()->sole();
    echo json_encode(['id' => $file->id, 'uuid' => $file->uuid, 'checksum' => $file->checksum,
        'header' => $file->encryption_header, 'metadata' => $file->metadata['protected_metadata'] ?? null,
        'status' => $file->status->value, 'operation' => $operation->status->value], JSON_THROW_ON_ERROR);
} elseif (($argv[1] ?? '') === 'inspect') {
    if (getenv('ROXI_QA_TUS_PUBLICATION') !== '1' && (File::query()->exists() || FileOperation::query()->exists())) {
        throw new RuntimeException('Candidate ingress unexpectedly created a file or operation.');
    }
    echo json_encode(ResumableUpload::query()->get(['id', 'state', 'offset', 'length', 'checksum', 'protected_metadata', 'encryption_header', 'telegram_acked_bytes', 'telegram_state', 'telegram_file_id', 'telegram_part_digests', 'telegram_pending_digest', 'telegram_lease_token', 'telegram_lease_expires_at', 'telegram_attempts', 'telegram_error', 'telegram_generation', 'telegram_dc', 'telegram_source_digests', 'telegram_generation_reason', 'publication_random_id', 'publication_started_at', 'publication_document_id', 'publication_file_id', 'publication_message_id'])->map(fn ($upload) => [
        'id' => $upload->id, 'state' => $upload->state, 'offset' => $upload->offset,
        'length' => $upload->length, 'checksum' => $upload->checksum,
        'protected_metadata' => $upload->protected_metadata, 'encryption_header' => $upload->encryption_header,
        'acked' => $upload->telegram_acked_bytes, 'telegram_state' => $upload->telegram_state,
        'file_id' => $upload->telegram_file_id === null ? null : (string) $upload->telegram_file_id,
        'digests' => $upload->telegram_part_digests, 'pending' => $upload->telegram_pending_digest,
        'lease' => $upload->telegram_lease_token, 'lease_expires_at' => $upload->telegram_lease_expires_at?->toIso8601String(),
        'attempts' => $upload->telegram_attempts, 'error' => $upload->telegram_error,
        'generation' => $upload->telegram_generation, 'dc' => $upload->telegram_dc,
        'source_digests' => $upload->telegram_source_digests, 'generation_reason' => $upload->telegram_generation_reason,
        'random_id' => $upload->publication_random_id === null ? null : (string) $upload->publication_random_id,
        'send_started' => $upload->publication_started_at !== null,
        'document_id' => $upload->publication_document_id, 'published_file' => $upload->publication_file_id,
        'message_id' => $upload->publication_message_id, 'files' => File::query()->count(), 'operations' => FileOperation::query()->count(),
        'ledger' => getenv('ROXI_QA_TUS_PARALLEL_RECOVERY') === '1'
            ? DB::table('resumable_upload_parts')->where('upload_id', $upload->id)
                ->where('generation', $upload->telegram_generation)->orderBy('part_index')
                ->get(['part_index', 'digest', 'acknowledged', 'attempts'])->map(fn ($part) => [
                    'part' => (int) $part->part_index, 'digest' => $part->digest,
                    'acknowledged' => (bool) $part->acknowledged, 'attempts' => (int) $part->attempts,
                ])->all() : [],
    ]), JSON_THROW_ON_ERROR);
} else {
    throw new RuntimeException('Unknown QA operation.');
}
