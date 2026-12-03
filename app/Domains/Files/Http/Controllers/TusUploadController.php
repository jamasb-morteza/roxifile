<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\ManageResumableUpload;
use App\Domains\Files\Http\Requests\RegisterProtectedTusUploadRequest;
use App\Domains\Files\Http\Requests\TusUploadRequest;
use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Files\Services\TusTransferPresentation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

final class TusUploadController
{
    public function __construct(private readonly ManageResumableUpload $uploads) {}

    public function index(TusUploadRequest $request, TusTransferPresentation $presentation): JsonResponse
    {
        $request->requireProtocol();
        $user = $request->user();
        abort_if($user->deletion_requested_at !== null, 403);
        // Only owner reservations with a currently authorized destination.
        // Do not serialize the model or any transport/cryptographic internals.
        $query = ResumableUpload::query()->where('user_id', $user->id)
            ->where(function ($query): void {
                $query->where('expires_at', '>', now())->orWhere(fn ($pending) => $pending->whereNotNull('publication_started_at')->where('state', '!=', 'cleaned'));
            })
            ->where(function ($query): void {
                $query->where('encryption_mode', 'none')->whereRaw(config('resumable-upload.allow_plaintext') ? '1=1' : '1=0')
                    ->orWhere(fn ($encrypted) => $encrypted->where('encryption_mode', '!=', 'none')
                        ->whereRaw(config('resumable-upload.allow_encrypted') ? '1=1' : '1=0'));
            })
            ->whereExists(function ($query) use ($user): void {
                $query->selectRaw('1')->from('telegram_connections')
                    ->whereColumn('telegram_connections.id', 'resumable_uploads.telegram_connection_id')
                    ->where('telegram_connections.user_id', $user->id)
                    ->whereColumn('telegram_connections.telegram_account_id', 'resumable_uploads.telegram_account_id')
                    ->whereColumn('telegram_connections.chat_id', 'resumable_uploads.telegram_chat_id')
                    ->whereColumn('telegram_connections.encryption_mode', 'resumable_uploads.encryption_mode')
                    ->whereNull('telegram_connections.deleted_at')
                    ->where('telegram_connections.method', '!=', 'bot')
                    ->where('telegram_connections.status', 'connected');
            })
            ->where(fn ($query) => $query->whereNull('directory_id')->orWhereExists(fn ($directory) => $directory
                ->selectRaw('1')->from('directories')->whereColumn('directories.id', 'resumable_uploads.directory_id')
                ->where('directories.user_id', $user->id)->whereNull('directories.deleted_at')))
            ->orderByDesc('updated_at')->orderBy('id')->limit(101);
        $rows = $presentation->select($query)->get();

        return response()->json(['transfers' => $rows->take(100)->map($presentation->serialize(...))->values(),
            'truncated' => $rows->count() > 100])->header('Cache-Control', 'private, no-store');
    }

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
        $request->requireEmptyBody();
        $record = $this->uploads->retryForwarding($request->user(), $upload);

        return response('', 204, $this->headers($record));
    }

    public function destroy(TusUploadRequest $request, string $upload): Response
    {
        $request->requireEmptyBody();
        $intent = $request->header('Roxi-Transfer-Action');
        abort_unless($intent === null || in_array($intent, ['cancel', 'clear'], true), 400);
        $outcome = $this->uploads->terminate($request->user(), $upload, $intent);

        return response('', 204, ['Tus-Resumable' => '1.0.0', 'Cache-Control' => 'private, no-store',
            'Roxi-Transfer-Outcome' => $outcome]);
    }

    /** @return array<string,string> */
    private function headers(ResumableUpload $upload): array
    {
        return ['Tus-Resumable' => '1.0.0', 'Cache-Control' => 'private, no-store', 'Upload-Offset' => (string) $upload->offset, 'Roxi-Telegram-Offset' => (string) $upload->telegram_acked_bytes, 'Roxi-Telegram-State' => $upload->telegram_state, 'Roxi-Telegram-Generation' => (string) $upload->telegram_generation,
            'Roxi-Spool-Released' => $upload->state === 'cleaned' ? '1' : '0', 'Upload-Expires' => $upload->expires_at->clone()->utc()->format('D, d M Y H:i:s').' GMT'];
    }
}
