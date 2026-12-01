<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_connections', function (Blueprint $table): void {
            $table->text('description')->nullable();
        });

        DB::table('telegram_connections')
            ->where('method', 'personal')
            ->update(['description' => DB::table('telegram_accounts')
                ->select('description')
                ->whereColumn('telegram_accounts.id', 'telegram_connections.telegram_account_id')
                ->whereColumn('telegram_accounts.user_id', 'telegram_connections.user_id')
                ->where('telegram_accounts.method', 'personal')]);
    }

    public function down(): void
    {
        Schema::table('telegram_connections', function (Blueprint $table): void {
            $table->dropColumn('description');
        });
    }
};
