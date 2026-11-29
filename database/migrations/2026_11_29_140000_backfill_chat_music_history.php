<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_tracks', function (Blueprint $table): void {
            $table->unsignedBigInteger('published_at')->nullable();
        });
        Schema::table('media_sources', function (Blueprint $table): void {
            $table->unsignedBigInteger('sync_high_water')->default(0);
        });
        // The search index can omit older messages. Rescan history without deleting tracks.
        DB::table('media_sources')->update([
            'sync_offset' => 0, 'latest_message_id' => 0, 'history_complete' => false,
        ]);
    }

    public function down(): void
    {
        Schema::table('media_tracks', fn (Blueprint $table) => $table->dropColumn('published_at'));
        Schema::table('media_sources', fn (Blueprint $table) => $table->dropColumn('sync_high_water'));
    }
};
