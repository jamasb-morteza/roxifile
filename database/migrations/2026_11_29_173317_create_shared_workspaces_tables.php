<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspaces', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('directory_id')->nullable()->constrained('directories')->nullOnDelete();
            $table->foreignId('telegram_connection_id')->nullable()->constrained('telegram_connections')->nullOnDelete();
            $table->string('name', 100);
            $table->string('description', 500)->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'archived_at']);
        });
        Schema::create('workspace_members', function (Blueprint $table): void {
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 16);
            $table->unsignedBigInteger('last_read_event_id')->default(0);
            $table->timestamps();
            $table->primary(['workspace_id', 'user_id']);
            $table->index(['user_id', 'workspace_id']);
        });
        Schema::create('workspace_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event', 32);
            $table->foreignId('file_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body')->nullable();
            $table->timestamp('created_at');
            $table->index(['workspace_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_events');
        Schema::dropIfExists('workspace_members');
        Schema::dropIfExists('workspaces');
    }
};
