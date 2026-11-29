<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_playlist_tracks', function (Blueprint $table): void {
            $table->index(['media_track_id', 'media_playlist_id'], 'media_playlist_tracks_track_playlist_idx');
        });
        Schema::table('media_playlists', function (Blueprint $table): void {
            $table->index(['user_id', 'id'], 'media_playlists_user_id_idx');
        });
    }

    public function down(): void
    {
        Schema::table('media_playlist_tracks', fn (Blueprint $table) => $table->dropIndex('media_playlist_tracks_track_playlist_idx'));
        Schema::table('media_playlists', fn (Blueprint $table) => $table->dropIndex('media_playlists_user_id_idx'));
    }
};
