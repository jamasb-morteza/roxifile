<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_playback_events', function (Blueprint $table): void {
            $table->unsignedBigInteger('listened_ms')->default(0);
        });
        Schema::create('media_chat_playback_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('media_track_id')->constrained()->cascadeOnDelete();
            $table->uuid('event_id');
            $table->timestamp('played_at');
            $table->unsignedBigInteger('listened_ms')->default(0);
            $table->unique(['user_id', 'event_id']);
            $table->index(['user_id', 'media_track_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_chat_playback_events');
        Schema::table('media_playback_events', fn (Blueprint $table) => $table->dropColumn('listened_ms'));
    }
};
