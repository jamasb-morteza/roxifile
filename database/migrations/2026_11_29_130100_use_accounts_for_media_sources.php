<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_sources', function (Blueprint $table): void {
            $table->foreignId('telegram_account_id')->nullable()->constrained()->cascadeOnDelete();
            $table->bigInteger('sync_offset')->default(0);
            $table->bigInteger('latest_message_id')->default(0);
            $table->boolean('history_complete')->default(false);
        });
        DB::table('media_sources')->orderBy('id')->chunkById(100, function ($sources): void {
            foreach ($sources as $source) {
                DB::table('media_sources')->where('id', $source->id)->update([
                    'telegram_account_id' => DB::table('telegram_connections')->where('id', $source->telegram_connection_id)->value('telegram_account_id'),
                ]);
            }
        });
        Schema::table('media_sources', function (Blueprint $table): void {
            $table->dropUnique(['user_id', 'telegram_connection_id', 'chat_id']);
            $table->dropConstrainedForeignId('telegram_connection_id');
            $table->unique(['user_id', 'telegram_account_id', 'chat_id'], 'media_sources_account_chat_unique');
        });
    }

    public function down(): void
    {
        // Account-based sources may have no storage connection; reverting would lose their identity.
        throw new RuntimeException('Account-based music sources cannot be safely reverted.');
    }
};
