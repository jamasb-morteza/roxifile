<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Actions\EnsureStorageCapacity;
use App\Domains\Files\Actions\SubmitFileRequest;
use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Actions\SendTelegramUploadStream;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class FileRequestTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Directory $folder;

    private TelegramConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->owner = User::factory()->create();
        $this->folder = Directory::factory()->create(['user_id' => $this->owner->id, 'name' => 'Secret destination', 'path' => 'Secret destination']);
        $this->connection = TelegramConnection::factory()->connected()->create(['user_id' => $this->owner->id, 'encryption_mode' => 'none']);
    }

    private function settings(array $overrides = []): array
    {
        return [...[
            'name' => 'Collect receipts', 'description' => 'Please submit a receipt',
            'expires_at' => now()->addWeek()->toIso8601String(),
            'max_files' => 3, 'max_file_mib' => 1, 'max_total_mib' => 2,
        ], ...$overrides];
    }

    private function createLink(array $overrides = []): array
    {
        return $this->actingAs($this->owner)->postJson('/file-requests', [
            'directory_id' => $this->folder->id, 'connection_id' => $this->connection->id, ...$this->settings($overrides),
        ])->assertCreated()->json('request');
    }

    private function guest(): void
    {
        auth()->logout();
        $this->app['auth']->forgetGuards();
    }

    public function test_guest_can_submit_without_read_access_and_owner_can_monitor_receipts(): void
    {
        $this->mock(SendTelegramUploadStream::class, fn ($mock) => $mock->shouldReceive('handle')->once());
        $private = File::factory()->uploaded()->create(['user_id' => $this->owner->id, 'directory_id' => $this->folder->id, 'name' => 'private-document.pdf']);
        $link = $this->createLink();
        $token = basename($link['url']);
        $record = DB::table('file_requests')->find($link['id']);
        $this->assertSame(hash('sha256', $token), $record->token_hash);
        $this->assertStringNotContainsString($token, $record->encrypted_token);
        $this->guest();
        $this->get($link['url'])->assertOk()->assertSee('Collect receipts')->assertDontSee($this->folder->name)->assertDontSee($private->name)
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Frame-Options', 'DENY');
        $this->get('/file-requests')->assertRedirect(route('login'));
        $this->get('/files/'.$private->id.'/download')->assertRedirect(route('login'));
        $this->get($link['url'].'/files')->assertNotFound();
        $this->postJson($link['url'].'/submit', ['file' => UploadedFile::fake()->create('receipt.pdf', 100), 'sender_name' => 'Alice'])
            ->assertAccepted()->assertJsonStructure(['receipt', 'status'])->assertJsonMissingPath('file_id')->assertJsonMissingPath('operation_id')
            ->assertJsonPath('status', 'pending');
        $file = File::query()->where('name', 'receipt.pdf')->firstOrFail();
        $this->assertSame($this->owner->id, $file->user_id);
        $this->assertSame($this->folder->id, $file->directory_id);
        $this->assertSame($this->connection->id, $file->telegram_connection_id);
        $this->assertDatabaseHas('file_requests', ['id' => $link['id'], 'submission_count' => 1, 'submitted_bytes' => 102400]);
        $this->actingAs($this->owner)->getJson('/file-requests/'.$link['id'].'/submissions')->assertOk()
            ->assertJsonPath('submissions.data.0.sender_name', 'Alice')->assertJsonPath('submissions.data.0.file_id', $file->id);
        $this->get('/file-requests')->assertInertia(fn (AssertableInertia $page) => $page->component('file-requests/Index')->where('requests.data.0.submission_count', 1)->etc());
    }

    public function test_password_and_receipt_are_scoped_and_password_changes_invalidate_grants(): void
    {
        $this->mock(SendTelegramUploadStream::class, fn ($mock) => $mock->shouldReceive('handle')->once());
        $link = $this->createLink(['password' => 'strong-secret']);
        $other = $this->createLink();
        $row = DB::table('file_requests')->find($link['id']);
        $this->assertNotSame('strong-secret', $row->password_hash);
        $this->guest();
        $this->get($link['url'])->assertOk()->assertDontSee('Collect receipts');
        $this->postJson($link['url'].'/submit', ['file' => UploadedFile::fake()->create('receipt.pdf', 1)])->assertForbidden();
        $this->postJson($link['url'].'/unlock', ['password' => 'wrong-secret'])->assertUnprocessable();
        $this->postJson($link['url'].'/unlock', ['password' => 'strong-secret'])->assertOk();
        $receipt = $this->postJson($link['url'].'/submit', ['file' => UploadedFile::fake()->create('receipt.pdf', 1)])->assertAccepted()->json('receipt');
        $url = $link['url'].'/receipts/'.$receipt;
        $this->getJson($url)->assertExactJson(['status' => 'pending', 'progress' => 0]);
        $this->getJson($other['url'].'/receipts/'.$receipt)->assertNotFound();
        $this->getJson($link['url'].'/receipts/'.str_repeat('a', 64))->assertNotFound();
        FileOperation::query()->where('operation', 'upload')->update(['status' => 'completed', 'progress' => 100]);
        $this->getJson($url)->assertExactJson(['status' => 'completed', 'progress' => 100]);
        $this->actingAs($this->owner)->putJson('/file-requests/'.$link['id'], $this->settings(['password' => 'changed-secret']))->assertOk();
        $this->guest();
        $this->getJson($url)->assertForbidden();
        $this->postJson($link['url'].'/unlock', ['password' => 'changed-secret'])->assertOk();
        $this->getJson($url)->assertExactJson(['status' => 'completed', 'progress' => 100]);
    }

    public function test_owner_scope_destination_and_quota_validation(): void
    {
        $other = User::factory()->create();
        $foreignDirectory = Directory::factory()->create(['user_id' => $other->id]);
        $encrypted = TelegramConnection::factory()->connected()->create(['user_id' => $this->owner->id, 'encryption_mode' => 'contents']);
        $this->actingAs($this->owner);
        $this->postJson('/file-requests', [...$this->settings(), 'directory_id' => $foreignDirectory->id, 'connection_id' => $this->connection->id])->assertNotFound();
        $this->postJson('/file-requests', [...$this->settings(), 'directory_id' => $this->folder->id, 'connection_id' => $encrypted->id])->assertNotFound();
        $link = $this->createLink();
        $this->actingAs($other)->getJson('/file-requests/'.$link['id'].'/submissions')->assertNotFound();
        $this->putJson('/file-requests/'.$link['id'], $this->settings())->assertNotFound();
        $this->deleteJson('/file-requests/'.$link['id'])->assertNotFound();
        $this->get('/file-requests')->assertInertia(fn (AssertableInertia $page) => $page->has('requests.data', 0)->etc());
        $this->guest();
        $this->postJson($link['url'].'/submit', ['file' => UploadedFile::fake()->create('malicious.pdf', 1), 'directory_id' => $foreignDirectory->id])->assertUnprocessable();
        $this->postJson($link['url'].'/submit', ['file' => UploadedFile::fake()->create('large.pdf', 1025)])->assertUnprocessable();
        config(['telegram.storage.max_user_bytes' => 1]);
        $this->postJson($link['url'].'/submit', ['file' => UploadedFile::fake()->create('quota.pdf', 1)])->assertUnprocessable();
        $this->assertDatabaseCount('file_request_submissions', 0);
        $this->assertDatabaseHas('file_requests', ['id' => $link['id'], 'submission_count' => 0]);
    }

    public function test_count_and_total_bytes_are_enforced_and_revocation_preserves_received_files(): void
    {
        $this->mock(SendTelegramUploadStream::class, fn ($mock) => $mock->shouldReceive('handle')->twice());
        $link = $this->createLink(['max_files' => 2, 'max_file_mib' => 2, 'max_total_mib' => 2]);
        $this->guest();
        $this->postJson($link['url'].'/submit', ['file' => UploadedFile::fake()->create('a.pdf', 1536)])->assertAccepted();
        $this->postJson($link['url'].'/submit', ['file' => UploadedFile::fake()->create('too-big.pdf', 513)])->assertUnprocessable();
        $this->postJson($link['url'].'/submit', ['file' => UploadedFile::fake()->create('b.pdf', 512)])->assertAccepted();
        $this->postJson($link['url'].'/submit', ['file' => UploadedFile::fake()->create('c.pdf', 1)])->assertUnprocessable();
        $this->assertDatabaseHas('file_requests', ['id' => $link['id'], 'submission_count' => 2, 'submitted_bytes' => 2097152]);
        $this->get($link['url'])->assertOk()->assertSee('This file request has reached its submission limit.');
        $this->actingAs($this->owner)->deleteJson('/file-requests/'.$link['id'])->assertNoContent();
        $this->guest();
        $this->get($link['url'])->assertNotFound();
        $this->postJson($link['url'].'/submit', ['file' => UploadedFile::fake()->create('late.pdf', 1)])->assertNotFound();
        $this->assertDatabaseHas('files', ['user_id' => $this->owner->id, 'name' => 'a.pdf', 'deleted_at' => null]);
    }

    public function test_expiry_deleted_folder_and_encrypted_connection_fail_closed(): void
    {
        $link = $this->createLink(['expires_at' => now()->addMinute()->toIso8601String()]);
        $second = $this->createLink();
        $this->guest();
        $this->travel(2)->minutes();
        $this->get($link['url'])->assertNotFound();
        $this->postJson($link['url'].'/submit', ['file' => UploadedFile::fake()->create('expired.pdf', 1)])->assertNotFound();
        $this->connection->update(['encryption_mode' => 'contents']);
        $this->get($second['url'])->assertNotFound();
        $this->connection->update(['encryption_mode' => 'none']);
        $this->folder->delete();
        $this->postJson($second['url'].'/submit', ['file' => UploadedFile::fake()->create('deleted.pdf', 1)])->assertNotFound();
        $this->assertDatabaseCount('file_request_submissions', 0);
    }

    public function test_reservation_rechecks_revocation_and_never_starts_transport_on_denial(): void
    {
        $link = $this->createLink();
        $this->mock(EnsureStorageCapacity::class, function ($mock) use ($link): void {
            $mock->shouldReceive('handle')->once()->andReturnUsing(function () use ($link): void {
                DB::table('file_requests')->where('id', $link['id'])->update(['revoked_at' => now()]);
            });
        });
        $this->mock(SendTelegramUploadStream::class, fn ($mock) => $mock->shouldNotReceive('handle'));
        $this->guest();
        $this->postJson($link['url'].'/submit', ['file' => UploadedFile::fake()->create('denied.pdf', 1)])->assertNotFound();
        $this->assertDatabaseCount('file_request_submissions', 0);
        $this->assertDatabaseMissing('files', ['name' => 'denied.pdf']);
    }

    public function test_failed_transport_consumes_reserved_slot_and_receipt_reports_failure(): void
    {
        $this->mock(SendTelegramUploadStream::class, fn ($mock) => $mock->shouldReceive('handle')->once()->andThrow(new \RuntimeException('offline')));
        $link = $this->createLink(['max_files' => 1]);
        $this->guest();
        $result = $this->postJson($link['url'].'/submit', ['file' => UploadedFile::fake()->create('failed.pdf', 1)])->assertAccepted()->assertJsonPath('status', 'failed')->json();
        $this->getJson($link['url'].'/receipts/'.$result['receipt'])->assertExactJson(['status' => 'failed', 'progress' => 0]);
        $this->postJson($link['url'].'/submit', ['file' => UploadedFile::fake()->create('retry.pdf', 1)])->assertUnprocessable();
        $this->assertDatabaseHas('file_requests', ['id' => $link['id'], 'submission_count' => 1]);
    }

    public function test_password_attempts_are_rate_limited(): void
    {
        $link = $this->createLink(['password' => 'strong-secret']);
        $this->guest();
        for ($i = 0; $i < 8; $i++) {
            $this->postJson($link['url'].'/unlock', ['password' => 'wrong-password'])->assertUnprocessable();
        }
        $this->postJson($link['url'].'/unlock', ['password' => 'strong-secret'])->assertTooManyRequests();
    }

    public function test_request_errors_keep_sensitive_headers_and_redact_unexpected_failures(): void
    {
        $link = $this->createLink(['password' => 'strong-secret']);
        $this->guest();
        $this->get($link['url'])->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson($link['url'].'/unlock', ['password' => 'wrong-password'])->assertUnprocessable()
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->postJson($link['url'].'/submit', ['file' => UploadedFile::fake()->create('receipt.pdf', 1)])->assertForbidden()
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Frame-Options', 'DENY');
        $this->get('/r/'.str_repeat('a', 64))->assertNotFound()
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->actingAs(User::factory()->create())->getJson('/file-requests/'.$link['id'].'/submissions')->assertNotFound()
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->guest();

        $secret = 'synthetic-private-exception-detail';
        config(['app.debug' => true]);
        Log::spy();
        $this->mock(SubmitFileRequest::class, fn ($mock) => $mock->shouldReceive('resolve')->once()->andThrow(new \RuntimeException($secret)));
        $this->get($link['url'])->assertStatus(500)->assertSee('Sharing operation failed.')
            ->assertDontSee($secret)->assertHeader('Cache-Control', 'no-store, private');
        Log::shouldHaveReceived('error')->once()->with('Sharing operation failed.', ['exception_type' => \RuntimeException::class]);
    }

    public function test_password_grant_expires_without_extending_request_lifetime(): void
    {
        $link = $this->createLink(['password' => 'strong-secret', 'expires_at' => now()->addHours(2)->toIso8601String()]);
        $this->guest();
        $this->postJson($link['url'].'/unlock', ['password' => 'strong-secret'])->assertOk();
        $this->get($link['url'])->assertOk()->assertSee('Collect receipts');
        $this->travel(61)->minutes();
        $this->get($link['url'])->assertOk()->assertDontSee('Collect receipts');
        $this->postJson($link['url'].'/submit', ['file' => UploadedFile::fake()->create('receipt.pdf', 1)])->assertForbidden();
        $this->postJson($link['url'].'/unlock', ['password' => 'strong-secret'])->assertOk();
        $this->travel(60)->minutes();
        $this->get($link['url'])->assertNotFound();
        $this->assertDatabaseCount('file_request_submissions', 0);
    }

    public function test_bot_limit_and_immutable_destination_are_validated(): void
    {
        $this->connection->update(['method' => 'bot']);
        $this->actingAs($this->owner)->postJson('/file-requests', [...$this->settings(['max_file_mib' => 21, 'max_total_mib' => 30]), 'directory_id' => $this->folder->id, 'connection_id' => $this->connection->id])->assertUnprocessable();
        $link = $this->createLink(['max_files' => 1]);
        $this->putJson('/file-requests/'.$link['id'], [...$this->settings(), 'directory_id' => $this->folder->id])->assertUnprocessable();
        $this->mock(SendTelegramUploadStream::class, fn ($mock) => $mock->shouldReceive('handle')->once());
        $this->guest();
        $this->postJson($link['url'].'/submit', ['file' => UploadedFile::fake()->create('first.pdf', 1)])->assertAccepted();
        $this->postJson($link['url'].'/submit', ['file' => UploadedFile::fake()->create('second.pdf', 1)])->assertUnprocessable();
        $this->assertDatabaseHas('file_requests', ['id' => $link['id'], 'submission_count' => 1, 'submitted_bytes' => 1024]);
    }
}
