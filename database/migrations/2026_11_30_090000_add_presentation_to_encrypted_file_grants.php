<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('encrypted_file_grants', function (Blueprint $table): void {
            $table->text('presentation_manifest')->nullable();
            $table->text('metadata_sidecar')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('encrypted_file_grants', function (Blueprint $table): void {
            $table->dropColumn(['presentation_manifest', 'metadata_sidecar']);
        });
    }
};
