<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('resumable_upload_capacity', fn (Blueprint $table) => $table->unsignedBigInteger('claim_sequence')->default(0));
        Schema::table('resumable_uploads', function (Blueprint $table): void {
            $table->unsignedSmallInteger('telegram_lease_slots')->default(1);
            $table->unsignedBigInteger('telegram_claim_order')->default(0);
            $table->index(['telegram_lease_expires_at', 'telegram_account_id'], 'resumable_forward_capacity_idx');
        });
    }

    public function down(): void
    {
        if (DB::table('resumable_uploads')->where('telegram_lease_expires_at', '>', now())->exists()) {
            throw new RuntimeException('Drain forwarding leases before rolling back capacity accounting.');
        }
        Schema::table('resumable_uploads', function (Blueprint $table): void {
            $table->dropIndex('resumable_forward_capacity_idx');
            $table->dropColumn(['telegram_lease_slots', 'telegram_claim_order']);
        });
        Schema::table('resumable_upload_capacity', fn (Blueprint $table) => $table->dropColumn('claim_sequence'));
    }
};
