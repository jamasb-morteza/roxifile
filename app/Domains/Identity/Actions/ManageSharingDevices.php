<?php

namespace App\Domains\Identity\Actions;

use App\Domains\Files\Actions\RevokeEncryptedGrantsForDevice;
use App\Domains\Identity\Data\SharingDeviceEnrollmentData;
use App\Domains\Identity\Data\SharingDeviceProofData;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\OfflineScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSSLAsymmetricKey;

class ManageSharingDevices
{
    private const MAX_ACTIVE = 10;

    private const MAX_HISTORY = 100;

    public function __construct(private readonly OfflineScope $scopes, private readonly RevokeEncryptedGrantsForDevice $grants) {}

    public function scope(User $user): string
    {
        abort_if($user->deletion_requested_at !== null || ! $user->hasVerifiedEmail(), 403);

        return $this->scopes->forUser($user)['account'];
    }

    public function assertScope(User $user, string $expected): string
    {
        $scope = $this->scope($user);
        abort_unless(hash_equals($scope, $expected), 409, 'Sharing device account changed.');

        return $scope;
    }

    public function available(): bool
    {
        // PHP 8.5 added explicit OAEP digest selection. Never fall back to SHA-1.
        return PHP_VERSION_ID >= 80500 && function_exists('openssl_public_encrypt');
    }

    /** @return array<int, array<string, mixed>> */
    public function listing(User $user): array
    {
        $scope = $this->scope($user);

        return DB::table('sharing_devices')->where('user_id', $user->id)->orderByDesc('created_at')->orderBy('fingerprint')
            ->get(['fingerprint', 'name', 'scope', 'created_at', 'revoked_at'])
            ->map(fn ($device) => [
                'fingerprint' => $device->fingerprint,
                'name' => $device->name,
                'created_at' => Carbon::parse($device->created_at)->toIso8601String(),
                'revoked_at' => $device->revoked_at ? Carbon::parse($device->revoked_at)->toIso8601String() : null,
                'stale' => ! hash_equals($scope, $device->scope),
            ])->all();
    }

    private function publicKey(SharingDeviceEnrollmentData $data): OpenSSLAsymmetricKey
    {
        $der = base64_decode($data->publicKey, true);
        if ($der === false || base64_encode($der) !== $data->publicKey || ! hash_equals(hash('sha256', $der), $data->fingerprint)) {
            throw ValidationException::withMessages(['public_key' => 'Invalid sharing device public key.']);
        }
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split($data->publicKey, 64, "\n")."-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] !== 3072 || ($details['rsa']['e'] ?? null) !== "\x01\x00\x01" || preg_replace('/\s+/', '', $details['key']) !== preg_replace('/\s+/', '', $pem)) {
            throw ValidationException::withMessages(['public_key' => 'Invalid sharing device public key.']);
        }

        return $key;
    }

    private function lockUser(User $user, string $scope): User
    {
        $current = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
        $this->assertScope($current, $scope);

        return $current;
    }

    private function sessionBinding(User $user, string $sessionId): string
    {
        return hash_hmac('sha256', 'roxifile:sharing-device:session:1:'.$sessionId.':'.$user->getAuthPassword(), (string) config('app.key'));
    }

    private function hasCapacity(User $user): bool
    {
        $devices = DB::table('sharing_devices')->where('user_id', $user->id);

        return (clone $devices)->whereNull('revoked_at')->count() < self::MAX_ACTIVE && $devices->count() < self::MAX_HISTORY;
    }

    /** @return array{challenge_id: string, ciphertext: string} */
    public function begin(User $user, string $scope, string $sessionId, SharingDeviceEnrollmentData $data): array
    {
        abort_unless($this->available(), 503, 'Sharing device enrollment is unavailable.');
        $key = $this->publicKey($data);

        return DB::transaction(function () use ($user, $scope, $sessionId, $data, $key): array {
            $current = $this->lockUser($user, $scope);
            abort_unless($this->hasCapacity($current), 409, 'Sharing device limit reached.');
            abort_if(DB::table('sharing_devices')->where('fingerprint', $data->fingerprint)->exists(), 409, 'Sharing device key is already registered or revoked.');
            $challenges = DB::table('sharing_device_challenges')->where('user_id', $current->id);
            (clone $challenges)->where('expires_at', '<=', now())->delete();
            (clone $challenges)->where('fingerprint', $data->fingerprint)->delete();
            abort_if($challenges->count() >= self::MAX_ACTIVE, 409, 'Too many pending sharing devices.');
            $id = (string) Str::uuid();
            $secret = random_bytes(32);
            abort_unless(openssl_public_encrypt($secret, $ciphertext, $key, OPENSSL_PKCS1_OAEP_PADDING, 'sha256'), 503, 'Sharing device enrollment is unavailable.');
            $proof = hash_hmac('sha256', 'roxifile:device-enrollment:v1:'.$id.':'.$scope.':'.$data->fingerprint, $secret);
            DB::table('sharing_device_challenges')->insert([
                'id' => $id,
                'user_id' => $current->id,
                'scope' => $scope,
                'session_binding' => $this->sessionBinding($current, $sessionId),
                'fingerprint' => $data->fingerprint,
                'name' => $data->name,
                'public_key' => $data->publicKey,
                'proof_hash' => hash('sha256', $proof),
                'expires_at' => now()->addMinutes(5),
            ]);

            return ['challenge_id' => $id, 'ciphertext' => base64_encode($ciphertext)];
        });
    }

    public function finish(User $user, string $scope, string $sessionId, SharingDeviceProofData $data): void
    {
        $accepted = DB::transaction(function () use ($user, $scope, $sessionId, $data): bool {
            $current = $this->lockUser($user, $scope);
            $challenge = DB::table('sharing_device_challenges')->where('user_id', $current->id)->where('id', $data->challengeId)->lockForUpdate()->first();
            abort_unless($challenge && hash_equals($scope, $challenge->scope) && hash_equals($this->sessionBinding($current, $sessionId), $challenge->session_binding), 404);
            DB::table('sharing_device_challenges')->where('id', $challenge->id)->delete();
            if (now()->gte(Carbon::parse($challenge->expires_at)) || ! hash_equals($challenge->proof_hash, hash('sha256', $data->proof))) {
                return false;
            }
            if (! $this->hasCapacity($current)) {
                return false;
            }

            // Global fingerprint uniqueness prevents cross-account key reuse or reactivation.
            return DB::table('sharing_devices')->insertOrIgnore([
                'fingerprint' => $challenge->fingerprint,
                'user_id' => $current->id,
                'scope' => $scope,
                'name' => $challenge->name,
                'public_key' => $challenge->public_key,
                'created_at' => now(),
            ]) === 1;
        });
        abort_unless($accepted, 422, 'Sharing device proof is invalid or expired.');
    }

    public function revoke(User $user, string $scope, string $fingerprint): void
    {
        DB::transaction(function () use ($user, $scope, $fingerprint): void {
            $this->lockUser($user, $scope);
            $query = DB::table('sharing_devices')->where('user_id', $user->id)->where('fingerprint', $fingerprint);
            abort_unless((clone $query)->exists(), 404);
            $query->whereNull('revoked_at')->update(['revoked_at' => now()]);
            DB::table('sharing_contact_cards')->where('fingerprint', $fingerprint)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            DB::table('sharing_device_challenges')->where('user_id', $user->id)->where('fingerprint', $fingerprint)->delete();
            $this->grants->handle($user->id, $fingerprint);
        });
    }
}
