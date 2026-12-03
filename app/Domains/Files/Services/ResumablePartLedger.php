<?php

namespace App\Domains\Files\Services;

use App\Domains\Files\Actions\ManageResumableUpload;
use App\Domains\Files\Models\ResumableUpload;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Bounded out-of-order ledger. All operations run under the parent's existing
 * user/row authorization and exclusive window lease. A folded contiguous ACK
 * is represented by the existing durable cursor and digest list.
 */
final class ResumablePartLedger
{
    public function __construct(private readonly ManageResumableUpload $ingress) {}

    /** @return list<array{index:int,token:string,generation:int,file_id:int,dc:int,digest:string,method:string,args:array}> */
    public function prepare(ResumableUpload $upload, int $width, int $maxAttempts): array
    {
        $part = PipelinedUploadSpool::PART_BYTES;
        $cursor = $upload->telegram_acked_bytes;
        $source = $upload->telegram_source_digests ?? [];
        $legacy = $upload->telegram_pending_digest;
        if ($cursor % $part !== 0 || count($upload->telegram_part_digests ?? []) !== intdiv($cursor, $part)
            || $upload->telegram_file_id === null || $upload->telegram_dc === null || $upload->telegram_lease_expires_at === null) {
            throw new RuntimeException('Invalid parallel checkpoint.');
        }
        // Only a freshly fenced owner may discard rows from an older generation.
        DB::table('resumable_upload_parts')->where('upload_id', $upload->id)
            ->where('generation', '!=', $upload->telegram_generation)->delete();
        $requests = [];
        for ($offset = $cursor; $offset < $upload->length && $offset < $cursor + $width * $part; $offset += $part) {
            $length = min($part, $upload->length - $offset);
            if ($offset + $length > $upload->offset) {
                break;
            }
            $index = intdiv($offset, $part);
            $row = $this->row($upload, $index)->first();
            $bytes = $this->ingress->committedPart($upload, $offset, $length);
            $digest = hash('sha256', $bytes);
            if (($index === intdiv($cursor, $part) && $legacy !== null && ! hash_equals($legacy, $digest))
                || (isset($source[$index]) && ! hash_equals($source[$index], $digest))
                || $index > count($source)
                || ($row !== null && ((int) $row->length !== $length || ! hash_equals($row->digest, $digest)))) {
                throw new RuntimeException('Parallel source digest mismatch.');
            }
            $source[$index] = $digest;
            if ($row !== null && $row->acknowledged) {
                continue;
            }
            $attempts = (int) ($row->attempts ?? 0);
            if ($attempts >= $maxAttempts) {
                throw new RuntimeException('Telegram part attempt budget exhausted.');
            }
            $token = (string) Str::uuid();
            DB::table('resumable_upload_parts')->updateOrInsert(
                ['upload_id' => $upload->id, 'generation' => $upload->telegram_generation, 'part_index' => $index],
                ['digest' => $digest, 'length' => $length, 'attempts' => $attempts + 1,
                    'lease_token' => $token, 'lease_expires_at' => $upload->telegram_lease_expires_at, 'acknowledged' => false],
            );
            $args = ['file_id' => $upload->telegram_file_id, 'file_part' => $index, 'bytes' => $bytes];
            $big = $upload->length > 10 * 1024 * 1024;
            if ($big) {
                $args['file_total_parts'] = intdiv($upload->length - 1, $part) + 1;
            }
            $requests[] = ['index' => $index, 'token' => $token, 'generation' => $upload->telegram_generation,
                'file_id' => $upload->telegram_file_id, 'dc' => $upload->telegram_dc, 'digest' => $digest,
                'method' => $big ? 'upload.saveBigFilePart' : 'upload.saveFilePart', 'args' => $args];
        }
        if ($requests === []) {
            throw new RuntimeException('No committed parallel part available.');
        }
        $upload->forceFill(['telegram_window_mode' => true, 'telegram_pending_digest' => null,
            'telegram_source_digests' => $source])->save();

        return $requests;
    }

    /** Verify the exact leased part and fold only the consecutive ACK prefix. */
    public function acknowledge(ResumableUpload $upload, array $request): void
    {
        if ($upload->telegram_generation !== $request['generation'] || $upload->telegram_file_id !== $request['file_id']
            || $upload->telegram_dc !== $request['dc'] || ! $upload->telegram_window_mode) {
            throw new RuntimeException('Parallel generation changed.');
        }
        $index = $request['index'];
        $part = PipelinedUploadSpool::PART_BYTES;
        $row = $this->row($upload, $index)->where('lease_token', $request['token'])
            ->where('lease_expires_at', '>', now())->where('acknowledged', false)->first();
        if ($row === null || ! hash_equals($row->digest, $request['digest'])
            || ! hash_equals($row->digest, hash('sha256', $this->ingress->committedPart($upload, $index * $part, (int) $row->length)))) {
            throw new RuntimeException('Parallel ACK lease or source lost.');
        }
        $this->row($upload, $index)->update(['acknowledged' => true]);
        $cursor = $upload->telegram_acked_bytes;
        $digests = $upload->telegram_part_digests ?? [];
        $source = $upload->telegram_source_digests ?? [];
        while ($cursor < $upload->length) {
            $next = intdiv($cursor, $part);
            $acked = $this->row($upload, $next)->where('acknowledged', true)->first();
            if ($acked === null) {
                break;
            }
            $length = min($part, $upload->length - $cursor);
            if ((int) $acked->length !== $length || ! isset($source[$next]) || ! hash_equals($source[$next], $acked->digest)
                || count($digests) !== $next) {
                throw new RuntimeException('Invalid contiguous ACK checkpoint.');
            }
            $digests[] = $acked->digest;
            $cursor += $length;
            $this->row($upload, $next)->delete();
        }
        // Do not release the parent lease until all in-flight calls settle.
        $upload->forceFill(['telegram_acked_bytes' => $cursor, 'telegram_part_digests' => $digests,
            'telegram_state' => $cursor === $upload->length ? 'parts_ready' : 'forwarding'])->save();
    }

    private function row(ResumableUpload $upload, int $index): Builder
    {
        return DB::table('resumable_upload_parts')->where('upload_id', $upload->id)
            ->where('generation', $upload->telegram_generation)->where('part_index', $index);
    }
}
