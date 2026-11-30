<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sharing_devices', function (Blueprint $table): void {
            $table->char('fingerprint', 64)->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('scope', 64);
            $table->string('name', 80);
            $table->text('public_key');
            $table->timestamp('created_at');
            $table->timestamp('revoked_at')->nullable();
            $table->index(['user_id', 'revoked_at']);
        });
        Schema::create('sharing_device_challenges', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('scope', 64);
            $table->char('session_binding', 64);
            $table->char('fingerprint', 64);
            $table->string('name', 80);
            $table->text('public_key');
            $table->char('proof_hash', 64);
            $table->timestamp('expires_at');
            $table->index(['user_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sharing_device_challenges');
        Schema::dropIfExists('sharing_devices');
    }
};
