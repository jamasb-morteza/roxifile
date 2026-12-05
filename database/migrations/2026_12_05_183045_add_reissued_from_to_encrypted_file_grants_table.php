<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('encrypted_file_grants', function (Blueprint $table): void {
            $table->uuid('reissued_from')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('encrypted_file_grants', function (Blueprint $table): void {
            $table->dropUnique(['reissued_from']);
            $table->dropColumn('reissued_from');
        });
    }
};
