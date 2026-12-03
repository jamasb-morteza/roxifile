<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('resumable_upload_capacity', fn (Blueprint $table) => $table->boolean('admission_paused')->default(false));
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            // Operators must first quiesce every writer and worker. Lock the
            // capacity row before checking upload state, just as create does.
            $gate = DB::table('resumable_upload_capacity')->where('id', 1)->lockForUpdate()->first();
            if ($gate === null || ! isset($gate->admission_paused) || $gate->admission_paused
                || DB::table('resumable_uploads')->where('state', '!=', 'cleaned')->exists()
                || DB::table('resumable_uploads')->where('telegram_lease_expires_at', '>', now())->exists()
                || DB::table('resumable_uploads')->whereNotNull('publication_started_at')->whereNull('publication_file_id')->exists()) {
                throw new RuntimeException('Resolve transfers and explicitly reopen admission before schema rollback.');
            }
            Schema::table('resumable_upload_capacity', fn (Blueprint $table) => $table->dropColumn('admission_paused'));
        });
    }
};
