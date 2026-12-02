<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('resumable_uploads', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Keep the reservation record if an owner/destination is deleted:
            // a cascade would abandon private bytes without accounting.
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('telegram_connection_id')->index();
            $table->unsignedBigInteger('telegram_account_id');
            $table->bigInteger('telegram_chat_id');
            $table->unsignedBigInteger('directory_id')->nullable();
            $table->unsignedBigInteger('length');
            $table->unsignedBigInteger('offset')->default(0);
            $table->string('state', 20)->default('receiving');
            $table->string('filename');
            $table->text('upload_metadata');
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
        Schema::create('resumable_upload_capacity', function (Blueprint $table): void {
            $table->unsignedSmallInteger('id')->primary();
        });
        DB::table('resumable_upload_capacity')->insert(['id' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('resumable_uploads');
        Schema::dropIfExists('resumable_upload_capacity');
    }
};
