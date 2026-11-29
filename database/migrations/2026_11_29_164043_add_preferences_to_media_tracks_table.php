<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_tracks', function (Blueprint $table): void {
            $table->boolean('favorite')->default(false);
            $table->unsignedTinyInteger('rating')->nullable();
            $table->index(['media_source_id', 'favorite']);
        });
    }

    public function down(): void
    {
        Schema::table('media_tracks', function (Blueprint $table): void {
            $table->dropIndex(['media_source_id', 'favorite']);
            $table->dropColumn(['favorite', 'rating']);
        });
    }
};
