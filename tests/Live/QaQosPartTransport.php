<?php

namespace Tests\Live;

use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\MadelineProtoPartTransport;
use App\Domains\Telegram\Runtime\MadelineProtoTransferDeadline;
use App\Domains\Telegram\Runtime\PersonalSessionActivity;

/** QA-only observer. Never delays, overrides or injects an RPC. */
final class QaQosPartTransport extends MadelineProtoPartTransport
{
    /** @var list<array<string,mixed>> */
    public array $windows = [];

    public function send(TelegramConnection $connection, callable $prepare, MadelineProtoTransferDeadline $deadline): bool
    {
        $started = hrtime(true);
        $ok = false;
        $prepared = null;
        try {
            $ok = parent::send($connection, function (...$args) use ($prepare, &$prepared): array {
                $request = $prepare(...$args);
                $prepared = hrtime(true);

                return $request;
            }, $deadline);

            return $ok;
        } finally {
            // Sequential interval includes RPC and transport return overhead.
            $ended = hrtime(true);
            $this->windows[] = ['started_ns' => $started, 'ended_ns' => $ended,
                'music_at_admission' => null, 'parts' => $prepared === null ? 0 : 1,
                'peak_inflight' => $prepared === null ? 0 : 1, 'success' => $ok,
                'calls' => $prepared === null ? [] : [['started_ns' => $prepared, 'ended_ns' => $ended, 'success' => $ok]]];
        }
    }

    public function sendWindow(TelegramConnection $connection, callable $operation, MadelineProtoTransferDeadline $deadline): bool
    {
        return parent::sendWindow($connection, function ($self, $dc, $route, $rpc, ?PersonalSessionActivity $activity = null) use ($operation): bool {
            $started = hrtime(true);
            $music = $activity?->musicPressure();
            $musicCap = $activity?->musicWidthCap();
            $calls = [];
            $active = 0;
            $peak = 0;
            $ok = false;
            try {
                $ok = $operation($self, $dc, $route, static function ($method, $args, $target) use ($rpc, &$calls, &$active, &$peak): bool {
                    $start = hrtime(true);
                    $active++;
                    $peak = max($peak, $active);
                    $success = false;
                    try {
                        $success = $rpc($method, $args, $target);

                        return $success;
                    } finally {
                        $active--;
                        $calls[] = ['started_ns' => $start, 'ended_ns' => hrtime(true), 'success' => $success];
                    }
                }, $activity);

                return $ok;
            } finally {
                $this->windows[] = ['started_ns' => $started, 'ended_ns' => hrtime(true),
                    'music_at_admission' => $music, 'music_signal_cap' => $musicCap, 'parts' => count($calls), 'peak_inflight' => $peak,
                    'success' => $ok, 'calls' => $calls];
            }
        }, $deadline);
    }
}
