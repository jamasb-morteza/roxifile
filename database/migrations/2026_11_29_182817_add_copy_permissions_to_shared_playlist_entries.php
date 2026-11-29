<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shared_playlist_entries', function (Blueprint $table): void {
            $table->boolean('allow_copy')->default(false);
        });
        Schema::table('shared_file_copies', function (Blueprint $table): void {
            $table->foreignId('shared_playlist_entry_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('shared_file_copies', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('shared_playlist_entry_id');
        });
        Schema::table('shared_playlist_entries', fn (Blueprint $table) => $table->dropColumn('allow_copy'));
    }
};
