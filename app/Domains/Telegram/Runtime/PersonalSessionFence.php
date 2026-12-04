<?php

namespace App\Domains\Telegram\Runtime;

use RuntimeException;
use Throwable;

/**
 * Same-host, non-expiring ownership plus a durable write-ahead activity marker.
 * Never infer daemon quiescence from a dead application PID or an expired Redis lease.
 */
final class PersonalSessionFence
{
    /** @var resource|null */
    private $owner = null;

    /** @var array<string, self> Keep acquired ownership until process exit, even if a container binding is replaced. */
    private static array $owners = [];

    public function __construct(private readonly string $session) {}

    /** Once adopted, keep fencing even when automatic restart is disabled. */
    public static function exists(string $session): bool
    {
        foreach (['.roxi-owner.lock', '.roxi-activity'] as $suffix) {
            clearstatcache(true, $session.$suffix);
            if (file_exists($session.$suffix) || is_link($session.$suffix)) {
                return true;
            }
        }

        return false;
    }

    public function isOwned(): bool
    {
        return is_resource($this->owner);
    }

    public function begin(): void
    {
        if ($this->owner === null) {
            $this->acquire();
        }
        $this->writeMarker("active\n");
    }

    public function finish(bool $uncertain): void
    {
        if (! $uncertain) {
            $this->writeMarker("clean\n");
        }
    }

    /**
     * Only an explicitly dirty, previously adopted session may be recovered.
     * Hold the non-expiring owner lock throughout the callback and vendor-lock
     * verification. A legacy daemon without a marker is never stopped.
     */
    public function recoverDirty(callable $recover): bool
    {
        if ($this->owner !== null) {
            return false;
        }

        return $this->acquire($recover);
    }

    private function acquire(?callable $recover = null): bool
    {
        if (isset(self::$owners[$this->session])) {
            throw new PersonalSessionBusy;
        }
        $parent = dirname($this->session);
        clearstatcache(true);
        if (! preg_match('/^[a-f0-9]{64}$/D', basename($this->session))
            || realpath($parent) !== $parent || ! is_dir($parent)
            || fileowner($parent) !== posix_geteuid() || (fileperms($parent) & 0777) !== 0700) {
            throw new RuntimeException('Unsafe personal session fence directory.');
        }
        $path = $this->session.'.roxi-owner.lock';
        $lock = $this->openPrivateLock($path);
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new PersonalSessionBusy;
            }
            $marker = $this->session.'.roxi-activity';
            clearstatcache(true, $marker);
            $state = null;
            if (file_exists($marker) || is_link($marker)) {
                $this->assertPrivate($marker);
                $state = file_get_contents($marker, false, null, 0, 16);
                if (! in_array($state, ["active\n", "clean\n"], true)) {
                    throw new RuntimeException('Invalid personal session activity marker.');
                }
            }
            // First adoption of an existing daemon is also unproven. A
            // previously clean, cooperating owner is the only fast handoff.
            $recovered = false;
            if ($state !== "clean\n" && ! self::daemonStopped($this->session)) {
                if ($state !== "active\n" || $recover === null) {
                    throw new PersonalSessionBusy;
                }
                // Reserve in-process ownership before the asynchronous
                // shutdown so another fiber cannot enter during recovery.
                self::$owners[$this->session] = $this;
                try {
                    $recover();
                    if (! self::daemonStopped($this->session)) {
                        throw new PersonalSessionBusy;
                    }
                    $recovered = true;
                } finally {
                    unset(self::$owners[$this->session]);
                }
            }
            $this->owner = $lock;
            self::$owners[$this->session] = $this;

