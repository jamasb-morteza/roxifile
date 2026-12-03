<?php

namespace Tests\Feature\Telegram;

use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;
use App\Domains\Telegram\Runtime\MediaDcObservation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MediaDcObservationTest extends TestCase
{
    use RefreshDatabase;

    public function test_observations_are_throttled_refresh_on_dc_change_and_expire(): void
    {
        $this->freezeTime();
        $connection = TelegramConnection::factory()->connected()->create();
        MediaDcObservation::record($connection, -4);
        $first = MediaDcObservation::snapshots([$connection])[$connection->id];
        $this->assertSame(4, $first['dc']);
        $this->travel(15)->seconds();
        MediaDcObservation::record($connection, -4);
        $this->assertSame($first, MediaDcObservation::snapshots([$connection])[$connection->id]);
        MediaDcObservation::record($connection, -2);
        $second = MediaDcObservation::snapshots([$connection])[$connection->id];
        $this->assertSame(2, $second['dc']);
        $this->assertNotSame($first['observed_at'], $second['observed_at']);
        $this->travel(31)->seconds();
        MediaDcObservation::record($connection, -2);
        $this->assertNotSame($second['observed_at'], MediaDcObservation::snapshots([$connection])[$connection->id]['observed_at']);
        $this->travel(301)->seconds();
        $this->assertSame([], MediaDcObservation::snapshots([$connection]));
    }

    public function test_invalid_dc_and_changed_identity_do_not_expose_a_route(): void
    {
        $connection = TelegramConnection::factory()->connected()->create();
        MediaDcObservation::record($connection, 999);
        $this->assertSame([], MediaDcObservation::snapshots([$connection]));
        MediaDcObservation::record($connection, -4);
        $this->assertSame(4, MediaDcObservation::snapshots([$connection])[$connection->id]['dc']);
        $connection->chat_id++;
        $this->assertSame([], MediaDcObservation::snapshots([$connection]));
        $connection->chat_id--;
        $connection->proxy_bypass = ! $connection->proxy_bypass;
        $this->assertSame([], MediaDcObservation::snapshots([$connection]));
    }

    public function test_disabled_or_deleted_connections_do_not_expose_cached_observations(): void
    {
        $connection = TelegramConnection::factory()->connected()->create();
        MediaDcObservation::record($connection, -4);
        $this->assertSame(4, MediaDcObservation::snapshots([$connection])[$connection->id]['dc']);
        $connection->update(['status' => 'disabled']);
        $this->assertSame([], MediaDcObservation::snapshots([$connection]));
        MediaDcObservation::record($connection, -2);
        $this->assertSame([], MediaDcObservation::snapshots([$connection]));
        $connection->update(['status' => 'connected']);
        $connection->delete();
        $this->assertSame([], MediaDcObservation::snapshots([$connection]));
    }

    public function test_cache_failure_is_advisory_only(): void
    {
        $connection = TelegramConnection::factory()->connected()->create();
        Cache::shouldReceive('put')->once()->andThrow(new \RuntimeException('Fixture unavailable'));
        Cache::shouldReceive('many')->once()->andThrow(new \RuntimeException('Fixture unavailable'));
        MediaDcObservation::record($connection, -4);
        $this->assertSame([], MediaDcObservation::snapshots([$connection]));
    }

    public function test_connections_page_exposes_only_owners_numeric_observation_without_network_request(): void
    {
        Http::fake();
        $connection = TelegramConnection::factory()->connected()->create();
        $other = TelegramConnection::factory()->connected()->create();
        MediaDcObservation::record($connection, -4);
        MediaDcObservation::record($other, -2);
        $this->actingAs($connection->user)->withoutVite()->get('/telegram/connections')
            ->assertInertia(fn ($page) => $page->has('connections', 1)
                ->where('connections.0.id', $connection->id)
                ->where('connections.0.dc_observation.dc', 4)
                ->has('connections.0.dc_observation', 2)
                ->has('connections.0.dc_observation.observed_at'));
        $this->actingAs(User::factory()->create())->get('/telegram/connections')
            ->assertInertia(fn ($page) => $page->has('connections', 0));
        Http::assertNothingSent();
    }
}
