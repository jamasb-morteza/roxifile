<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\ManageResumableUpload;
use App\Domains\Files\Http\Requests\RegisterProtectedTusUploadRequest;
use App\Domains\Files\Http\Requests\TusUploadRequest;
use App\Domains\Files\Models\ResumableUpload;
use Illuminate\Http\Response;

final class TusUploadController
{
    public function __construct(private readonly ManageResumableUpload $uploads) {}

    public function options(): Response
    {
        abort_unless(config('resumable-upload.enabled'), 404);

        return response('', 204, [
            'Tus-Resumable' => '1.0.0', 'Cache-Control' => 'private, no-store', 'Tus-Version' => '1.0.0', 'Tus-Extension' => 'creation,expiration,termination,checksum', 'Tus-Checksum-Algorithm' => 'sha1,sha256',
            'Tus-Max-Size' => (string) $this->uploads->maxSize(),
        ]);
    }

    public function store(TusUploadRequest $request): Response
    {
        $upload = $this->uploads->create($request->user(), $request->toDto());

        return response('', 201, ['Location' => route('files.tus.head', ['upload' => $upload->id], false), ...$this->headers($upload)]);
    }

    public function register(RegisterProtectedTusUploadRequest $request): Response
    {
        $upload = $this->uploads->create($request->user(), $request->toDto());

        return response('', 201, ['Location' => route('files.tus.head', ['upload' => $upload->id], false), ...$this->headers($upload)]);
    }

    public function head(TusUploadRequest $request, string $upload): Response
    {
        $request->requireProtocol();
        $record = $this->uploads->head($request->user(), $upload);

        return response('', 204, [...$this->headers($record), 'Upload-Length' => (string) $record->length,
            ...($record->upload_metadata !== '' ? ['Upload-Metadata' => $record->upload_metadata] : [])]);
    }

    public function patch(TusUploadRequest $request, string $upload): Response
    {
        $bytes = $request->chunk();
        $record = $this->uploads->append($request->user(), $upload, $request->offset(), $bytes);

        return response('', 204, $this->headers($record));
    }

    public function retry(TusUploadRequest $request, string $upload): Response
    {
        $request->requireProtocol();
        abort_unless($request->getContent() === '', 400);
        $record = $this->uploads->retryForwarding($request->user(), $upload);

        return response('', 204, $this->headers($record));
    }

    public function destroy(TusUploadRequest $request, string $upload): Response
    {
        $request->requireProtocol();
        $this->uploads->terminate($request->user(), $upload);

        return response('', 204, ['Tus-Resumable' => '1.0.0', 'Cache-Control' => 'private, no-store']);
    }

    /** @return array<string,string> */
    private function headers(ResumableUpload $upload): array
    {
        return ['Tus-Resumable' => '1.0.0', 'Cache-Control' => 'private, no-store', 'Upload-Offset' => (string) $upload->offset, 'Roxi-Telegram-Offset' => (string) $upload->telegram_acked_bytes, 'Roxi-Telegram-State' => $upload->telegram_state, 'Roxi-Telegram-Generation' => (string) $upload->telegram_generation,
            'Roxi-Spool-Released' => $upload->state === 'cleaned' ? '1' : '0', 'Upload-Expires' => $upload->expires_at->clone()->utc()->format('D, d M Y H:i:s').' GMT'];
    }
}
