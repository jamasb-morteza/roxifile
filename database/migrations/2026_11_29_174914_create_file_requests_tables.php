<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('directory_id')->nullable()->constrained('directories')->nullOnDelete();
            $table->foreignId('telegram_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 100);
            $table->string('description', 500)->nullable();
            $table->string('token_hash', 64)->unique();
            $table->text('encrypted_token');
            $table->string('password_hash')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedInteger('max_files');
            $table->unsignedBigInteger('max_file_bytes');
            $table->unsignedBigInteger('max_total_bytes');
            $table->unsignedInteger('submission_count')->default(0);
            $table->unsignedBigInteger('submitted_bytes')->default(0);
            $table->timestamps();
            $table->index(['user_id', 'id']);
        });
        Schema::create('file_request_submissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('file_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('file_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('file_operation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('receipt_hash', 64)->unique();
            $table->string('sender_name', 100)->nullable();
            $table->string('filename', 255);
            $table->unsignedBigInteger('size');
            $table->timestamp('created_at');
            $table->index(['file_request_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_request_submissions');
        Schema::dropIfExists('file_requests');
    }
};
