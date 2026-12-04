<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_proxies', function (Blueprint $table): void {
            $table->foreignId('fallback_proxy_id')->nullable()->constrained('telegram_proxies')->restrictOnDelete();
        });
        Schema::create('telegram_route_health_state', function (Blueprint $table): void {
            $table->unsignedSmallInteger('id')->primary();
            $table->json('state');
            $table->timestamp('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_route_health_state');
        Schema::table('telegram_proxies', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('fallback_proxy_id');
        });
    }
};
