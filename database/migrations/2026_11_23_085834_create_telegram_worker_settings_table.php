<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('telegram_worker_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('proxy_type')->nullable();
            $table->string('proxy_host')->nullable();
            $table->unsignedSmallInteger('proxy_port')->nullable();
            $table->text('proxy_username')->nullable();
            $table->text('proxy_password')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('telegram_worker_settings');
    }
};
