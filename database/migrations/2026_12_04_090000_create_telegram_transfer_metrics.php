<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_transfer_metrics', function (Blueprint $table): void {
            $table->unsignedBigInteger('bucket')->primary();
            $table->json('metrics');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_transfer_metrics');
    }
};
