<?php

namespace App\Domains\Files\Services;

use App\Domains\Identity\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Internal row-locking primitives. Call only inside a domain transaction, after
 * the candidate boundary and the appropriate account/collection authorization.
 * This class does not deliver ciphertext, keys or establish authorization.
 */
class EncryptedGrantTransactions
{
    private function requireTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Encrypted grant locks require a transaction.');
        }
    }

    public function lockAccounts(int ...$ids): Collection
    {
        $this->requireTransaction();

        return User::query()->whereIn('id', array_unique($ids))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    public function consumeProof(string $grant, string $challengeId, string $operation, string $binding, string $proof): ?string
    {
        $this->requireTransaction();
        $challenge = DB::table('encrypted_grant_challenges')->where('grant_id', $grant)->where('id', $challengeId)
            ->where('operation', $operation)->lockForUpdate()->first();
        abort_unless($challenge && hash_equals($challenge->session_binding, $binding), 404);
        DB::table('encrypted_grant_challenges')->where('id', $challenge->id)->delete();

        return now()->lt(Carbon::parse($challenge->expires_at))
            && hash_equals($challenge->proof_hash, hash('sha256', $proof))
            ? $challenge->session_binding : null;
    }

    /** Atomic final quota guard in addition to the caller's locked authorization. */
    public function chargeDownload(string $grant, int $recipient): void
    {
        $this->requireTransaction();
        abort_unless(DB::table('encrypted_file_grants')->where('id', $grant)->where('recipient_id', $recipient)
            ->whereNull('revoked_at')->whereNotNull('presentation_manifest')->where('expires_at', '>', now())
            ->whereColumn('download_count', '<', 'download_limit')->increment('download_count') === 1, 404);
        $this->audit($grant, $recipient, 'download_started');
    }

    /** Retire an already authorized set of grants. Stable grant order across callers. */
    public function retire(array|Builder $selection, int $actor, string $event): void
    {
        $this->requireTransaction();
        if ($selection === []) {
            return;
        }
        $grants = is_array($selection) ? DB::table('encrypted_file_grants')->whereIn('id', $selection) : clone $selection;
        $grants->whereNull('revoked_at')
            ->select('id')->orderBy('id')->lockForUpdate()->chunkById(100, function ($rows) use ($actor, $event): void {
                $locked = $rows->pluck('id');
                DB::table('encrypted_file_grants')->whereIn('id', $locked)->update([
                    'revoked_at' => now(), 'signed_envelope' => '', 'presentation_manifest' => null, 'metadata_sidecar' => null,
                ]);
                DB::table('encrypted_grant_challenges')->whereIn('grant_id', $locked)->delete();
                DB::table('encrypted_grant_events')->insert($locked->map(fn ($id) => [
                    'grant_id' => $id, 'actor_id' => $actor, 'event' => $event, 'created_at' => now(),
                ])->all());
            });
    }

    private function audit(string $id, int $actor, string $event): void
    {
        DB::table('encrypted_grant_events')->insert(['grant_id' => $id, 'actor_id' => $actor, 'event' => $event, 'created_at' => now()]);
    }
}
