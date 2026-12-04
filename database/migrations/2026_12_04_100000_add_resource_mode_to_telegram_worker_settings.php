<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_worker_settings', function (Blueprint $table): void {
            $table->string('resource_mode', 16)->default('manual');
        });
    }

    public function down(): void
    {
        Schema::table('telegram_worker_settings', function (Blueprint $table): void {
            $table->dropColumn('resource_mode');
        });
    }
};
