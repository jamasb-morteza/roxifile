<?php

namespace App\Domains\Files\Services;

use Illuminate\Validation\ValidationException;
use OpenSSLAsymmetricKey;

/** Strict parser for the existing experimental B2 profile. Not a general JOSE implementation. */
class EncryptedGrantEnvelope
{
    private function fail(): never
    {
        throw ValidationException::withMessages(['signed_envelope' => 'Invalid encrypted grant envelope or contact card.']);
    }

    private function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function decode(mixed $value, int $max): string
    {
        if (! is_string($value) || strlen($value) > $max || ! preg_match('/^[A-Za-z0-9_-]+$/D', $value)) {
            $this->fail();
        }
        $bytes = base64_decode(strtr($value, '-_', '+/'), true);
        if ($bytes === false || $this->encode($bytes) !== $value) {
            $this->fail();
        }

        return $bytes;
    }

    private function parse(string $jws, string $type): array
    {
        $parts = explode('.', $jws);
        if (strlen($jws) > 8192 || count($parts) !== 3
            || $parts[0] !== $this->encode(json_encode(['alg' => 'ES256', 'typ' => $type], JSON_UNESCAPED_SLASHES))) {
            $this->fail();
        }
        $bytes = $this->decode($parts[1], 7000);
        $payload = json_decode($bytes, true);
        if (! is_array($payload) || ! array_is_list($payload)
            || json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !== $bytes) {
            $this->fail();
        }
        $signature = $this->decode($parts[2], 86);
        if (strlen($signature) !== 64) {
            $this->fail();
        }

        return [$payload, hash('sha256', $bytes), $parts[0].'.'.$parts[1], $signature];
    }

    /** ES256 uses fixed-width R||S; OpenSSL verifies the equivalent ASN.1 DER signature. */
    private function verify(array $parsed, OpenSSLAsymmetricKey $key): void
    {
        $integer = static function (string $bytes): string {
            $bytes = ltrim($bytes, "\0");
            if ($bytes === '' || ord($bytes[0]) >= 128) {
                $bytes = "\0".$bytes;
            }

            return "\x02".chr(strlen($bytes)).$bytes;
        };
        $rs = $integer(substr($parsed[3], 0, 32)).$integer(substr($parsed[3], 32));
        if (openssl_verify($parsed[2], "\x30".chr(strlen($rs)).$rs, $key, OPENSSL_ALGO_SHA256) !== 1) {
            $this->fail();
        }
    }

    public function card(string $jws, string $expectedDigest, string $instance, int $userId): array
    {
        $parsed = $this->parse($jws, 'roxifile-contact-card+jws');
        $p = $parsed[0];
        if (count($p) !== 7 || ! hash_equals($expectedDigest, $parsed[1])
            || $p[0] !== 'roxifile:contact-card:experimental:1' || $p[1] !== $instance || $p[2] !== $userId
            || ! is_string($p[3]) || ! preg_match('/^[a-f0-9]{64}$/D', $p[3])
            || strlen($this->decode($p[6], 43)) !== 32) {
            $this->fail();
        }
        $rsa = $this->decode($p[4], 1024);
        $ec = $this->decode($p[5], 256);
        if (! hash_equals($p[3], hash('sha256', $rsa))) {
            $this->fail();
        }
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($ec), 64, "\n")."-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_EC
            || ($details['ec']['curve_name'] ?? null) !== 'prime256v1'
            || preg_replace('/\s+/', '', $details['key']) !== preg_replace('/\s+/', '', $pem)) {
            $this->fail();
        }
        $this->verify($parsed, $key);

        return ['fingerprint' => $p[3], 'public_key' => base64_encode($rsa), 'signing_key' => $key, 'digest' => $parsed[1]];
    }

    public function assertDistribution(string $jws, array $expected, OpenSSLAsymmetricKey $key): void
    {
        $parsed = $this->parse($jws, 'roxifile-file-key+jws');
        $p = $parsed[0];
        if (count($p) !== 14 || array_slice($p, 0, 13) !== $expected
            || ! is_string($p[13]) || ! preg_match('/^[A-Za-z0-9+\/]{512}$/D', $p[13])
            || strlen(base64_decode($p[13], true)) !== 384) {
            $this->fail();
        }
        $this->verify($parsed, $key);
    }

    /** Canonical manifest binds content bytes, policy, and the exact optional metadata sidecar. */
    public function assertPresentation(string $manifest, array $distribution, string $envelope, int $size, string $checksum, string $expires, int $limit, ?array $sidecar, OpenSSLAsymmetricKey $key, ?array $context = null): void
    {
        $sidecarCommitment = null;
        if ($sidecar !== null) {
            $bytes = base64_decode($sidecar['ciphertext'], true);
            $header = base64_decode($sidecar['header'], true);
            if ($bytes === false || $header === false || base64_encode($bytes) !== $sidecar['ciphertext']
                || base64_encode($header) !== $sidecar['header'] || strlen($header) !== 64
                || substr($header, 0, 8) !== 'ROXIF001' || substr($bytes, 0, 64) !== $header
                || $sidecar['header'] === $distribution[8]) {
                $this->fail();
            }
            $fields = unpack('Jsize/Jconnection/Nchunk/Nreserved', substr($header, 40));
            if (! $fields || $fields['size'] < 1 || $fields['size'] > 16384
                || $fields['connection'] !== $distribution[4] || $fields['chunk'] !== 1048576
                || $fields['reserved'] !== 0 || strlen($bytes) !== 80 + $fields['size']) {
                $this->fail();
            }
            $sidecarScope = $distribution;
            $sidecarScope[8] = $sidecar['header'];
            $this->assertDistribution($sidecar['signed_envelope'], $sidecarScope, $key);
            $sidecarCommitment = [$sidecar['header'], hash('sha256', $bytes), hash('sha256', $sidecar['signed_envelope'])];
        }
        $expected = [
            'roxifile:grant-presentation:experimental:1',
            ...array_slice($distribution, 1, 10),
            $size, $checksum, $expires, $limit, hash('sha256', $envelope), $sidecarCommitment,
        ];
        if ($context !== null) {
            $expected[0] = 'roxifile:grant-presentation:experimental:2';
            $expected[] = $context;
        }
        $parsed = $this->parse($manifest, 'roxifile-grant-presentation+jws');
        if ($parsed[0] !== $expected) {
            $this->fail();
        }
        $this->verify($parsed, $key);
    }
}
