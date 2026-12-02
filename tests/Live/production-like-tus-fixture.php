<?php

use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Hash;
use Tests\Live\ProductionLikeIsolation;

require __DIR__.'/production-like-autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
ProductionLikeIsolation::verify();
if (getenv('ROXI_QA_TUS') !== '1' || getenv('ROXI_QA_TRANSPORT') !== 'synthetic') {
    throw new RuntimeException('Explicit isolated tus QA required.');
}
if (($argv[1] ?? '') === 'seed') {
    $rows = [];
    foreach (['contents_and_metadata', 'none'] as $mode) {
        $password = bin2hex(random_bytes(24));
        $user = User::factory()->create(['password' => Hash::make($password)]);
        $connection = TelegramConnection::factory()->connected()->create(['user_id' => $user->id, 'encryption_mode' => $mode]);
        $rows[] = ['credentials' => ['email' => $user->email, 'password' => $password],
            'identity' => ['connectionId' => $connection->id, 'userId' => $user->id]];
    }
    echo json_encode($rows, JSON_THROW_ON_ERROR);
} elseif (($argv[1] ?? '') === 'inspect') {
    if (File::query()->exists() || FileOperation::query()->exists()) {
        throw new RuntimeException('Candidate ingress unexpectedly created a file or operation.');
    }
    echo json_encode(ResumableUpload::query()->get(['id', 'state', 'offset', 'length', 'checksum', 'protected_metadata', 'encryption_header'])->map(fn ($upload) => [
        'id' => $upload->id, 'state' => $upload->state, 'offset' => $upload->offset,
        'length' => $upload->length, 'checksum' => $upload->checksum,
        'protected_metadata' => $upload->protected_metadata, 'encryption_header' => $upload->encryption_header,
    ]), JSON_THROW_ON_ERROR);
} else {
    throw new RuntimeException('Unknown QA operation.');
}
