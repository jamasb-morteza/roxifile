<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('encrypted_file_grants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('file_id')->constrained('files')->cascadeOnDelete();
            $table->char('owner_scope', 64);
            $table->char('recipient_scope', 64);
            $table->char('sender_fingerprint', 64);
            $table->char('sender_digest', 64);
            $table->char('recipient_fingerprint', 64);
            $table->char('recipient_digest', 64);
            $table->char('snapshot', 64);
            $table->text('signed_envelope');
            $table->timestamp('expires_at');
            $table->unsignedInteger('download_limit');
            $table->unsignedInteger('download_count')->default(0);
            $table->timestamp('created_at');
            $table->timestamp('revoked_at')->nullable();
            $table->index(['owner_id', 'revoked_at']);
            $table->index(['recipient_id', 'revoked_at']);
        });

        Schema::create('encrypted_grant_challenges', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('grant_id')->constrained('encrypted_file_grants')->cascadeOnDelete();
            $table->string('operation', 16);
            $table->char('session_binding', 64);
            $table->char('proof_hash', 64);
            $table->timestamp('expires_at');
            $table->index(['grant_id', 'expires_at']);
        });

        Schema::create('encrypted_grant_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('grant_id')->constrained('encrypted_file_grants')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event', 24);
            $table->timestamp('created_at');
            $table->index(['grant_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('encrypted_grant_events');
        Schema::dropIfExists('encrypted_grant_challenges');
        Schema::dropIfExists('encrypted_file_grants');
    }
};
