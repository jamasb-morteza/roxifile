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
            $table->boolean('telegram_window_mode')->default(false);
        });
        Schema::create('resumable_upload_parts', function (Blueprint $table): void {
            $table->foreignUuid('upload_id')->constrained('resumable_uploads')->cascadeOnDelete();
            $table->unsignedInteger('generation');
            $table->unsignedInteger('part_index');
            $table->string('digest', 64);
            $table->unsignedInteger('length');
            $table->unsignedInteger('attempts')->default(0);
            $table->uuid('lease_token');
            $table->timestamp('lease_expires_at');
            $table->boolean('acknowledged')->default(false);
            $table->primary(['upload_id', 'generation', 'part_index'], 'resumable_parts_identity');
        });
    }

    public function down(): void
    {
        // Never silently downgrade a reservation with an out-of-order ACK.
        if (DB::table('resumable_uploads')->where('telegram_window_mode', true)->exists()) {
            throw new RuntimeException('Drain window-mode reservations before rolling back.');
        }
        Schema::dropIfExists('resumable_upload_parts');
        Schema::table('resumable_uploads', fn (Blueprint $table) => $table->dropColumn('telegram_window_mode'));
    }
};
