<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_proxy_probe_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('telegram_proxy_id')->nullable()->constrained('telegram_proxies')->cascadeOnDelete();
            $table->string('scope', 40);
            $table->string('route_type', 10);
            $table->string('source', 10);
            $table->timestampTz('observed_at', 3);
            $table->unsignedInteger('duration_ms');
            $table->json('result');
            $table->index(['scope', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_proxy_probe_history');
    }
};
