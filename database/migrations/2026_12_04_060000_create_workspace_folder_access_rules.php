<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_folder_access_rules', function (Blueprint $table): void {
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('directory_id')->constrained('directories')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('maximum_role', 16);
            $table->timestamps();
            $table->primary(['workspace_id', 'directory_id', 'user_id']);
            $table->index(['workspace_id', 'user_id', 'directory_id']);
            $table->index('directory_id');
        });
        Schema::table('workspace_events', function (Blueprint $table): void {
            $table->foreignId('subject_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('maximum_role', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workspace_events', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('subject_user_id');
            $table->dropColumn('maximum_role');
        });
        Schema::dropIfExists('workspace_folder_access_rules');
    }
};
