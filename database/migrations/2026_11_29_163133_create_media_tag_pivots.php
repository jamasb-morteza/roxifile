<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['media_track_tags' => 'media_track_id', 'media_playlist_tags' => 'media_playlist_id'] as $table => $key) {
            Schema::create($table, function (Blueprint $table) use ($key): void {
                $table->foreignId($key)->constrained()->cascadeOnDelete();
                $table->foreignId('tag_id')->constrained()->cascadeOnDelete();
                $table->primary([$key, 'tag_id']);
                $table->index(['tag_id', $key]);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('media_playlist_tags');
        Schema::dropIfExists('media_track_tags');
    }
};
