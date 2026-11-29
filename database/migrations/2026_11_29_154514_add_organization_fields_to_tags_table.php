<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tags', function (Blueprint $table): void {
            $table->string('color', 7)->nullable();
            $table->string('icon', 32)->nullable();
            $table->string('description', 500)->nullable();
            $table->string('category', 64)->nullable();
        });

        Schema::table('file_tags', function (Blueprint $table): void {
            $table->index(['tag_id', 'file_id']);
        });
    }

    public function down(): void
    {
        Schema::table('file_tags', function (Blueprint $table): void {
            $table->dropIndex(['tag_id', 'file_id']);
        });

        Schema::table('tags', function (Blueprint $table): void {
            $table->dropColumn(['color', 'icon', 'description', 'category']);
        });
    }
};
