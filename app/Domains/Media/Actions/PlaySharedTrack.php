<?php

namespace App\Domains\Media\Actions;

use App\Domains\Files\Actions\DownloadFile;
use App\Domains\Files\Enums\FileOperationStatus;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Actions\TransferChatMusic;
use App\Domains\Telegram\Services\TelegramTempStorage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

class PlaySharedTrack
{
    public function __construct(private readonly ManageSharedPlaylists $shares, private readonly SharedPlaylistTracks $tracks, private readonly DownloadFile $downloads, private readonly TransferChatMusic $chat, private readonly TelegramTempStorage $storage) {}

    public function authorized(?User $actor, string $token, int $entry, bool $lock = false): array
    {
        return $this->entry($this->shares->resolve($actor, $token, $lock), $entry);
    }

    private function entry(object $share, int $entry, bool $copy = false, ?User $actor = null): array
    {
        $row = DB::table('shared_playlist_entries')->where('shared_playlist_id', $share->id)->where('id', $entry)->first();
        abort_if($row === null, 404);
        // Contributors must remain members (owner contributions are permanent until removed).
        abort_unless((int) $row->user_id === (int) $share->user_id || DB::table('shared_playlist_members')->where('shared_playlist_id', $share->id)->where('user_id', $row->user_id)->exists(), 404);

        if ($copy) {
            abort_unless($actor !== null && ((int) $row->user_id === $actor->id || $row->allow_copy), 403);
        }

        return $this->tracks->resolve($row);
    }

    public function copySource(User $actor, string $token, int $entry, bool $lock = false): array
    {
        return $this->entry($this->shares->resolve($actor, $token, $lock), $entry, true, $actor);
    }

    public function copySourceByEntry(User $actor, int $entry): array
    {
        $row = DB::table('shared_playlist_entries')->where('id', $entry)->first();
        abort_if($row === null, 404);

        return $this->entry($this->shares->resolveById($actor, (int) $row->shared_playlist_id), $entry, true, $actor);
    }

    public function prepare(?User $actor, string $token, int $entry): array
    {
        $track = $this->authorized($actor, $token, $entry);
        if ($track['file'] === null) {
            return ['ready' => true, 'status' => 'completed'];
        }

        // Reserve with the source owner's lock before the share lock. Do not hold either while streaming.
        return DB::transaction(function () use ($actor, $token, $entry, $track): array {
            User::query()->whereKey($track['owner']->id)->lockForUpdate()->firstOrFail();
            $current = $this->authorized($actor, $token, $entry, true);
            abort_unless($current['file'] !== null && $current['file']->id === $track['file']->id, 404);
            $operation = $this->downloads->handle($current['file'], deferDispatch: true);

            return ['ready' => $this->downloads->isReady($operation), 'status' => $operation->status->value];
        });
    }

    public function status(?User $actor, string $token, int $entry): array
    {
        $track = $this->authorized($actor, $token, $entry);
        if ($track['file'] === null) {
            return ['ready' => true, 'status' => 'completed'];
        }
        $operation = $this->downloads->prepared($track['file'], null);

        return ['ready' => $operation !== null && $this->downloads->isReady($operation), 'status' => $operation?->status->value];
    }

    public function stream(?User $actor, string $token, int $entry, Request $request): Response
    {
        $track = $this->authorized($actor, $token, $entry);
        if ($track['chat'] !== null) {
            $chat = $track['chat'];

            $response = $this->chat->stream($track['owner'], (int) $chat->telegram_account_id, (int) $chat->chat_id, (int) $chat->telegram_message_id, $request->isMethod('HEAD'), $request->hasHeader('If-Range') ? null : $request->header('Range'));
            $response->headers->set('Referrer-Policy', 'no-referrer');

            return $response;
        }
        $file = $track['file'];
        $operation = $this->downloads->prepared($file, null, verifyContent: true);
        abort_if($operation === null || $operation->status !== FileOperationStatus::Completed, 409);
        abort_unless($this->downloads->isReady($operation), 410);
        $response = response()->file($this->storage->fullPath($operation->metadata['downloaded_path']), ['Content-Type' => $file->mime_type, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "sandbox; default-src 'none'", 'Referrer-Policy' => 'no-referrer']);
        $response->setContentDisposition(HeaderUtils::DISPOSITION_INLINE, $file->name, 'track');

        return $response;
    }
}
