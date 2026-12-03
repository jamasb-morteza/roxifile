<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Models\ResumableUpload;
use App\Domains\Files\Services\PipelinedUploadSpool;
use App\Domains\Files\Services\ResumableUploadAdmission;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class TusTransferPresentationTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(array $attributes = []): ResumableUpload
    {
        config(['resumable-upload.enabled' => true, 'resumable-upload.allow_plaintext' => true,
            'resumable-upload.forward_enabled' => true, 'resumable-upload.publication_enabled' => true,
            'resumable-upload.parallel_parts' => 4]);
        $connection = TelegramConnection::factory()->connected()->create();
        $row = ResumableUpload::factory()->create(['telegram_connection_id' => $connection->id, ...$attributes]);
        $this->actingAs(User::findOrFail($row->user_id));

        return $row;
    }

    private function listRow(): array
    {
        return $this->getJson('/files/tus', ['Tus-Resumable' => '1.0.0'])->assertOk()->json('transfers.0');
    }

    public function test_parallel_projection_uses_current_generation_and_contiguous_prefix_only_once(): void
    {
        if (! Schema::hasTable('resumable_upload_parts')) {
            $this->markTestSkipped('Parallel ledger migration not present.');
        }
        $part = PipelinedUploadSpool::PART_BYTES;
        $row = $this->fixture(['length' => 4 * $part, 'offset' => 4 * $part, 'state' => 'received']);
        $row->forceFill(['telegram_window_mode' => true, 'telegram_acked_bytes' => $part,
            'telegram_generation' => 2, 'telegram_state' => 'forwarding', 'telegram_lease_expires_at' => now()->addMinute(),
            'telegram_lease_token' => (string) Str::uuid()])->save();
        foreach ([[2, 2, true], [2, 1, false], [2, 0, true], [1, 3, true]] as [$generation,$index,$ack]) {
            DB::table('resumable_upload_parts')->insert(['upload_id' => $row->id, 'generation' => $generation,
                'part_index' => $index, 'digest' => str_repeat('a', 64), 'length' => $part,
                'acknowledged' => $ack, 'lease_token' => (string) Str::uuid(), 'lease_expires_at' => now()->addMinute()]);
        }
        $actual = $this->listRow();
        $this->assertSame($part, $actual['acknowledged']);
        $this->assertSame(2 * $part, $actual['total_acknowledged']);
        $this->assertSame(['total_parts' => 4, 'acknowledged_parts' => 2, 'leased_parts' => 1, 'configured_concurrency' => 4], $actual['parallel']);
        $this->assertArrayNotHasKey('telegram_lease_token', $actual);
        $this->assertArrayNotHasKey('digest', $actual);
    }

    public function test_media_route_projection_exposes_only_numeric_generation_and_redirect_dc(): void
    {
        $row = $this->fixture();
        $row->forceFill(['telegram_dc' => -2, 'telegram_redirect_dc' => -4,
            'telegram_route' => str_repeat('a', 64), 'telegram_file_id' => 741])->save();
        $actual = $this->listRow();
        $this->assertSame(2, $actual['media_dc']);
        $this->assertSame(4, $actual['redirect_dc']);
        $this->assertArrayNotHasKey('telegram_route', $actual);
        $this->assertArrayNotHasKey('telegram_file_id', $actual);
        $row->forceFill(['telegram_dc' => 999, 'telegram_redirect_dc' => null])->save();
        $this->assertNull($this->listRow()['media_dc']);
        $this->assertNull($this->listRow()['redirect_dc']);
    }

    public function test_retry_schedule_and_actions_are_server_derived(): void
    {
        $row = $this->fixture(['offset' => 4]);
        $row->forceFill(['telegram_state' => 'retrying', 'telegram_available_at' => now()->addSeconds(30)])->save();
        $actual = $this->listRow();
        $this->assertNotNull($actual['retry_at']);
        $this->assertSame(['retry' => false, 'cancel' => true, 'clear' => false], $actual['actions']);
        $row->forceFill(['telegram_state' => 'failed', 'telegram_error' => 'network', 'telegram_available_at' => null])->save();
        $this->assertTrue($this->listRow()['actions']['retry']);
        $row->forceFill(['publication_started_at' => now()])->save();
        $this->assertSame(['retry' => false, 'cancel' => false, 'clear' => false], $this->listRow()['actions']);
    }

    public function test_delete_intent_is_fenced_and_cancellation_outcome_is_explicit(): void
    {
        $row = $this->fixture();
        $url = '/files/tus/'.$row->id;
        // DELETE is bodyless on the wire; deleteJson() encodes [] as a body.
        $this->deleteJson($url, [], ['Tus-Resumable' => '1.0.0', 'Roxi-Transfer-Action' => 'clear'])->assertBadRequest();
        $this->call('DELETE', $url, [], [], [], ['HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_ROXI_TRANSFER_ACTION' => 'clear'], '')->assertConflict();
        $this->assertDatabaseHas('resumable_uploads', ['id' => $row->id, 'state' => 'receiving']);
        $this->call('DELETE', $url, [], [], [], ['HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_ROXI_TRANSFER_ACTION' => 'cancel'], '')
            ->assertNoContent()->assertHeader('Roxi-Transfer-Outcome', 'cancelled');
        $this->assertDatabaseMissing('resumable_uploads', ['id' => $row->id]);
    }

    public function test_new_upload_modes_require_full_pipeline(): void
    {
        $row = $this->fixture();
        config(['resumable-upload.allow_encrypted' => false]);
        $this->get(route('files.index'))->assertInertia(fn ($page) => $page->where('tus_upload_modes.plaintext', true)->where('tus_upload_modes.encrypted', false));
        $admission = app(ResumableUploadAdmission::class);
        $admission->setPaused(true);
        $this->get(route('files.index'))->assertInertia(fn ($page) => $page->where('tus_admission_paused', true)
            ->where('tus_transfers_enabled', true)->where('tus_upload_modes.plaintext', false)->where('tus_upload_modes.encrypted', false));
        $this->assertSame($row->id, $this->listRow()['id']);
        $admission->setPaused(false);
        $this->get(route('files.index'))->assertInertia(fn ($page) => $page->where('tus_admission_paused', false)->where('tus_upload_modes.plaintext', true));
        config(['resumable-upload.publication_enabled' => false]);
        $this->get(route('files.index'))->assertInertia(fn ($page) => $page->where('tus_upload_modes.plaintext', false)->where('tus_upload_modes.encrypted', false));
    }
}
