<?php

namespace App\Domains\Telegram\Runtime;

use Amp\ByteStream\Pipe;
use Amp\ByteStream\WritableStream;
use Amp\CancelledException;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use danog\MadelineProto\API;
use danog\MadelineProto\MTProtoTools\ResponseInfo;
use Illuminate\Support\Facades\Log;
use Throwable;

use function Amp\async;

/** Like the vendor range response, but track the actual producer future. */
final class TrackedPersonalMusicStream
{
    /** @param array<string, mixed> $media */
    public static function response(API $api, array $media, Request $request, int $size, string $mime, string $name, PersonalSessionActivity $activity, ?array $routeScope = null): Response
    {
        $info = $api->getDownloadInfo($media) + ['size' => $size, 'mime' => $mime];
        $info['name'] = $name;
        $range = ResponseInfo::parseHeaders($request->getMethod(), array_map(static fn (array $headers) => $headers[0], $request->getHeaders()), $info);
        if (! $range->shouldServe()) {
            return new Response($range->getCode(), $range->getHeaders(), in_array($range->getCode(), [200, 206], true) ? '' : $range->getCodeExplanation());
        }
        [$start, $end] = $range->getServeRange();

        return self::produce($range->getCode(), $range->getHeaders(), $activity, static function (WritableStream $sink) use ($api, $info, $start, $end): void {
            $api->downloadToStream($info, $sink, null, $start, $end);
        }, (bool) config('resumable-upload.music_aware_adaptive_enabled') && (bool) config('resumable-upload.music_latency_adaptive_enabled'), (bool) config('resumable-upload.profile_parts'), $routeScope);
    }

    /** @param array<non-empty-string, string|list<string>> $headers
     * @param  callable(WritableStream): void  $download
     */
    public static function produce(int $status, array $headers, PersonalSessionActivity $activity, callable $download, bool $measureLatency = false, bool $profileLatency = false, ?array $routeScope = null): Response
    {
        $pipe = new Pipe(1024 * 1024);
        $source = $pipe->getSource();
        $sink = $pipe->getSink();
        $response = new Response($status, $headers, $source);
        $response->onDispose($source->close(...));
        $release = $activity->retainMusic();
        $signal = $measureLatency ? $activity->musicLatency() : null;
        $sample = $signal?->begin($activity->musicBaselineEligible(), $activity->nativeEpoch());
        $producer = $signal === null ? $sink : new FirstByteMusicSink($sink, static fn () => $signal->firstByte($sample));
        async(static function () use ($sink, $source, $producer, $download, $release, $activity, $signal, $sample, $profileLatency, $routeScope): void {
            $success = false;
            try {
                $download($producer);
                $success = true;
            } catch (Throwable $error) {
                $decision = ErrorClassifier::classify($error);
                if ($routeScope !== null && ! $source->isClosed() && in_array($decision->kind, ['network', 'timeout', 'flood_wait', 'rate_limit'], true)) {
                    try {
                        app(TransferRouteHealth::class)->exception($routeScope, $error);
                    } catch (Throwable) {
                        // Advisory route health must not strand the producer or its fence.
                    }
                }
                if ($error instanceof CancelledException || ($decision->retryable && in_array($decision->kind, ['timeout', 'network'], true))) {
                    $activity->inhibitReconnect();
                }
            } finally {
                try {
                    $sink->close();
                } finally {
                    $diagnostics = null;
                    try {
                        if ($signal !== null) {
                            $epoch = $activity->nativeEpoch();
                            $details = $profileLatency ? $signal->sampleDiagnostics($sample, $epoch) : [];
                            $signal->finish($sample, $success, $epoch);
                            if ($profileLatency) {
                                $diagnostics = [...$details, ...$signal->diagnostics(), 'success' => $success];
                            }
                        }
                    } finally {
                        $release();
                    }
                    if ($diagnostics !== null) {
                        try {
                            Log::debug('TUS music latency signal', $diagnostics);
                        } catch (Throwable) {
                            // QoS diagnostics must not interfere with stream completion.
                        }
                    }
                }
            }
        })->ignore();

        return $response;
    }
}