            return $recovered;
        } catch (Throwable $error) {
            fclose($lock);
            throw $error;
        }
    }

    /** @return resource */
    private function openPrivateLock(string $path)
    {
        clearstatcache(true, $path);
        if (! file_exists($path) && ! is_link($path)) {
            $oldMask = umask(0077);
            try {
                // Close on exec: do not hand the ownership FD to Madeline's daemon.
                $created = @fopen($path, 'x+e');
            } finally {
                umask($oldMask);
            }
            if (is_resource($created)) {
                fclose($created);
            }
        }
        $before = $this->assertPrivate($path);
        $lock = @fopen($path, 'r+e');
        if (! is_resource($lock)) {
            throw new RuntimeException('Cannot open personal session fence lock.');
        }
        $opened = fstat($lock);
        if ($opened === false || $opened['ino'] !== $before['ino'] || $opened['dev'] !== $before['dev']) {
            fclose($lock);
            throw new RuntimeException('Personal session fence lock changed.');
        }

        return $lock;
    }

    /**
     * MadelineProto 8.7 holds SessionPaths::getLockPath() for its full
     * session instance. A nonblocking exclusive probe proves that no old
     * full instance currently owns it; it does not stop or signal anything.
     */
    public static function daemonStopped(string $session): bool
    {
        clearstatcache(true);
        $parent = dirname($session);
        if (realpath($parent) !== $parent || ! is_dir($parent) || fileowner($parent) !== posix_geteuid()
            || (fileperms($parent) & 0777) !== 0700) {
            throw new RuntimeException('Unsafe personal daemon lock parent.');
        }
        if (! file_exists($session) && ! is_link($session)) {
            // Refuse the vendor's older flat session format as well.
            return ! file_exists($session.'.lock') && ! is_link($session.'.lock')
                && ! file_exists($session.'.safe.php') && ! is_link($session.'.safe.php');
        }
        if (! is_dir($session) || is_link($session)
            || realpath($session) !== $session
            || fileowner($session) !== posix_geteuid() || (fileperms($session) & 0022) !== 0) {
            throw new RuntimeException('Unsafe personal daemon session directory.');
        }
        $path = $session.'/lock';
        $before = @lstat($path);
        if ($before === false) {
            // An existing session without its vendor lock is not evidence
            // of a stopped daemon. Require operator investigation.
            return false;
        }
        if (($before['mode'] & 0170000) !== 0100000 || $before['uid'] !== posix_geteuid() || $before['nlink'] !== 1) {
            throw new RuntimeException('Unsafe personal daemon lock.');
        }
        $lock = @fopen($path, 'r+e');
        if (! is_resource($lock)) {
            return false;
        }
        try {
            $opened = fstat($lock);

            return $opened !== false && $opened['ino'] === $before['ino'] && $opened['dev'] === $before['dev']
                && flock($lock, LOCK_EX | LOCK_NB);
        } finally {
            fclose($lock);
        }
    }

    /** @return array<string|int, int> */
    private function assertPrivate(string $path): array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || ($stat['mode'] & 0777) !== 0600
            || $stat['uid'] !== posix_geteuid() || $stat['nlink'] !== 1) {
            throw new RuntimeException('Unsafe personal session fence file.');
        }

        return $stat;
    }

    private function writeMarker(string $state): void
    {
        if (! is_resource($this->owner)) {
            throw new RuntimeException('Personal session fence is not owned.');
        }
        $path = $this->session.'.roxi-activity';
        clearstatcache(true, $path);
        if (file_exists($path) || is_link($path)) {
            $this->assertPrivate($path);
        }
        $temporary = $path.'.'.bin2hex(random_bytes(12));
        $oldMask = umask(0077);
        try {
            $handle = fopen($temporary, 'x+e');
        } finally {
            umask($oldMask);
        }
        if (! is_resource($handle)) {
            throw new RuntimeException('Cannot create personal session activity marker.');
        }
        try {
            if (fwrite($handle, $state) !== strlen($state) || ! fflush($handle) || ! fsync($handle)) {
                throw new RuntimeException('Cannot persist personal session activity marker.');
            }
            if (! rename($temporary, $path)) {
                throw new RuntimeException('Cannot commit personal session activity marker.');
            }
            $directory = fopen(dirname($path), 'r');
            if ($directory === false) {
                throw new RuntimeException('Cannot open personal session fence directory.');
            }
            try {
                if (! fsync($directory)) {
                    throw new RuntimeException('Cannot sync personal session fence directory.');
                }
            } finally {
                fclose($directory);
            }
        } finally {
            fclose($handle);
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
