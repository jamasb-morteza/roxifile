<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('resumable_uploads', function (Blueprint $table): void {
            $table->unsignedInteger('telegram_generation')->default(1);
            $table->json('telegram_source_digests')->nullable();
            $table->integer('telegram_authorized_media_dc')->nullable();
            $table->integer('telegram_redirect_dc')->nullable();
            $table->string('telegram_recovery_reason', 64)->nullable();
            $table->string('telegram_generation_reason', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('resumable_uploads', function (Blueprint $table): void {
            $table->dropColumn(['telegram_generation', 'telegram_source_digests', 'telegram_authorized_media_dc',
                'telegram_redirect_dc', 'telegram_recovery_reason', 'telegram_generation_reason']);
        });
    }
};
