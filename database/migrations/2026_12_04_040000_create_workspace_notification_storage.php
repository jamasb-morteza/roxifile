<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->string('notifiable_type');
            $table->foreignId('notifiable_id')->constrained('users')->cascadeOnDelete();
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamp('email_attempted_at')->nullable();
            $table->timestamps();
            $table->index(['notifiable_type', 'notifiable_id', 'type', 'read_at']);
            $table->index(['notifiable_id', 'created_at']);
            $table->index(['type', 'created_at']);
        });
        Schema::table('users', fn (Blueprint $table) => $table->boolean('workspace_email_notifications')->default(false));
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('workspace_email_notifications'));
        Schema::dropIfExists('notifications');
    }
};
