<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Enums\FileStatus;
use App\Domains\Files\Models\File;
use App\Domains\Files\Services\SandboxedPdfRenderer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class PreviewPdf
{
    public const MAX_BYTES = 16 * 1024 * 1024;

    public function __construct(private readonly DownloadFile $downloads, private readonly SandboxedPdfRenderer $renderer) {}

    private function eligible(File $file): bool
    {
        return $file->status === FileStatus::Uploaded && ! $file->trashed()
            && $file->mime_type === 'application/pdf' && $file->encryption_header === null
            && $file->connection?->user_id === $file->user_id && $file->connection?->encryption_mode === 'none'
            && $file->size > 0 && $file->size <= self::MAX_BYTES
            && is_string($file->checksum) && preg_match('/^[a-f0-9]{64}$/D', $file->checksum);
    }

    public function handle(File $file, int $operationId, string $mode, int $page, ?string $checksum): array|string
    {
        abort_unless(config('document-preview.enabled'), 503, 'Advanced PDF preview is disabled.');
        abort_unless($this->eligible($file), 422, 'Advanced PDF preview is unavailable for this file.');
        abort_unless($mode === 'info' || ($checksum !== null && hash_equals($file->checksum, $checksum)), 409, 'Document changed. Reopen the viewer.');
        // Global admission limit on the configured shared cache, in addition
        // to per-user route throttling. Never queue arbitrary renderer jobs.
        $lock = Cache::lock('document-preview:renderer', 45);
        abort_unless($lock->get(), 429, 'Document renderer is busy.');
        try {
            $operation = $this->downloads->prepared($file, $operationId, verifyContent: true);
            abort_unless($operation !== null && $this->downloads->isReady($operation), 409, 'Prepare this download first.');
            $path = $operation->metadata['downloaded_path'];
            $stream = Storage::disk('local')->readStream($path);
            abort_unless(is_resource($stream), 410, 'Prepared download expired.');
            try {
                $pdf = stream_get_contents($stream, $file->size + 1);
            } finally {
                fclose($stream);
            }
            abort_unless(is_string($pdf) && strlen($pdf) === $file->size
                && hash_equals($file->checksum, hash('sha256', $pdf)) && str_starts_with($pdf, '%PDF-'), 422, 'Invalid PDF source.');
            try {
                $pages = $this->renderer->info($pdf);
                abort_if(in_array($mode, ['page', 'thumbnail'], true) && ($page < 1 || $page > $pages), 422);
                $result = match ($mode) {
                    'info' => ['pages' => $pages, 'checksum' => $file->checksum],
                    'page' => $this->renderer->page($pdf, $page, 1600),
                    'thumbnail' => $this->renderer->page($pdf, $page, 180),
                    'text' => ['pages' => $this->renderer->text($pdf, $pages)],
                };
            } catch (\RuntimeException) {
                // Do not return or log parser diagnostics or document content.
                abort(422, 'PDF processing failed or exceeded its limits.');
            }
            $fresh = File::query()->find($file->id);
            abort_unless($fresh !== null && $fresh->user_id === $file->user_id && $this->eligible($fresh)
                && $fresh->checksum === $file->checksum && $fresh->size === $file->size, 409);

            return $result;
        } finally {
            $lock->release();
        }
    }
}
