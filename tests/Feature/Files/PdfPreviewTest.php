<?php

namespace Tests\Feature\Files;

use App\Domains\Files\Models\File;
use App\Domains\Files\Models\FileOperation;
use App\Domains\Files\Services\SandboxedPdfRenderer;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\OfflineScope;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PdfPreviewTest extends TestCase
{
    use RefreshDatabase;

    private function fixturePdf(): string
    {
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R 4 0 R] /Count 2 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 400] /Resources << /Font << /F1 5 0 R >> >> /Contents 6 0 R >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 400 300] /Resources << /Font << /F1 5 0 R >> >> /Contents 7 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        foreach (['First page: research', 'Second page: notes'] as $label) {
            $content = 'BT /F1 16 Tf 20 100 Td ('.$label.') Tj ET';
            $objects[] = '<< /Length '.strlen($content)." >>\nstream\n".$content."\nendstream";
        }
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n".$object."\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf."trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
    }

    private function fixture(array $attributes = []): array
    {
        $pdf = $this->fixturePdf();
        $connection = TelegramConnection::factory()->connected()->create(['encryption_mode' => 'none']);
        $file = File::factory()->uploaded()->create([
            'user_id' => $connection->user_id, 'telegram_connection_id' => $connection->id,
            'telegram_account_id' => $connection->telegram_account_id, 'telegram_chat_id' => $connection->chat_id,
            'mime_type' => 'application/pdf', 'size' => strlen($pdf), 'checksum' => hash('sha256', $pdf),
            ...$attributes,
        ]);
        Storage::disk('local')->put('telegram-download/pdf-'.$file->id, $pdf);
        $operation = FileOperation::factory()->create([
            'user_id' => $file->user_id, 'file_id' => $file->id, 'operation' => 'download', 'status' => 'completed',
            'metadata' => ['downloaded_path' => 'telegram-download/pdf-'.$file->id, 'expires_at' => now()->addMinutes(15)->toIso8601String()],
        ]);

        return [$file, $operation, $pdf];
    }

    public function test_renderer_is_opt_in_owner_scoped_and_rejects_protected_or_unprepared_files(): void
    {
        Queue::fake();
        [$file, $operation] = $this->fixture();
        $url = '/files/'.$file->id.'/pdf-preview?mode=info&operation_id='.$operation->id;
        $this->getJson($url)->assertUnauthorized();
        $other = User::factory()->create();
        $this->actingAs($other)->withHeader('X-Roxifile-Offline-Scope', app(OfflineScope::class)->forUser($other)['account'])->getJson($url)->assertForbidden();
        $this->flushHeaders();
        $this->actingAs($file->user)->getJson($url)->assertForbidden();
        $scope = app(OfflineScope::class)->forUser($file->user)['account'];
        $this->withHeader('X-Roxifile-Offline-Scope', str_repeat('0', 64))->getJson($url)->assertConflict();
        $this->withHeader('X-Roxifile-Offline-Scope', $scope)->getJson($url)->assertServiceUnavailable();
        config(['document-preview.enabled' => true]);
        $this->getJson('/files/'.$file->id.'/pdf-preview?mode=page&operation_id='.$operation->id.'&page=101')->assertUnprocessable();
        $this->getJson('/files/'.$file->id.'/pdf-preview?mode=info&operation_id=999999')->assertConflict();
        $file->update(['encryption_header' => 'ciphertext']);
        $this->getJson($url)->assertUnprocessable();
        $file->update(['encryption_header' => null, 'size' => 16 * 1024 * 1024 + 1]);
        $this->getJson($url)->assertUnprocessable();
        $file->update(['size' => 100, 'mime_type' => 'text/html']);
        $this->getJson($url)->assertUnprocessable();
        $file->update(['mime_type' => 'application/pdf', 'checksum' => null]);
        $this->getJson($url)->assertUnprocessable();
        Queue::assertNothingPushed();
    }

    public function test_admission_lock_and_integrity_failure_never_invoke_renderer(): void
    {
        config(['document-preview.enabled' => true]);
        [$file, $operation] = $this->fixture();
        $this->mock(SandboxedPdfRenderer::class)->shouldNotReceive('info');
        $url = '/files/'.$file->id.'/pdf-preview?mode=info&operation_id='.$operation->id;
        $lock = Cache::lock('document-preview:renderer', 45);
        $this->assertTrue($lock->get());
        try {
            $this->actingAs($file->user)->withHeader('X-Roxifile-Offline-Scope', app(OfflineScope::class)->forUser($file->user)['account'])->getJson($url)->assertStatus(429);
        } finally {
            $lock->release();
        }
        Storage::disk('local')->put('telegram-download/pdf-'.$file->id, str_repeat('x', $file->size));
        $this->getJson($url)->assertConflict();
        $released = Cache::lock('document-preview:renderer', 45);
        $this->assertTrue($released->get());
        $released->release();
    }

    public function test_real_sandbox_can_render_pages_and_extract_text_when_explicitly_enabled(): void
    {
        if (! getenv('ROXI_TEST_PDF_SANDBOX')) {
            $this->markTestSkipped('Set ROXI_TEST_PDF_SANDBOX=1 on a host with Bubblewrap and Poppler.');
        }
        config(['document-preview.enabled' => true]);
        Queue::fake();
        [$file, $operation] = $this->fixture();
        $url = '/files/'.$file->id.'/pdf-preview?operation_id='.$operation->id.'&checksum='.$file->checksum;
        $this->actingAs($file->user)->withHeader('X-Roxifile-Offline-Scope', app(OfflineScope::class)->forUser($file->user)['account'])->getJson($url.'&mode=info')->assertOk()->assertExactJson(['pages' => 2, 'checksum' => $file->checksum]);
        $this->getJson('/files/'.$file->id.'/pdf-preview?operation_id='.$operation->id.'&mode=page&page=1&checksum='.str_repeat('f', 64))->assertConflict();
        $this->getJson('/files/'.$file->id.'/pdf-preview?operation_id='.$operation->id.'&mode=text')->assertUnprocessable();
        $page = $this->get($url.'&mode=page&page=1')->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('Cache-Control', 'no-store, private');
        $dimensions = getimagesizefromstring($page->getContent());
        $this->assertSame([1200, 1600], array_slice($dimensions, 0, 2));
        $thumbnail = $this->get($url.'&mode=thumbnail&page=2')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame([180, 135], array_slice(getimagesizefromstring($thumbnail->getContent()), 0, 2));
        $this->getJson($url.'&mode=text')->assertOk()->assertExactJson(['pages' => ['First page: research', 'Second page: notes']]);
        $this->getJson($url.'&mode=page&page=3')->assertUnprocessable();
        $this->travel(16)->minutes();
        $this->getJson($url.'&mode=info')->assertConflict();
        Queue::assertNothingPushed();
    }
}
