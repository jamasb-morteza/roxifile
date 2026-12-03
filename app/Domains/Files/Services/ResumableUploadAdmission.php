<?php

namespace App\Domains\Files\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Durable, global reservation gate. Never changes an existing upload or worker lease. */
final class ResumableUploadAdmission
{
    public function paused(): bool
    {
        $gate = DB::table('resumable_upload_capacity')->where('id', 1)->first(['admission_paused']);

        return $this->isPaused($gate);
    }

    public function assertOpen(object $lockedGate): void
    {
        abort_if($this->isPaused($lockedGate), 503, 'New resumable uploads are paused.', ['Roxi-Tus-Admission' => 'paused']);
    }

    private function isPaused(?object $gate): bool
    {
        if ($gate === null || ! isset($gate->admission_paused)) {
            throw new RuntimeException('Upload admission gate missing.');
        }

        return (bool) $gate->admission_paused;
    }

    /** Serialize the transition against create(), using its existing lock order. */
    public function setPaused(bool $paused): void
    {
        DB::transaction(function () use ($paused): void {
            $gate = DB::table('resumable_upload_capacity')->where('id', 1)->lockForUpdate()->first();
            if ($this->isPaused($gate) !== $paused) {
                DB::table('resumable_upload_capacity')->where('id', 1)->update(['admission_paused' => $paused]);
            }
        });
    }

    /** Point-in-time operational snapshot. Retained cleaned receipts are not pending work. */
    public function status(): array
    {
        return DB::transaction(function (): array {
            $gate = DB::table('resumable_upload_capacity')->where('id', 1)->lockForUpdate()->first();
            $paused = $this->isPaused($gate);
            $counts = DB::table('resumable_uploads')->selectRaw("
                COUNT(CASE WHEN state != 'cleaned' THEN 1 END) AS pending,
                COUNT(CASE WHEN state = 'receiving' THEN 1 END) AS receiving,
                COUNT(CASE WHEN state = 'received' AND telegram_state != 'published' THEN 1 END) AS forwarding,
                COUNT(CASE WHEN publication_started_at IS NOT NULL AND publication_file_id IS NULL THEN 1 END) AS uncertain,
                COUNT(CASE WHEN telegram_state = 'needs_review' THEN 1 END) AS needs_review,
                COUNT(CASE WHEN state = 'retiring' OR (state != 'cleaned' AND telegram_state = 'published') THEN 1 END) AS cleanup,
                COUNT(CASE WHEN telegram_lease_expires_at > ? THEN 1 END) AS active_leases,
                COUNT(CASE WHEN state = 'cleaned' THEN 1 END) AS receipts
            ", [now()])->first();
            $counts = array_map(fn ($value): int => (int) $value, (array) $counts);

            return ['admission_paused' => $paused,
                'drained' => $paused && $counts['pending'] === 0 && $counts['active_leases'] === 0 && $counts['uncertain'] === 0,
                ...$counts];
        });
    }
}
