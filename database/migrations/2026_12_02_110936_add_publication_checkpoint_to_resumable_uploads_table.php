<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('resumable_uploads', function (Blueprint $table): void {
            $table->bigInteger('publication_random_id')->nullable()->unique();
            $table->timestamp('publication_started_at')->nullable();
            $table->bigInteger('publication_document_id')->nullable();
            $table->bigInteger('publication_candidate_message_id')->nullable();
            $table->bigInteger('publication_message_id')->nullable();
            $table->unsignedBigInteger('publication_file_id')->nullable();
            $table->string('publication_mime', 255)->nullable();
            $table->unsignedInteger('publication_attempts')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('resumable_uploads', function (Blueprint $table): void {
            $table->dropUnique(['publication_random_id']);
            $table->dropColumn(['publication_random_id', 'publication_started_at', 'publication_document_id',
                'publication_candidate_message_id', 'publication_message_id', 'publication_file_id', 'publication_mime', 'publication_attempts']);
        });
    }
};
