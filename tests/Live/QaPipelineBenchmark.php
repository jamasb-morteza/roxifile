<?php

namespace Tests\Live;

final class QaPipelineBenchmark
{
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
