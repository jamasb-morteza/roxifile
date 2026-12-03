<?php

namespace App\Domains\Files\Services;

use App\Domains\Files\Models\ResumableUpload;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read-only projection. No transport identifiers, lease tokens or digests leave this boundary. */
final class TusTransferPresentation
{
    public function select(Builder $query): Builder
    {
        $query->select([
            'id', 'filename', 'encryption_mode', 'length', 'offset', 'state', 'telegram_state',
            'telegram_acked_bytes', 'telegram_generation', 'expires_at', 'telegram_available_at',
            'telegram_dc', 'telegram_redirect_dc', 'telegram_error', 'telegram_lease_token', 'telegram_lease_expires_at',
            'publication_started_at', 'publication_random_id', 'publication_document_id',
            'publication_candidate_message_id', 'publication_mime', 'publication_file_id', 'publication_message_id',
        ]);

        // Support a rolling deploy before the parallel ledger migration. When
        // absent, do not report parallel measurements or invent zero counts.
        if (! Schema::hasTable('resumable_upload_parts')) {
            return $query;
        }

        // All scalar aggregates share the parent SELECT snapshot (including
        // generation and cursor), so a concurrently folded ACK is never counted twice.
        $parts = DB::table('resumable_upload_parts')
            ->whereColumn('upload_id', 'resumable_uploads.id')
            ->whereColumn('generation', 'resumable_uploads.telegram_generation')
            ->whereRaw('part_index * ? >= resumable_uploads.telegram_acked_bytes', [PipelinedUploadSpool::PART_BYTES]);

        return $query
            ->addSelect('telegram_window_mode')
            ->selectSub((clone $parts)->where('acknowledged', true)->selectRaw('coalesce(sum(length), 0)'), 'out_of_order_bytes')
            ->selectSub((clone $parts)->where('acknowledged', true)->selectRaw('count(*)'), 'out_of_order_parts')
            ->selectSub((clone $parts)->where('acknowledged', false)->where('lease_expires_at', '>', now())
                ->where('resumable_uploads.telegram_lease_expires_at', '>', now())
                ->where('resumable_uploads.telegram_state', 'forwarding')->selectRaw('count(*)'), 'leased_parts');
    }

    private static function displayDc(?int $dc): ?int
    {
        return $dc !== null && abs($dc) >= 1 && abs($dc) <= 5 ? abs($dc) : null;
    }

    /** @return array<string,mixed> */
    public function serialize(ResumableUpload $upload): array
    {
        $part = PipelinedUploadSpool::PART_BYTES;
        $cursor = $upload->telegram_acked_bytes;
        $published = $upload->hasConfirmedPublication();
        $open = in_array($upload->state, ['receiving', 'received'], true);
        $noPublication = $upload->publication_started_at === null;
        $retry = config('resumable-upload.forward_enabled') && $open && $upload->telegram_state === 'failed'
            && in_array($upload->telegram_error, ['timeout', 'network', 'attempts_exhausted'], true)
            && $noPublication && $upload->publication_document_id === null
            && $upload->publication_candidate_message_id === null && $upload->publication_mime === null
            && $upload->publication_file_id === null && $upload->publication_message_id === null
            && $upload->telegram_lease_token === null && $upload->telegram_lease_expires_at === null
            && $cursor < $upload->offset && $upload->expires_at->isFuture();

        $parallel = null;
        $totalAck = $cursor;
        if ($upload->hasAttribute('telegram_window_mode') && $upload->telegram_window_mode) {
            $extra = (int) $upload->out_of_order_bytes;
            $extraParts = (int) $upload->out_of_order_parts;
            $partCount = intdiv($upload->length - 1, $part) + 1;
            $contiguousParts = intdiv($cursor + $part - 1, $part);
            if ($extra >= 0 && $cursor + $extra <= $upload->offset
                && $extraParts >= 0 && $contiguousParts + $extraParts <= $partCount) {
                $totalAck += $extra;
                $parallel = [
                    'total_parts' => $partCount,
                    'acknowledged_parts' => $contiguousParts + $extraParts,
                    'leased_parts' => (int) $upload->leased_parts,
                    'configured_concurrency' => max(1, min(8, (int) config('resumable-upload.parallel_parts', 1))),
                ];
            }
        }

        return [
            'id' => $upload->id,
            'name' => $upload->encryption_mode === 'contents_and_metadata' ? null : $upload->filename,
            'encrypted' => $upload->encryption_mode !== 'none',
            'length' => $upload->length,
            'received' => $upload->offset,
            // Existing protocol field stays the contiguous durable cursor.
            'acknowledged' => $cursor,
            'total_acknowledged' => $totalAck,
            'parallel' => $parallel,
            'publication_confirmed' => $published,
            'state' => $upload->state,
            'telegram_state' => $upload->telegram_state,
            'generation' => $upload->telegram_generation,
            'media_dc' => self::displayDc($upload->telegram_dc),
            'redirect_dc' => self::displayDc($upload->telegram_redirect_dc),
            'expires_at' => $upload->expires_at->toIso8601String(),
            'retry_at' => $upload->telegram_available_at?->isFuture() ? $upload->telegram_available_at->toIso8601String() : null,
            // Snapshot hints; the mutation revalidates the locked row and spool.
            'actions' => [
                'retry' => (bool) $retry,
                'cancel' => $open && $noPublication && in_array($upload->telegram_state, ['waiting', 'forwarding', 'retrying', 'parts_ready', 'failed'], true),
                'clear' => $published && $upload->state === 'cleaned' && ! $upload->telegram_lease_expires_at?->isFuture(),
            ],
        ];
    }
}
