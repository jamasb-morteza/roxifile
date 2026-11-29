<?php

namespace App\Domains\Media\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\Media\Data\UpdateMediaLibraryData;
use App\Domains\Telegram\Actions\AuthorizeMusicDiscovery;
use Illuminate\Support\Facades\DB;

class UpdateChatTrackPreference
{
    public function __construct(private readonly AuthorizeMusicDiscovery $access) {}

    public function handle(UpdateMediaLibraryData $data, int $trackId): void
    {
        DB::transaction(function () use ($data, $trackId): void {
            $user = User::query()->lockForUpdate()->findOrFail($data->userId);
            $source = DB::table('media_tracks as t')->join('media_sources as s', 's.id', '=', 't.media_source_id')
                ->where('s.user_id', $user->id)->where('t.id', $trackId)
                ->select('s.telegram_account_id', 's.chat_id')->first();
            abort_if($source === null, 404);
            $this->access->chat($user, (int) $source->telegram_account_id, (int) $source->chat_id);
            if ($data->changes !== []) {
                DB::table('media_tracks')->where('id', $trackId)->update($data->changes);
            }
        });
    }
}
