<?php

namespace Tests\Live;

final class QaPipelineBenchmark
{
    /** Diagnostic estimate for one generation; never changes the transfer policy. */
    public static function generationBudget(int $length, int $acked, int $elapsedSeconds, int $maxAgeSeconds): array
    {
        if ($length <= 0 || $acked < 0 || $acked > $length || $elapsedSeconds < 0 || $maxAgeSeconds < 60 || $maxAgeSeconds > 3600) {
            throw new \InvalidArgumentException('Invalid generation budget.');
        }
        $remaining = $length - $acked;
        $secondsLeft = max(0, $maxAgeSeconds - $elapsedSeconds);
        $rate = $elapsedSeconds > 0 && $acked > 0 ? $acked / $elapsedSeconds : null;
        $projected = $remaining === 0 ? 0 : ($rate === null ? null : (int) ceil($remaining / $rate));

        return [
            'acknowledged_bytes' => $acked, 'remaining_bytes' => $remaining,
            'generation_age_seconds' => $elapsedSeconds, 'generation_seconds_left' => $secondsLeft,
            'required_bytes_per_second' => $remaining === 0 ? 0 : ($secondsLeft > 0 ? (int) ceil($remaining / $secondsLeft) : null),
            'observed_bytes_per_second' => $rate === null ? null : (int) round($rate),
            'projected_remaining_seconds' => $projected,
            'fits_estimate' => $remaining === 0 ? true : ($secondsLeft === 0 ? false : ($projected === null ? null : $projected <= $secondsLeft)),
        ];
    }

    /** Require the explicit TUS media endpoint; auth may remain on another DC. */
    public static function requireSelectedMediaDc(int $authorized, int $selected, int $expected = 2): void
    {
        if ($expected !== 2 || $authorized >= 0 || $authorized < -5 || $selected !== -$expected) {
            throw new \RuntimeException('QA media DC selection refused: file-part target must match the explicit QA DC.');
        }
    }

    /** A paired legacy/TUS run must use the same authorized media DC. */
    public static function requirePairedDc(int $authorized, int $selected, int $expected = 2): void
    {
        if (! in_array($expected, [2, 4], true) || $selected !== -$expected || $authorized !== -$expected) {
            throw new \RuntimeException('QA paired benchmark refused: authorized and selected media DC must match the explicit QA target.');
        }
    }

    /** Deterministic high-entropy bytes for paired isolated QA runs only. */
    public static function fixtureBytes(int $length, string $label): string
    {
        $seed = getenv('ROXI_QA_BENCHMARK_SEED');
        if ($seed === false || $seed === '') {
            return random_bytes($length);
        }
        if (! preg_match('/^[a-f0-9]{64}$/D', $seed) || $length < 0 || $length > 16 * 1024 * 1024
            || $label === '' || strlen($label) > 128) {
            throw new \InvalidArgumentException('Invalid deterministic QA fixture contract.');
        }
        $key = hex2bin($seed);
        $bytes = '';
        for ($counter = 0; strlen($bytes) < $length; $counter++) {
            $bytes .= hash_hmac('sha256', $label."\0".pack('N', $counter), $key, true);
        }

        return substr($bytes, 0, $length);
    }

    /** Linux process RSS, not total system or IPC daemon memory. */
    public static function rssBytes(): int
    {
        $status = file_get_contents('/proc/self/status');
        if ($status === false || ! preg_match('/^VmRSS:\s+(\d+) kB$/m', $status, $match)) {
            throw new \RuntimeException('Linux RSS measurement unavailable.');
        }

        return (int) $match[1] * 1024;
    }
}
