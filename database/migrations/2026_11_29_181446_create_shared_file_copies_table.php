<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shared_file_copies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('file_operation_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('source_file_id')->nullable()->constrained('files')->nullOnDelete();
            $table->foreignId('file_share_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('workspace_id')->nullable()->constrained()->nullOnDelete();
            $table->string('password_fingerprint', 64)->nullable();
            $table->uuid('request_id');
            $table->string('payload_hash', 64);
            $table->timestamp('created_at');
            $table->unique(['recipient_id', 'request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shared_file_copies');
    }
};
