<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\ManageOfflineRecoveryAnchor;
use App\Domains\Identity\Services\OfflineScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OfflineRecoveryAnchorController
{
    public function __invoke(Request $request, string $manifest, OfflineScope $scope, ManageOfflineRecoveryAnchor $action): JsonResponse
    {
        $account = $request->user();
        $identity = $scope->forUser($account)['account'];
        abort_unless(hash_equals($identity, (string) $request->header('X-Roxifile-Offline-Scope')), 409);

        $result = $request->isMethod('GET')
            ? $action->read($account->id, $identity, $manifest)
            : $action->update($account->id, $identity, $manifest, ...$this->payload($request));

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    /** @return array{0: ?string, 1: string, 2: bool} */
    private function payload(Request $request): array
    {
        $data = $request->validate([
            'expected' => ['present', 'nullable', 'regex:/^[a-f0-9]{64}$/D'],
            'digest' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'revoke' => ['required', 'boolean'],
        ]);

        return [$data['expected'], $data['digest'], (bool) $data['revoke']];
    }
}
