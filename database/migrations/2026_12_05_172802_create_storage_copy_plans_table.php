<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_copy_plans', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('batch');
            $table->string('payload', 64);
            $table->json('manifest');
            $table->unsignedInteger('cursor')->default(0);
            $table->unsignedInteger('total');
            $table->boolean('cancelled')->default(false);
            $table->timestamps();
            $table->primary(['user_id', 'batch']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_copy_plans');
    }
};
