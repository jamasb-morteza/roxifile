<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('resumable_uploads', function (Blueprint $table): void {
            $table->string('encryption_mode', 32)->default('none');
            $table->string('encryption_header', 88)->nullable();
            $table->string('expected_sha256', 64)->nullable();
            $table->string('checksum', 64)->nullable();
            $table->json('protected_metadata')->nullable();
            $table->string('plaintext_mime')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('resumable_uploads', function (Blueprint $table): void {
            $table->dropColumn(['encryption_mode', 'encryption_header', 'expected_sha256', 'checksum', 'protected_metadata', 'plaintext_mime']);
        });
    }
};
