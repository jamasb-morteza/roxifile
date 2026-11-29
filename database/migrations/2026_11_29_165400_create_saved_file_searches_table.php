<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_file_searches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('kind', 20);
            $table->json('filters');
            $table->timestamps();
            $table->unique(['user_id', 'kind', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_file_searches');
    }
};
