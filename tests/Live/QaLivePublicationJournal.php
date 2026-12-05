<?php

namespace Tests\Live;

use App\Domains\Files\Models\ResumableUpload;
use RuntimeException;

/** Write-ahead cleanup receipt for the single disposable Saved Messages fixture. */
final class QaLivePublicationJournal
{
    private readonly string $path;

    public function __construct(private readonly string $state)
    {
        QaMtprotoSession::assertPrivateDirectory($state);
        $this->path = $state.'/pending.json';
    }

    public function prepare(ResumableUpload $row, array $args): void
    {
        if ($row->length !== 1048689 || $row->publication_random_id === null || $row->publication_document_id === null
            || $row->telegram_state !== 'reconciling' || $row->telegram_self_id !== $row->telegram_chat_id
            || $row->telegram_self_id <= 0 || $row->publication_started_at === null
            || $row->publication_random_id !== ($args['random_id'] ?? null)
            || $row->publication_document_id !== ($args['media']['id']['id'] ?? null)
            || ($args['peer']['_'] ?? null) !== 'inputPeerSelf'
            || ($args['message'] ?? null) !== 'RoxiFile transfer: '.$row->id
            || $row->filename !== 'opaque-'.str_repeat('a', 32)
            || ! preg_match('/^[a-f0-9]{64}$/D', $row->checksum)) {
            throw new RuntimeException('Unsafe live publication fixture.');
        }
        $record = ['personal_qa' => true, 'native_pipeline_qa' => true, 'account_id' => $row->telegram_self_id,
            'name' => $row->filename, 'size' => $row->length, 'sha256' => $row->checksum,
            'random_id' => $row->publication_random_id, 'document_id' => $row->publication_document_id,
            'message_id' => null, 'marker' => 'RoxiFile transfer: '.$row->id];
        $handle = fopen($this->path, 'xb');
        if ($handle === false) {
            throw new RuntimeException('QA pending publication already exists.');
        }
        try {
            chmod($this->path, 0600);
            self::write($handle, $record);
        } finally {
            fclose($handle);
        }
        $this->syncDirectory();
    }

    public function load(ResumableUpload $row): array
    {
        if (! is_file($this->path) || is_link($this->path) || fileowner($this->path) !== posix_geteuid()
            || (fileperms($this->path) & 0777) !== 0600) {
            throw new RuntimeException('Private publication journal required.');
        }
        $record = json_decode(file_get_contents($this->path), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($record) || ($record['personal_qa'] ?? false) !== true || ($record['native_pipeline_qa'] ?? false) !== true
            || $row->publication_started_at === null || $row->length !== 1048689
            || ($record['account_id'] ?? null) !== $row->telegram_self_id || $record['account_id'] !== $row->telegram_chat_id
            || ($record['random_id'] ?? null) !== $row->publication_random_id || ($record['document_id'] ?? null) !== $row->publication_document_id
            || $row->publication_random_id === null || $row->publication_document_id === null
            || ($record['marker'] ?? null) !== 'RoxiFile transfer: '.$row->id || ($record['name'] ?? null) !== $row->filename
            || ($record['sha256'] ?? null) !== $row->checksum || ($record['size'] ?? null) !== $row->length
            || ! array_key_exists('message_id', $record) || ($record['message_id'] !== null && (! is_int($record['message_id']) || $record['message_id'] <= 0))) {
            throw new RuntimeException('Publication journal does not match the isolated reservation.');
        }

        return $record;
    }

    public function capture(ResumableUpload $row, array $response): void
    {
        $record = $this->load($row);
        $ids = [];
        foreach ($response['updates'] ?? [] as $update) {
            if (($update['_'] ?? null) === 'updateMessageID' && ($update['random_id'] ?? null) === $record['random_id']) {
                $ids[] = $update['id'] ?? null;
            }
        }
        if (($response['_'] ?? null) === 'updateShortSentMessage') {
            $ids[] = $response['id'] ?? null;
        }
        if (count(array_unique($ids)) === 1 && is_int($ids[0]) && $ids[0] > 0) {
            if ($record['message_id'] !== null && $record['message_id'] !== $ids[0]) {
                throw new RuntimeException('Conflicting remote message hint.');
            }
            $record['message_id'] = $ids[0];
            $this->replace($record);
        }
    }

