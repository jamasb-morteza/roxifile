<?php

namespace App\Domains\Files\Actions;

use App\Domains\Files\Services\EncryptedGrantTransactions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class RevokeEncryptedGrantsForFiles
{
    public function __construct(private readonly EncryptedGrantTransactions $transactions) {}

    /** Caller holds the owner lock and transaction. Trashing permanently invalidates grants. */
    public function handle(int $owner, Builder $files): void
    {
        $grants = DB::table('encrypted_file_grants')->where('owner_id', $owner)
            ->whereIn('file_id', $files->select('id'))->whereNull('revoked_at');
        $this->transactions->retire($grants, $owner, 'source_deleted');
    }
}
