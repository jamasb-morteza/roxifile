<?php

namespace App\Domains\Telegram\Runtime;

use Amp\Http\Server\Response;
use Closure;
use InvalidArgumentException;

/** Process-local HTTP transfer admission; distinct from durable TUS part leases. */
final class BridgeTransferAdmission
{
    public const DOWNLOAD = 'download';

    public const UPLOAD = 'upload';

    public const MUSIC = 'music';

    private const LIMITS = [self::DOWNLOAD => 4, self::UPLOAD => 2, self::MUSIC => 2];

    private const TOTAL = 6;

    private const PER_OWNER = 2;

    /** @var array<string, array<int, int>> */
    private array $active = [];

    /** @return Closure(): void|int An idempotent release or HTTP rejection status. */
    public function acquire(string $kind, int $owner): Closure|int
    {
        if (! isset(self::LIMITS[$kind]) || $owner < 1) {
            throw new InvalidArgumentException('Invalid bridge transfer admission.');
        }
        if (($this->active[$kind][$owner] ?? 0) >= self::PER_OWNER) {
            return 429;
        }
        $used = array_map('array_sum', $this->active);
        $total = array_sum($used);
        if (($used[$kind] ?? 0) >= self::LIMITS[$kind] || $total >= self::TOTAL) {
            return 503;
        }
        // Keep one slot available for playback and one for uploading. Idle
        // headroom cannot be consumed by downloads or the other class.
        foreach ([self::MUSIC, self::UPLOAD] as $reserved) {
            if ($kind !== $reserved && $total - ($used[$reserved] ?? 0) >= self::TOTAL - 1) {
                return 503;
            }
        }
        $this->active[$kind][$owner] = ($this->active[$kind][$owner] ?? 0) + 1;
        $released = false;

        return function () use ($kind, $owner, &$released): void {
            if ($released) {
                return;
            }
            $released = true;
            if (--$this->active[$kind][$owner] === 0) {
                unset($this->active[$kind][$owner]);
            }
        };
    }

    public static function rejected(int $status): Response
    {
        return new Response($status, ['Retry-After' => '5', 'Cache-Control' => 'no-store']);
    }
}
