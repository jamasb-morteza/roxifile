<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('resumable_uploads', function (Blueprint $table): void {
            $table->unsignedBigInteger('telegram_acked_bytes')->default(0);
            $table->string('telegram_state', 24)->default('waiting');
            $table->bigInteger('telegram_file_id')->nullable();
            $table->bigInteger('telegram_self_id')->nullable();
            $table->integer('telegram_dc')->nullable();
            $table->string('telegram_route', 64)->nullable();
            $table->timestamp('telegram_started_at')->nullable();
            $table->json('telegram_part_digests')->nullable();
            $table->string('telegram_pending_digest', 64)->nullable();
            $table->string('telegram_lease_token', 36)->nullable();
            $table->timestamp('telegram_lease_expires_at')->nullable();
            $table->timestamp('telegram_available_at')->nullable();
            $table->unsignedInteger('telegram_attempts')->default(0);
            $table->string('telegram_error', 64)->nullable();
            $table->index(['telegram_state', 'telegram_available_at'], 'resumable_uploads_forward_due');
        });
    }

    public function down(): void
    {
        Schema::table('resumable_uploads', function (Blueprint $table): void {
            $table->dropIndex('resumable_uploads_forward_due');
            $table->dropColumn(['telegram_acked_bytes', 'telegram_state', 'telegram_file_id', 'telegram_self_id',
                'telegram_dc', 'telegram_route', 'telegram_started_at', 'telegram_part_digests', 'telegram_pending_digest',
                'telegram_lease_token', 'telegram_lease_expires_at', 'telegram_available_at', 'telegram_attempts', 'telegram_error']);
        });
    }
};
