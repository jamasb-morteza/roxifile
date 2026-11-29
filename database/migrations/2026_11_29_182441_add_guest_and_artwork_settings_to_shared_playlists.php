<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shared_playlists', function (Blueprint $table): void {
            $table->boolean('allow_guests')->default(false);
            $table->text('cover_jpeg')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shared_playlists', fn (Blueprint $table) => $table->dropColumn(['allow_guests', 'cover_jpeg']));
    }
};
