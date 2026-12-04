<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspace_events', function (Blueprint $table): void {
            $table->foreignId('directory_id')->nullable()->constrained('directories')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('workspace_events', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('directory_id');
        });
    }
};
