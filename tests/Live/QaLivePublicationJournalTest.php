<?php

namespace Tests\Live;

use App\Domains\Files\Models\ResumableUpload;
use RuntimeException;
use Tests\TestCase;

final class QaLivePublicationJournalTest extends TestCase
{
    private string $root;

    private string $state;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/qa-publication-'.bin2hex(random_bytes(8));
        $this->state = $this->root.'/.local/share/roxifile-sharing-qa';
        mkdir($this->state, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (new \FilesystemIterator($this->state) as $entry) {
            unlink($entry->getPathname());
        }
        rmdir($this->state);
        rmdir(dirname($this->state));
        rmdir(dirname($this->state, 2));
        rmdir($this->root);
        parent::tearDown();
    }

    private function reservation(): ResumableUpload
    {
        return (new ResumableUpload)->forceFill([
            'id' => '11111111-2222-4333-8444-555555555555',
            'filename' => 'opaque-'.str_repeat('a', 32),
            'length' => 1048689, 'checksum' => str_repeat('a', 64),
            'telegram_self_id' => 123456, 'telegram_chat_id' => 123456,
            'telegram_state' => 'reconciling', 'publication_started_at' => now(),
            'publication_random_id' => 98765, 'publication_document_id' => 741,
        ]);
    }

    private function args(ResumableUpload $row): array
    {
        return ['peer' => ['_' => 'inputPeerSelf'], 'random_id' => $row->publication_random_id,
            'media' => ['id' => ['id' => $row->publication_document_id]], 'message' => 'RoxiFile transfer: '.$row->id];
    }

    public function test_private_receipt_survives_reopen_and_preserves_exact_response_hint(): void
    {
        $row = $this->reservation();
        $journal = new QaLivePublicationJournal($this->state);
        $journal->prepare($row, $this->args($row));
        $this->assertSame(0600, fileperms($this->state.'/pending.json') & 0777);
        $this->assertNull($journal->load($row)['message_id']);
        $journal->capture($row, ['updates' => [
            ['_' => 'updateMessageID', 'random_id' => 999, 'id' => 98],
            ['_' => 'updateMessageID', 'random_id' => 98765, 'id' => 97],
        ]]);
        $reopened = new QaLivePublicationJournal($this->state);
        $this->assertSame(97, $reopened->load($row)['message_id']);
        $this->expectException(RuntimeException::class);
        $reopened->capture($row, ['_' => 'updateShortSentMessage', 'id' => 98]);
    }

    public function test_mismatched_destination_rejected_before_journal_creation(): void
    {
        $row = $this->reservation();
        $args = $this->args($row);
        $args['peer'] = ['_' => 'inputPeerUser', 'user_id' => 999];
        try {
            (new QaLivePublicationJournal($this->state))->prepare($row, $args);
            $this->fail('Foreign destination accepted.');
        } catch (RuntimeException) {
            $this->assertFileDoesNotExist($this->state.'/pending.json');
        }
    }

    public function test_unrelated_filename_is_rejected_before_journal_creation(): void
    {
        $row = $this->reservation();
        $row->filename = 'unrelated-document.bin';
        try {
            (new QaLivePublicationJournal($this->state))->prepare($row, $this->args($row));
            $this->fail('Unexpected filename accepted.');
        } catch (RuntimeException) {
            $this->assertFileDoesNotExist($this->state.'/pending.json');
        }
    }

    public function test_replacement_cannot_adopt_another_document_or_random_id(): void
    {
        $row = $this->reservation();
        $journal = new QaLivePublicationJournal($this->state);
        $journal->prepare($row, $this->args($row));
        $original = file_get_contents($this->state.'/pending.json');
        foreach (['publication_document_id', 'publication_random_id', 'telegram_chat_id'] as $field) {
            $foreign = clone $row;
            $foreign->forceFill([$field => 999]);
            try {
                $journal->load($foreign);
                $this->fail('Foreign journal adopted.');
            } catch (RuntimeException) {
                $this->assertSame($original, file_get_contents($this->state.'/pending.json'));
            }
        }
        $this->assertSame(741, $journal->load($row)['document_id']);
    }
}
