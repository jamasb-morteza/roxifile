<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP INDEX IF EXISTS telegram_personal_account_owner_unique');
        DB::statement("CREATE INDEX telegram_personal_account_owner_index ON telegram_accounts (user_id) WHERE method = 'personal' AND is_system = false AND deleted_at IS NULL");
    }

    public function down(): void
    {
        DB::statement("CREATE UNIQUE INDEX telegram_personal_account_owner_unique ON telegram_accounts (user_id) WHERE method = 'personal' AND is_system = false AND deleted_at IS NULL");
        DB::statement('DROP INDEX IF EXISTS telegram_personal_account_owner_index');
    }
};
