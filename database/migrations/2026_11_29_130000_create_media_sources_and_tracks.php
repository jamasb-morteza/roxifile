<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_sources', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('telegram_connection_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('chat_id');
            $table->string('name');
            $table->timestamps();
            $table->unique(['user_id', 'telegram_connection_id', 'chat_id']);
        });

        Schema::create('media_tracks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('media_source_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('telegram_message_id');
            $table->string('name');
            $table->string('mime_type');
            $table->unsignedBigInteger('size');
            $table->json('details')->nullable();
            $table->timestamps();
            $table->unique(['media_source_id', 'telegram_message_id']);
        });

        Schema::create('media_playlist_tracks', function (Blueprint $table): void {
            $table->foreignId('media_playlist_id')->constrained()->cascadeOnDelete();
            $table->foreignId('media_track_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->primary(['media_playlist_id', 'media_track_id']);
        });

        Schema::table('media_playlists', function (Blueprint $table): void {
            $table->foreignId('media_source_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unique('media_source_id');
        });
    }

    public function down(): void
    {
        Schema::table('media_playlists', function (Blueprint $table): void {
            $table->dropUnique(['media_source_id']);
            $table->dropConstrainedForeignId('media_source_id');
        });
        Schema::dropIfExists('media_playlist_tracks');
        Schema::dropIfExists('media_tracks');
        Schema::dropIfExists('media_sources');
    }
};
