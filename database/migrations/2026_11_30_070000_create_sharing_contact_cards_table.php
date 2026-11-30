<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sharing_contact_cards', function (Blueprint $table): void {
            $table->char('digest', 64)->primary();
            $table->char('fingerprint', 64);
            $table->foreign('fingerprint')->references('fingerprint')->on('sharing_devices')->cascadeOnDelete();
            $table->timestamp('created_at');
            $table->timestamp('revoked_at')->nullable();
            $table->index(['fingerprint', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sharing_contact_cards');
    }
};