    /** Verify the actual server document and download only this exact fixture. */
    public function verifyReadback(QaMtprotoSession $qa, ResumableUpload $row, string $download): void
    {
        $record = $this->load($row);
        $api = $qa->personalApi();
        $id = $row->publication_message_id;
        if ($row->telegram_state !== 'published' || ! is_int($id) || $id <= 0
            || (int) $api->getSelf()['id'] !== $record['account_id']
            || ($record['message_id'] !== null && $record['message_id'] !== $id)) {
            throw new RuntimeException('Publication identity not confirmed.');
        }
        $record['message_id'] = $id;
        $this->replace($record);
        $messages = $api->messages->getMessages(id: [$id], floodWaitLimit: 5)['messages'] ?? [];
        $message = $messages[0] ?? [];
        $peer = $message['peer_id'] ?? null;
        $peer = is_array($peer) ? ($peer['user_id'] ?? null) : $peer;
        $document = $message['media']['document'] ?? [];
        $names = array_values(array_filter($document['attributes'] ?? [], fn (array $attr): bool => ($attr['_'] ?? '') === 'documentAttributeFilename'));
        if (count($messages) !== 1 || ($message['_'] ?? null) !== 'message' || ($message['id'] ?? null) !== $id
            || $peer !== $record['account_id'] || ($message['message'] ?? null) !== $record['marker']
            || ($document['id'] ?? null) !== $record['document_id'] || ($document['size'] ?? null) !== $record['size']
            || ($document['mime_type'] ?? null) !== 'application/octet-stream'
            || count($names) !== 1 || ($names[0]['file_name'] ?? null) !== $record['name']) {
            throw new RuntimeException('Remote publication did not match cleanup journal.');
        }
        $history = $api->messages->getHistory(peer: ['_' => 'inputPeerSelf'], limit: 100, floodWaitLimit: 5);
        if (count(array_filter($history['messages'] ?? [], fn ($m) => ($m['message'] ?? null) === $record['marker'])) !== 1) {
            throw new RuntimeException('Expected one exact publication in recent Saved Messages.');
        }
        $qa->download($message['media'], $download);
        if (! hash_equals($record['sha256'], hash_file('sha256', $download))) {
            throw new RuntimeException('Downloaded publication checksum mismatch.');
        }
    }

    /** Verify again before removing only the exact disposable fixture. */
    public function verifyAndDelete(QaMtprotoSession $qa, ResumableUpload $row, string $download): void
    {
        $this->verifyReadback($qa, $row, $download);
        $api = $qa->personalApi();
        $record = $this->load($row);
        $id = $record['message_id'];
        $api->messages->deleteMessages(id: [$id], revoke: false, floodWaitLimit: 5);
        for ($i = 0; $i < 5; $i++) {
            $messages = $api->messages->getMessages(id: [$id], floodWaitLimit: 5)['messages'] ?? [];
            $message = $messages[0] ?? [];
            $peer = $message['peer_id'] ?? null;
            $peer = is_array($peer) ? ($peer['user_id'] ?? null) : $peer;
            $deleted = ($message['_'] ?? null) === 'messageEmpty'
                || (($message['_'] ?? null) === 'messageService' && $peer === $record['account_id']
                    && ($message['action']['_'] ?? null) === 'messageActionHistoryClear'
                    && empty($message['media']) && empty($message['message']));
            if (count($messages) === 1 && ($message['id'] ?? null) === $id && $deleted) {
                if (! unlink($this->path)) {
                    throw new RuntimeException('Could not retire cleanup journal.');
                }
                $this->syncDirectory();

                return;
            }
            \Amp\delay(1);
        }
        throw new RuntimeException('Remote deletion not confirmed; journal retained.');
    }

    private function replace(array $record): void
    {
        $temporary = tempnam($this->state, 'publication-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot write QA journal.');
        }
        try {
            chmod($temporary, 0600);
            $handle = fopen($temporary, 'wb');
            try {
                self::write($handle, $record);
            } finally {
                fclose($handle);
            }
            if (! rename($temporary, $this->path)) {
                throw new RuntimeException('Cannot replace QA journal.');
            }
            $this->syncDirectory();
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private static function write($handle, array $record): void
    {
        $json = json_encode($record, JSON_THROW_ON_ERROR);
        if (fwrite($handle, $json) !== strlen($json) || ! fflush($handle) || ! fsync($handle)) {
            throw new RuntimeException('QA journal sync failed.');
        }
    }

    private function syncDirectory(): void
    {
        $directory = fopen($this->state, 'r');
        try {
            if (! fsync($directory)) {
                throw new RuntimeException('QA journal directory sync failed.');
            }
        } finally {
            fclose($directory);
        }
    }
}
