<?php

namespace App\Domains\Telegram\Runtime;

use Amp\ByteStream\ReadableIterableStream;
use Amp\ByteStream\StreamException;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use App\Domains\Files\Models\File;
use App\Domains\Files\Services\PreparedDownloadIntegrity;
use App\Domains\Telegram\Contracts\TelegramDownloadStreamDriver;

final class VerifiedDownloadStream
{
    /** Fetch aligned blocks; expose only bytes from blocks verified against the recorded manifest. */
    public function handle(TelegramDownloadStreamDriver $driver, File $file, Request $request, ?string $range, array $manifest, ?array $scope = null): Response
    {
        $size = $file->size;
        $blockSize = PreparedDownloadIntegrity::BLOCK_BYTES;
        [$start, $end] = $range === null ? [0, $size - 1] : array_map('intval', explode('-', substr($range, 6)));
        $first = intdiv($start, $blockSize);
        $last = intdiv($end, $blockSize);
        $alignedStart = $first * $blockSize;
        $alignedEnd = min($size - 1, ($last + 1) * $blockSize - 1);
        $request = clone $request;
        $wholeFile = $alignedStart === 0 && $alignedEnd === $size - 1;
        if ($range !== null && ! $wholeFile) {
            $request->setHeader('range', "bytes={$alignedStart}-{$alignedEnd}");
        } else {
            $request->removeHeader('range');
        }
        $response = $driver->streamDownloadResponse($file, $request);
        $body = $response->getBody();
        $expectedLength = $alignedEnd - $alignedStart + 1;
        if ($response->getStatus() !== ($wholeFile ? 200 : 206)
            || $response->getHeader('content-length') !== (string) $expectedLength
            || (! $wholeFile && $response->getHeader('content-range') !== "bytes {$alignedStart}-{$alignedEnd}/{$size}")) {
            $body->close();

            return new Response(502);
        }
        if ($request->getMethod() !== 'HEAD') {
            $stream = new ReadableIterableStream((function () use ($body, $manifest, $first, $last, $size, $blockSize, $start, $end, $scope): \Generator {
                $buffer = '';
                try {
                    for ($index = $first; $index <= $last; $index++) {
                        $offset = $index * $blockSize;
                        $length = min($blockSize, $size - $offset);
                        while (strlen($buffer) < $length) {
                            $chunk = $body->read();
                            if ($chunk === null) {
                                throw new StreamException('Incomplete Telegram download block.');
                            }
                            $buffer .= $chunk;
                        }
                        $block = substr($buffer, 0, $length);
                        $buffer = substr($buffer, $length);
                        if (! hash_equals($manifest['blocks'][$index], hash('sha256', $block))) {
                            throw new StreamException('Telegram download block failed integrity verification.');
                        }
                        if ($index === $last && ($buffer !== '' || $body->read() !== null)) {
                            throw new StreamException('Unexpected Telegram download length.');
                        }
                        $from = max($start, $offset);
                        $to = min($end, $offset + $length - 1);
                        app(TransferMeasurement::class)->bytes('download', $length);
                        yield substr($block, $from - $offset, $to - $from + 1);
                    }
                    app(TransferRouteHealth::class)->success($scope);
                } catch (\Throwable $error) {
                    app(TransferRouteHealth::class)->exception($scope, $error);
                    throw $error;
                } finally {
                    $body->close();
                }
            })());
            $response->setBody($stream);
            $response->onDispose(static function () use ($stream, $body): void {
                $stream->close();
                $body->close();
            });
        }
        $response->setHeader('content-length', (string) ($end - $start + 1));
        if ($range !== null) {
            $response->setStatus(206);
            $response->setHeader('content-range', "bytes {$start}-{$end}/{$size}");
        }

        return $response;
    }
}
