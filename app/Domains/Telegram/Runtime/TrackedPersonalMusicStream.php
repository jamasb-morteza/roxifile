<?php

namespace App\Domains\Telegram\Runtime;

use Amp\ByteStream\Pipe;
use Amp\ByteStream\WritableStream;
use Amp\CancelledException;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use danog\MadelineProto\API;
use danog\MadelineProto\MTProtoTools\ResponseInfo;
use Throwable;

use function Amp\async;

/** Like the vendor range response, but track the actual producer future. */
final class TrackedPersonalMusicStream
{
    /** @param array<string, mixed> $media */
    public static function response(API $api, array $media, Request $request, int $size, string $mime, string $name, PersonalSessionActivity $activity): Response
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
        });
    }

    /** @param array<non-empty-string, string|list<string>> $headers
     * @param  callable(WritableStream): void  $download
     */
    public static function produce(int $status, array $headers, PersonalSessionActivity $activity, callable $download): Response
    {
        $pipe = new Pipe(1024 * 1024);
        $source = $pipe->getSource();
        $sink = $pipe->getSink();
        $response = new Response($status, $headers, $source);
        $response->onDispose($source->close(...));
        $release = $activity->retain();
        async(static function () use ($sink, $download, $release, $activity): void {
            try {
                $download($sink);
            } catch (Throwable $error) {
                $decision = ErrorClassifier::classify($error);
                if ($error instanceof CancelledException || ($decision->retryable && in_array($decision->kind, ['timeout', 'network'], true))) {
                    $activity->inhibitReconnect();
                }
            } finally {
                try {
                    $sink->close();
                } finally {
                    $release();
                }
            }
        })->ignore();

        return $response;
    }
}
