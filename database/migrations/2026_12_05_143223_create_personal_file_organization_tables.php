<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personal_file_marks', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('file_id')->constrained()->cascadeOnDelete();
            $table->timestamp('starred_at')->nullable();
            $table->timestamp('opened_at', 6)->nullable();
            $table->primary(['user_id', 'file_id']);
            $table->index(['user_id', 'opened_at', 'file_id']);
            $table->index('file_id');
        });
        Schema::create('personal_directory_marks', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('directory_id')->constrained()->cascadeOnDelete();
            $table->timestamp('starred_at')->nullable();
            $table->timestamp('pinned_at')->nullable();
            $table->primary(['user_id', 'directory_id']);
            $table->index('directory_id');
        });
        Schema::create('personal_file_collections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->timestamps();
            $table->unique(['user_id', 'name']);
        });
        Schema::create('personal_file_collection_items', function (Blueprint $table): void {
            $table->foreignId('collection_id')->constrained('personal_file_collections')->cascadeOnDelete();
            $table->foreignId('file_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at');
            $table->primary(['collection_id', 'file_id']);
            $table->index('file_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personal_file_collection_items');
        Schema::dropIfExists('personal_file_collections');
        Schema::dropIfExists('personal_directory_marks');
        Schema::dropIfExists('personal_file_marks');
    }
};
