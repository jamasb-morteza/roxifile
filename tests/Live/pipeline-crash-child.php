<?php

use App\Domains\Telegram\Runtime\MadelineProtoPartTransport;
use App\Domains\Telegram\Runtime\MadelineProtoTransferDeadline;
use App\Domains\Telegram\Runtime\PersonalTelegramRuntimeManager;
use App\Domains\Telegram\Runtime\RoxiRuntime;
use Illuminate\Contracts\Console\Kernel;
use Tests\Live\QaMtprotoSession;
use Tests\Live\QaPipelinePartCheckpoint;

$root = getenv('ROXI_SHARING_QA_ROOT');
$state = getenv('ROXI_QA_SESSION_ROOT');
if (! is_string($root) || ! preg_match('~^/tmp/roxifile-sharing-qa\.[A-Za-z0-9]{8}$~D', $root)
    || realpath($root) !== $root || getcwd() !== $root || (fileperms($root) & 0777) !== 0700
    || getenv('APP_BASE_PATH') !== $root || getenv('APP_ENV') !== 'testing'
    || getenv('DB_DATABASE') !== ':memory:' || is_file($root.'/.env')
    || getenv('ROXI_QA_PIPELINE') !== '7' || getenv('ROXI_QA_TRANSPORT') !== 'live'
    || ! is_string($state) || is_file($state.'/pending.json')
    || ! in_array($argv[1] ?? '', ['initial', 'resume'], true)) {
    throw new RuntimeException('Dedicated isolated crash fixture required.');
}
$loader = require $root.'/vendor/autoload.php';
$loader->setPsr4('Tests\\', [$root.'/tests']);
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$session = new QaMtprotoSession($state);
$session->connect(false, getenv('ROXI_QA_PROTECTED_USERNAME_HASH') ?: null, fixtureBytes: 3145745);
$api = $session->personalApi();
$self = (int) $api->getSelf()['id'];
$transport = new MadelineProtoPartTransport(app(RoxiRuntime::class), app(PersonalTelegramRuntimeManager::class));
$source = file_get_contents(storage_path('crash-source'));
$first = substr($source, 0, 524288);
$last = substr($source, 524288);
$path = storage_path('crash-checkpoint');
$initial = $argv[1] === 'initial';
$checkpoint = null;
$send = function (int $index, string $bytes) use ($transport, $api, $self, $path, $source, $initial, &$checkpoint): void {
    $ok = $transport->sendViaApi($api, function (int $account, int $dc) use ($index, $bytes, $path, $source, $initial, &$checkpoint): array {
        $checkpoint ??= $initial
            ? QaPipelinePartCheckpoint::create($path, $account, $dc, strlen($source))
            : QaPipelinePartCheckpoint::reopen($path, $account, $dc);

        return $checkpoint->request($index, $bytes);
    }, new MadelineProtoTransferDeadline(180), $self);
    if (! $ok) {
        throw new RuntimeException('Telegram rejected part.');
    }
    if ($initial) {
        // The parent kills this process after the actual remote ACK, before local commit.
        touch(storage_path('crash-accepted'));
        \Amp\delay(60);
        throw new RuntimeException('Crash injection missed.');
    }
    $checkpoint->markAcknowledged($index, $bytes);
};
$send(0, $first);
$send(1, $last);
$transport->sendViaApi($api, function ($account, $dc, $route, $rpc) use ($checkpoint, $source, $session): bool {
    $name = 'roxifile-crash-qa.bin';
    $media = $rpc('messages.uploadMedia', [
        'peer' => ['_' => 'inputPeerSelf'],
        'media' => ['_' => 'inputMediaUploadedDocument',
            'file' => ['_' => 'inputFile', 'id' => $checkpoint->fileId(), 'parts' => 2, 'name' => $name, 'md5_checksum' => md5($source)],
            'mime_type' => 'application/octet-stream',
            'attributes' => [['_' => 'documentAttributeFilename', 'file_name' => $name]]],
    ], abs($dc));
    $session->download($media, storage_path('crash-result'));

    return true;
}, new MadelineProtoTransferDeadline(180), $self, true);
$session->restoreTransport();
