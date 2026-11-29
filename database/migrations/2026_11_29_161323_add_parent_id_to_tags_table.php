<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tags', function (Blueprint $table): void {
            $table->foreignId('parent_id')->nullable()->constrained('tags')->nullOnDelete();
            $table->index(['user_id', 'parent_id']);
        });
    }

    public function down(): void
    {
        Schema::table('tags', function (Blueprint $table): void {
            $table->dropIndex(['user_id', 'parent_id']);
            $table->dropConstrainedForeignId('parent_id');
        });
    }
};
