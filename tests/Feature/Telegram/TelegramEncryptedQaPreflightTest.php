<?php

namespace Tests\Feature\Telegram;

use App\Domains\Files\Models\File;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TelegramEncryptedQaPreflightTest extends TestCase
{
    use RefreshDatabase;

    private function worker(): void
    {
        DB::table('telegram_worker_status')->insert(['id' => 1, 'last_heartbeat_at' => now(), 'roxi_connected' => true, 'session_loaded' => true]);
    }

    private function destination(string $role): TelegramConnection
    {
        return TelegramConnection::factory()->connected()->create([
            'name' => 'RoxiFile F.3 QA '.$role,
            'encryption_mode' => 'contents_and_metadata',
            'vault_envelope' => ['fixture' => 'must-not-be-printed'],
            'chat_username' => null,
        ]);
    }

    public function test_preflight_requires_explicit_destinations_and_worker(): void
    {
        $this->artisan('telegram:encrypted-qa-preflight')->assertFailed();
        $this->worker();
        TelegramConnection::factory()->connected()->create();
        $this->artisan('telegram:encrypted-qa-preflight')->expectsOutput('Sender: exactly one explicitly designated QA connection is required.')->assertFailed();
        $this->assertDatabaseCount('telegram_connections', 1);
        $this->assertDatabaseCount('files', 0);
    }

    public function test_preflight_passes_only_for_distinct_empty_protected_destinations(): void
    {
        $this->worker();
        $sender = $this->destination('Sender');
        $recipient = $this->destination('Recipient');
        $this->artisan('telegram:encrypted-qa-preflight')->expectsOutput('Recipient: local destination checks passed.')->doesntExpectOutput('must-not-be-printed')->assertSuccessful();
        $recipient->update(['user_id' => $sender->user_id]);
        $this->artisan('telegram:encrypted-qa-preflight')->assertFailed();
        $recipient->update(['user_id' => User::factory()->create()->id, 'chat_id' => $sender->chat_id]);
        $this->artisan('telegram:encrypted-qa-preflight')->assertFailed();
        $recipient->update(['chat_id' => $sender->chat_id + 1, 'encryption_mode' => 'none']);
        $this->artisan('telegram:encrypted-qa-preflight')->assertFailed();
        $recipient->update(['encryption_mode' => 'contents_and_metadata']);
        $file = File::factory()->uploaded()->create(['user_id' => $recipient->user_id, 'telegram_connection_id' => $recipient->id, 'telegram_account_id' => $recipient->telegram_account_id]);
        $file->delete();
        $this->artisan('telegram:encrypted-qa-preflight')->assertFailed();
        $this->assertDatabaseCount('file_operations', 0);
    }

    public function test_preflight_refuses_production_before_database_access(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        $this->artisan('telegram:encrypted-qa-preflight')->expectsOutput('QA preflight is restricted to local and testing environments.')->assertFailed();
    }
}
