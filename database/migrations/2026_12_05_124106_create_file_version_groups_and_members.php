<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_version_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('current_file_id')->nullable()->constrained('files')->nullOnDelete();
            $table->unsignedInteger('revision')->default(1);
            $table->unsignedInteger('next_version')->default(2);
            $table->timestamps();
        });
        Schema::create('file_version_members', function (Blueprint $table) {
            $table->foreignId('group_id')->constrained('file_version_groups')->cascadeOnDelete();
            $table->foreignId('file_id')->unique()->constrained('files')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->timestamp('created_at');
            $table->primary(['group_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_version_members');
        Schema::dropIfExists('file_version_groups');
    }
};
