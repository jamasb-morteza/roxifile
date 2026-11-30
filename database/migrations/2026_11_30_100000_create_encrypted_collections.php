<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('encrypted_collections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 16);
            $table->foreignId('root_id')->nullable()->constrained('directories')->cascadeOnDelete();
            $table->string('label', 100);
            $table->timestamp('created_at');
            $table->timestamp('revoked_at')->nullable();
            $table->index(['owner_id', 'revoked_at']);
        });
        Schema::create('encrypted_collection_members', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('collection_id')->constrained('encrypted_collections')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 16);
            $table->char('account_scope', 64);
            $table->timestamp('created_at');
            $table->timestamp('revoked_at')->nullable();
            $table->index(['collection_id', 'user_id', 'revoked_at']);
            $table->index(['user_id', 'revoked_at']);
        });
        Schema::create('encrypted_collection_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('collection_id')->constrained('encrypted_collections')->cascadeOnDelete();
            $table->foreignUuid('contributor_member_id')->constrained('encrypted_collection_members')->cascadeOnDelete();
            $table->foreignId('file_id')->constrained()->cascadeOnDelete();
            $table->foreignId('source_playlist_id')->nullable()->constrained('media_playlists')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->timestamp('created_at');
            $table->timestamp('revoked_at')->nullable();
            $table->index(['collection_id', 'revoked_at', 'position']);
        });
        Schema::table('encrypted_file_grants', function (Blueprint $table): void {
            // Keep immutable context even if a collection/entry is hard deleted.
            $table->uuid('collection_id')->nullable();
            $table->uuid('collection_entry_id')->nullable();
            $table->uuid('collection_sender_id')->nullable();
            $table->uuid('collection_recipient_id')->nullable();
            $table->index(['collection_id', 'collection_recipient_id']);
        });
    }

    public function down(): void
    {
        Schema::table('encrypted_file_grants', function (Blueprint $table): void {
            $table->dropIndex(['collection_id', 'collection_recipient_id']);
            $table->dropColumn(['collection_id', 'collection_entry_id', 'collection_sender_id', 'collection_recipient_id']);
        });
        Schema::dropIfExists('encrypted_collection_entries');
        Schema::dropIfExists('encrypted_collection_members');
        Schema::dropIfExists('encrypted_collections');
    }
};
