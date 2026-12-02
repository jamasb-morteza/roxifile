<?php

namespace App\Domains\Identity\Actions;

use App\Domains\Files\Actions\RevokeEncryptedGrantsForDevice;
use App\Domains\Identity\Data\SharingContactCardData;
use App\Domains\Identity\Data\SharingContactStatusData;
use App\Domains\Identity\Models\User;
use Illuminate\Support\Facades\DB;

class ManageSharingContacts
{
    private const MAX_CARDS_PER_DEVICE = 20;

    public function __construct(private readonly ManageSharingDevices $devices, private readonly RevokeEncryptedGrantsForDevice $grants) {}

    /** @return array<int, array<string, mixed>> */
    public function inventory(User $user): array
    {
        $devices = $this->devices->listing($user);
        $cards = DB::table('sharing_contact_cards as cards')
            ->join('sharing_devices as devices', 'cards.fingerprint', '=', 'devices.fingerprint')
            ->where('devices.user_id', $user->id)
            ->get(['cards.fingerprint', 'cards.digest', 'cards.revoked_at'])
            ->groupBy('fingerprint');

        return array_map(function (array $device) use ($cards): array {
            $history = $cards->get($device['fingerprint'], collect());

            return [
                ...$device,
                'contact_digest' => $history->whereNull('revoked_at')->first()?->digest,
                'retired_digests' => $history->whereNotNull('revoked_at')->pluck('digest')->values()->all(),
            ];
        }, $devices);
    }

    /** Opt in to status checks for one opaque card digest; no public keys are published. */
    public function change(User $user, string $scope, SharingContactCardData $data): void
    {
        DB::transaction(function () use ($user, $scope, $data): void {
            $owner = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $this->devices->assertScope($owner, $scope);
            $device = DB::table('sharing_devices')->where('user_id', $owner->id)->where('fingerprint', $data->fingerprint)->lockForUpdate()->first();
            abort_unless($device !== null, 404);
            abort_if($device->revoked_at !== null || ! hash_equals($scope, $device->scope), 409);
            $cards = DB::table('sharing_contact_cards')->where('fingerprint', $data->fingerprint);
            $current = (clone $cards)->whereNull('revoked_at')->value('digest');
            if ($current === $data->digest) {
                return;
            }
            abort_if($current !== $data->expected, 409, 'Contact card changed. Refresh and compare again.');
            if ($data->digest !== null) {
                abort_if($cards->count() >= self::MAX_CARDS_PER_DEVICE, 409, 'Contact card rotation limit reached. Register a replacement device.');
                abort_if(DB::table('sharing_contact_cards')->where('digest', $data->digest)->exists(), 409, 'Contact card cannot be reused.');
            }
            (clone $cards)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            if ($current !== null) {
                $this->grants->handle($owner->id, $data->fingerprint, $current);
            }
            if ($data->digest !== null) {
                // Roll back revocation if a concurrent cross-account duplicate wins.
                abort_unless(DB::table('sharing_contact_cards')->insertOrIgnore([
                    'digest' => $data->digest,
                    'fingerprint' => $data->fingerprint,
                    'created_at' => now(),
                ]) === 1, 409);
            }
        });
    }

    /** Internal only. Caller holds the account row lock in the same transaction. */
    public function activeDeviceKey(User $user, string $fingerprint, string $digest): string
    {
        $scope = $this->devices->scope($user);
        $key = DB::table('sharing_devices as devices')
            ->join('sharing_contact_cards as cards', 'cards.fingerprint', '=', 'devices.fingerprint')
            ->where('devices.user_id', $user->id)->where('devices.scope', $scope)
            ->where('devices.fingerprint', $fingerprint)->where('cards.digest', $digest)
            ->whereNull('devices.revoked_at')->whereNull('cards.revoked_at')
            ->value('devices.public_key');
        abort_unless(is_string($key), 404);

        return $key;
    }

    /** Exact-card status oracle; absence, replacement and revocation are indistinguishable. */
    public function active(SharingContactStatusData $data): bool
    {
        $row = DB::table('sharing_contact_cards as cards')
            ->join('sharing_devices as devices', 'cards.fingerprint', '=', 'devices.fingerprint')
            ->where('cards.digest', $data->digest)
            ->where('devices.fingerprint', $data->fingerprint)
            ->where('devices.user_id', $data->recipientId)
            ->whereNull('cards.revoked_at')->whereNull('devices.revoked_at')
            ->first(['devices.scope']);
        if (! $row) {
            return false;
        }
        $recipient = User::query()->whereKey($data->recipientId)->first();

        return $recipient !== null && $recipient->hasVerifiedEmail() && $recipient->deletion_requested_at === null
            && hash_equals($row->scope, $this->devices->scope($recipient));
    }
}
