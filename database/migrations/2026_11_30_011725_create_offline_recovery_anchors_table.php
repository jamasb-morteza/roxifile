<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offline_recovery_anchors', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('manifest_id');
            $table->char('scope', 64);
            $table->char('digest', 64);
            $table->boolean('revoked')->default(false);
            $table->primary(['user_id', 'manifest_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offline_recovery_anchors');
    }
};
