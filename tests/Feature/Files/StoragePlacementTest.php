<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Models\Directory;
use App\Domains\Files\Models\File;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\OfflineScope;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class StoragePlacementTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private TelegramConnection $connection;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->owner = User::factory()->create();
        $this->connection = TelegramConnection::factory()->connected()->create(['user_id' => $this->owner->id, 'encryption_mode' => 'none']);
        $this->headers = ['X-Roxifile-Offline-Scope' => app(OfflineScope::class)->forUser($this->owner)['account']];
        $this->actingAs($this->owner);
    }

    private function rule(array $override = []): array
    {
        return ['name' => 'Images', 'encryption_mode' => 'none', 'file_type' => 'image', 'directory_id' => null, 'min_bytes' => null, 'max_bytes' => null, 'destinations' => [$this->connection->id], ...$override];
    }

    private function save(array $rules, int $revision = 0): TestResponse
    {
        return $this->putJson('/storage-placement', ['rules' => $rules, 'revision' => $revision], $this->headers);
    }

    public function test_ordered_rules_persist_with_revision_and_owner_scoped_quota_snapshot(): void
    {
        $folder = Directory::factory()->forUser($this->owner)->create();
        $other = TelegramConnection::factory()->connected()->create(['user_id' => $this->owner->id, 'encryption_mode' => 'none']);
        $this->connection->forceFill(['storage_limit_bytes' => 100])->save();
        File::factory()->uploaded()->create(['user_id' => $this->owner->id, 'telegram_connection_id' => $this->connection->id, 'size' => 25, 'deleted_at' => now()]);
        $rules = [$this->rule(['directory_id' => $folder->id, 'destinations' => [$this->connection->id, $other->id]]), $this->rule(['name' => 'Default', 'file_type' => null])];
        $this->save($rules)->assertNoContent();
        $this->save([])->assertConflict();
        $response = $this->getJson('/storage-placement', $this->headers)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('revision', 1)->assertJsonPath('rules', $rules);
        $connections = collect($response->json('connections'))->keyBy('id');
        $this->assertSame(75, $connections[$this->connection->id]['remaining_bytes']);
        $this->assertTrue($connections[$this->connection->id]['available']);
        $this->save([], 1)->assertNoContent();
        $this->getJson('/storage-placement', $this->headers)->assertJsonPath('rules', [])->assertJsonPath('revision', 2);
        Queue::assertNothingPushed();
    }

    public function test_foreign_mixed_encryption_and_invalid_size_rules_are_rejected_atomically(): void
    {
        $foreign = TelegramConnection::factory()->connected()->create(['encryption_mode' => 'none']);
        $encrypted = TelegramConnection::factory()->connected()->create(['user_id' => $this->owner->id, 'encryption_mode' => 'contents']);
        $folder = Directory::factory()->create();
        foreach ([
            $this->rule(['destinations' => [$foreign->id]]),
            $this->rule(['destinations' => [$this->connection->id, $encrypted->id]]),
            $this->rule(['destinations' => [$this->connection->id, $this->connection->id]]),
            $this->rule(['directory_id' => $folder->id]),
            $this->rule(['min_bytes' => 101, 'max_bytes' => 100]),
        ] as $invalid) {
            $this->save([$this->rule(), $invalid])->assertUnprocessable();
        }
        $this->assertDatabaseCount('storage_placement_settings', 0);
        $this->save([$this->rule(['encryption_mode' => 'contents', 'destinations' => [$encrypted->id]])])->assertNoContent();
        $this->getJson('/storage-placement')->assertForbidden();
        $this->getJson('/storage-placement', ['X-Roxifile-Offline-Scope' => str_repeat('0', 64)])->assertConflict();
        $this->actingAs(User::factory()->create())->getJson('/storage-placement', $this->headers)->assertConflict();
        $this->getJson('/storage-placement', ['X-Roxifile-Offline-Scope' => app(OfflineScope::class)->forUser(auth()->user())['account']])->assertOk()->assertJsonPath('rules', [])->assertJsonPath('connections', []);
    }
}
