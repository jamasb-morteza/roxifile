<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('encrypted_copy_plans', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('batch');
            $table->string('payload', 64);
            $table->json('entries');
            $table->json('tree_context')->nullable();
            $table->boolean('cancelled')->default(false);
            $table->boolean('finished')->default(false);
            $table->timestamps();
            $table->primary(['user_id', 'batch']);
            $table->index(['user_id', 'finished', 'cancelled', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('encrypted_copy_plans');
    }
};
