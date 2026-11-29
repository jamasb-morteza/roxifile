<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shared_playlists', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('source_playlist_id')->constrained('media_playlists')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('description', 500)->nullable();
            $table->string('visibility', 16)->default('private');
            $table->string('token_hash', 64)->unique();
            $table->text('encrypted_token');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('revision')->default(0);
            $table->timestamps();
            $table->index(['user_id', 'id']);
            $table->index(['visibility', 'revoked_at', 'id']);
        });
        Schema::create('shared_playlist_members', function (Blueprint $table): void {
            $table->foreignId('shared_playlist_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 16);
            $table->primary(['shared_playlist_id', 'user_id']);
            $table->index(['user_id', 'shared_playlist_id']);
        });
        Schema::create('shared_playlist_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shared_playlist_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('source_playlist_id')->constrained('media_playlists')->cascadeOnDelete();
            $table->foreignId('file_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('media_track_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->timestamp('created_at');
            $table->index(['shared_playlist_id', 'position', 'id']);
            $table->unique(['shared_playlist_id', 'file_id']);
            $table->unique(['shared_playlist_id', 'media_track_id']);
        });
        Schema::create('shared_playlist_reactions', function (Blueprint $table): void {
            $table->foreignId('shared_playlist_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->boolean('following')->default(false);
            $table->boolean('liked')->default(false);
            $table->primary(['shared_playlist_id', 'user_id']);
            $table->index(['user_id', 'following']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shared_playlist_reactions');
        Schema::dropIfExists('shared_playlist_entries');
        Schema::dropIfExists('shared_playlist_members');
        Schema::dropIfExists('shared_playlists');
    }
};
