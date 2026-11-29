<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('directory_tags', function (Blueprint $table): void {
            $table->foreignId('directory_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained()->cascadeOnDelete();
            $table->primary(['directory_id', 'tag_id']);
            $table->index(['tag_id', 'directory_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('directory_tags');
    }
};
