<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('resumable_uploads', function (Blueprint $table): void {
            $table->unsignedBigInteger('telegram_dispatch_order')->default(0);
            $table->index(['user_id', 'telegram_dispatch_order'], 'resumable_tenant_dispatch_idx');
        });
        // Recover approximate service history only for rows that have
        // evidence of an actual claim. New ingress alone is not service.
        DB::table('resumable_uploads')->where(function ($query): void {
            $query->where('telegram_generation', '>', 0)->orWhere('telegram_attempts', '>', 0)
                ->orWhere('publication_attempts', '>', 0)->orWhereNotNull('telegram_lease_token');
        })->update(['telegram_dispatch_order' => DB::raw('telegram_claim_order')]);
    }

    public function down(): void
    {
        Schema::table('resumable_uploads', function (Blueprint $table): void {
            $table->dropIndex('resumable_tenant_dispatch_idx');
            $table->dropColumn('telegram_dispatch_order');
        });
    }
};
