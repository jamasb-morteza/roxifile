<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_file_comments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('file_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->text('body');
            $table->timestamp('created_at');
            $table->unique(['workspace_id', 'file_id', 'id'], 'workspace_file_comments_scope_id');
            $table->foreign(['workspace_id', 'file_id', 'parent_id'], 'workspace_file_comments_parent_fk')
                ->references(['workspace_id', 'file_id', 'id'])->on('workspace_file_comments')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_file_comments');
    }
};
