<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_worker_status', fn (Blueprint $table) => $table->json('transfer_snapshot')->nullable());
    }

    public function down(): void
    {
        Schema::table('telegram_worker_status', fn (Blueprint $table) => $table->dropColumn('transfer_snapshot'));
    }
};
