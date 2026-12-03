<?php

namespace Tests\Live;

use Amp\Http\Server\Driver\SocketClient;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\Socket\ResourceSocket;
use App\Domains\Telegram\Models\TelegramAccount;
use App\Domains\Telegram\Runtime\MadelineProtoIpcTransfer;
use App\Domains\Telegram\Runtime\MadelineProtoTransferDeadline;
use App\Domains\Telegram\Runtime\PersonalSessionActivity;
use App\Domains\Telegram\Runtime\PersonalTelegramRuntimeManager;
use App\Domains\Telegram\Runtime\TrackedPersonalMusicStream;
use danog\MadelineProto\API;
use GuzzleHttp\Psr7\Uri;
use RuntimeException;

final class QaConcurrentMusicRange
{
    /** No persistent Telegram message: use a real uploaded audio document. */
    public static function prepare(API $api, string $root): array
    {
        $path = $root.'/qa-audio.wav';
        // Deterministic, valid mono PCM audio, approximately 3 MiB.
        $pcm = str_repeat(pack('v*', 0, 1000, 2000, 1000, 0, 64536, 63536, 64536), 196608);
        $bytes = 'RIFF'.pack('V', 36 + strlen($pcm)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16).'data'.pack('V', strlen($pcm)).$pcm;
        file_put_contents($path, $bytes);
        $uploaded = MadelineProtoIpcTransfer::forApi($api)->upload(
            static fn (int $offset, int $length): string => substr($bytes, $offset, $length),
            strlen($bytes), 'audio/wav', 'qa-audio.wav', static fn (float $percent) => null,
            new MadelineProtoTransferDeadline(180),
        );
        $media = $api->messages->uploadMedia(peer: 'me', media: [
            '_' => 'inputMediaUploadedDocument', 'file' => $uploaded,
            'mime_type' => 'audio/wav', 'attributes' => [
                ['_' => 'documentAttributeFilename', 'file_name' => 'qa-audio.wav'],
                ['_' => 'documentAttributeAudio', 'duration' => 98, 'title' => 'Isolated QA tone'],
            ],
        ], floodWaitLimit: 0);
        if (($media['_'] ?? null) !== 'messageMediaDocument' || ($media['document']['size'] ?? null) !== strlen($bytes)) {
            throw new RuntimeException('Unexpected QA audio document.');
        }
        // Telegram document file_reference is binary; JSON cannot round-trip it.
        file_put_contents($root.'/qa-audio-media.serialized', serialize($media));

        return $media;
    }

    public static function open(PersonalTelegramRuntimeManager $manager, TelegramAccount $account, array $media, int $size, int $start, int $end, ?PersonalSessionActivity &$activity): Response
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('Cannot create private request socket.');
        }
        $socket = ResourceSocket::fromServerSocket($pair[0]);
        $request = new Request(new SocketClient($socket), 'GET', new Uri('http://127.0.0.1/qa-audio'), ['range' => "bytes=$start-$end"]);
        try {
            $response = $manager->musicOperation($account, static function (API $api, PersonalSessionActivity $current) use ($media, $request, $size, &$activity): Response {
                $activity = $current;

                return TrackedPersonalMusicStream::response($api, $media, $request, $size, 'audio/wav', 'qa-audio.wav', $current);
            });
        } finally {
            $socket->close();
            fclose($pair[1]);
        }
        if ($response->getStatus() !== 206 || $response->getHeader('content-range') !== "bytes $start-$end/$size"
            || $response->getHeader('content-length') !== (string) ($end - $start + 1)) {
            throw new RuntimeException('Incorrect live audio HTTP Range contract.');
        }

        return $response;
    }

    /** Measure and authenticate the same bounded range before/during/after upload. */
    public static function measure(PersonalTelegramRuntimeManager $manager, TelegramAccount $account, array $media, string $root, string $phase): void
    {
        if (! in_array($phase, ['baseline', 'mixed', 'recovered'], true)) {
            throw new RuntimeException('Unexpected measurement phase.');
        }
        $original = file_get_contents($root.'/qa-audio.wav');
        $start = 2 * 1024 * 1024;
        $length = 65536;
        $activity = null;
        $started = hrtime(true);
        $response = self::open($manager, $account, $media, strlen($original), $start, $start + $length - 1, $activity);
        $deadline = new MadelineProtoTransferDeadline(90);
        $body = $response->getBody();
        $bytes = $body->read($deadline);
        $first = hrtime(true);
        if ($bytes === null || $bytes === '') {
            throw new RuntimeException('Missing measured audio bytes.');
        }
        while (($chunk = $body->read($deadline)) !== null) {
            $bytes .= $chunk;
            if (strlen($bytes) > $length) {
                throw new RuntimeException('Measured audio exceeded requested range.');
            }
        }
        $ended = hrtime(true);
        if ($bytes !== substr($original, $start, $length)) {
            throw new RuntimeException('Measured audio range integrity mismatch.');
        }
        $record = ['phase' => $phase, 'pid' => getmypid(), 'started_ns' => $started,
            'first_ns' => $first, 'ended_ns' => $ended, 'bytes' => strlen($bytes),
            'ttfb_ms' => round(($first - $started) / 1e6, 3),
            'total_ms' => round(($ended - $started) / 1e6, 3),
            'caller_rss_bytes' => QaPipelineBenchmark::rssBytes(), 'sha256' => hash('sha256', $bytes)];
        $path = $root.'/music-range-'.$phase.'.json';
        if (file_put_contents($path.'.tmp', json_encode($record, JSON_THROW_ON_ERROR), LOCK_EX) === false
            || ! rename($path.'.tmp', $path)) {
            throw new RuntimeException('Could not persist music measurement.');
        }
    }

    public static function read(Response $response, int $size): string
    {
        $result = '';
        $deadline = new MadelineProtoTransferDeadline(180);
        while (($chunk = $response->getBody()->read($deadline)) !== null) {
            $result .= $chunk;
            if (strlen($result) > $size) {
                throw new RuntimeException('Audio range exceeded bounds.');
            }
        }
        if (strlen($result) !== $size) {
            throw new RuntimeException('Truncated audio range.');
        }

        return $result;
    }
}
