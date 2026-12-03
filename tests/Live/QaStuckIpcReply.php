<?php

namespace Tests\Live;

use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Telegram\Runtime\PersonalSessionFence;
use danog\MadelineProto\Ipc\Client;
use Illuminate\Support\Facades\DB;
use RuntimeException;

use function Amp\delay;

/** Isolated fault injection INSIDE the real tracked IPC future, after an actual ACK. */
final class QaStuckIpcReply
{
    public static function call(Client $client, string $method, array $args): mixed
    {
        if (getenv('ROXI_QA_TUS_STUCK_RECOVERY') !== '1' || getenv('ROXI_QA_TUS_PARALLEL_RECOVERY') !== '1') {
            throw new RuntimeException('Explicit stuck reply fixture required.');
        }

        $part = $args[1] ?? [];
        if (in_array('--resume', $_SERVER['argv'], true) || $method !== 'methodCallAsyncRead'
            || ($args[0] ?? null) !== 'upload.saveFilePart' || ($part['file_part'] ?? null) !== 1) {
            return $client->__call($method, $args);
        }

        ProductionLikeIsolation::verify();
        $root = ProductionLikeIsolation::root();
        $name = getenv('ROXI_QA_SESSION_ROOT').'/session';
        if (file_get_contents($name.'.roxi-activity') !== "active\n" || PersonalSessionFence::daemonStopped($name)) {
            throw new RuntimeException('Expected dedicated fenced live IPC.');
        }

        $started = hrtime(true);
        $reply = $client->__call($method, $args);
        if ($reply !== true) {
            throw new RuntimeException('Expected actual successful Telegram ACK.');
        }
        $record = ['id' => (string) $part['file_id'], 'part' => 1,
            'digest' => hash('sha256', $part['bytes']), 'pid' => getmypid(),
            'started_ns' => $started, 'accepted_ns' => hrtime(true)];
        $line = json_encode($record, JSON_THROW_ON_ERROR).PHP_EOL;
        $file = fopen($root.'/remote-calls.jsonl', 'ab');
        if ($file === false || ! flock($file, LOCK_EX) || fwrite($file, $line) !== strlen($line)
            || ! fflush($file) || ! fsync($file)) {
            throw new RuntimeException('Stuck reply journal failed.');
        }
        fclose($file);
        $until = hrtime(true) + 60_000_000_000;
        do {
            $row = ResumableUpload::query()->sole();
            if (DB::table('resumable_upload_parts')->where('upload_id', $row->id)
                ->where('generation', $row->telegram_generation)->where('part_index', 2)
                ->where('acknowledged', true)->exists()) {
                break;
            }
            if (hrtime(true) >= $until) {
                throw new RuntimeException('Second part did not commit.');
            }
            delay(0.02);
        } while (true);
        touch($root.'/remote-accepted-before-ack');
        // Keep the *actual* tracked future unresolved beyond RPC and drain
        // deadlines; the QA worker must exit itself. No indefinite test hang.
        delay(240);
        throw new RuntimeException('Controlled recovery failed to exit before fixture deadline.');
    }
}
