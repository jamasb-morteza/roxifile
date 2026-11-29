<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_shares', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recipient_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignId('directory_id')->nullable()->constrained('directories')->nullOnDelete();
            $table->string('kind', 16);
            $table->string('name', 100);
            $table->string('token_hash', 64)->unique();
            $table->text('encrypted_token');
            $table->string('password_hash')->nullable();
            $table->string('permission', 16);
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedInteger('download_limit')->nullable();
            $table->unsignedBigInteger('download_count')->default(0);
            $table->timestamps();
            $table->index(['user_id', 'id']);
            $table->index(['recipient_id', 'id']);
        });
        Schema::create('file_share_items', function (Blueprint $table): void {
            $table->foreignId('file_share_id')->constrained()->cascadeOnDelete();
            $table->foreignId('file_id')->constrained()->cascadeOnDelete();
            $table->primary(['file_share_id', 'file_id']);
        });
        Schema::create('file_share_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('file_share_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('file_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event', 24);
            $table->timestamp('created_at');
            $table->index(['file_share_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_share_events');
        Schema::dropIfExists('file_share_items');
        Schema::dropIfExists('file_shares');
    }
};
