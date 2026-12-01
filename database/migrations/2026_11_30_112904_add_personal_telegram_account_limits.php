<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->unsignedInteger('personal_telegram_account_limit')->nullable();
        });
        Schema::create('telegram_quota_settings', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('default_personal_account_limit')->nullable();
        });
        DB::table('telegram_quota_settings')->insert(['id' => 1, 'default_personal_account_limit' => null]);
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_quota_settings');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('personal_telegram_account_limit');
        });
    }
};
