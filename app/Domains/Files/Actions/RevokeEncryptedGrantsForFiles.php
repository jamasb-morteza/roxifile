<?php

namespace App\Domains\Files\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class RevokeEncryptedGrantsForFiles
{
    /** Caller holds the owner lock and transaction. Trashing permanently invalidates grants. */
    public function handle(int $owner, Builder $files): void
    {
        $ids = DB::table('encrypted_file_grants')->where('owner_id', $owner)
            ->whereIn('file_id', $files->select('id'))->whereNull('revoked_at')->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }
        DB::table('encrypted_file_grants')->whereIn('id', $ids)->update(['revoked_at' => now(), 'signed_envelope' => '', 'presentation_manifest' => null, 'metadata_sidecar' => null]);
        DB::table('encrypted_grant_challenges')->whereIn('grant_id', $ids)->delete();
        DB::table('encrypted_grant_events')->insert($ids->map(fn ($id) => [
            'grant_id' => $id, 'actor_id' => $owner, 'event' => 'source_deleted', 'created_at' => now(),
        ])->all());
    }
}
