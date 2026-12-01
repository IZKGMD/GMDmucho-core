<?php

declare(strict_types=1);

namespace MuchoCore\Security;

final readonly class AbusePenaltyStore implements PenaltyStoreBackend
{
    private const AUTO_CLEANUP_INTERVAL = 128;
    private const DEFAULT_STALE_AFTER = 3600;
    private const DEFAULT_MAX_ENTRIES = 64;
    private const MAX_CLEANUP_SCAN = 512;

    private string $directory;

    public function __construct(?string $directory = null)
    {
        $this->directory = $directory !== null && trim($directory) !== ''
            ? $directory
            : dirname(__DIR__, 2) . '/storage/control/protect-penalties';
    }

    /** @return array{active:bool, remaining:int, strikes:int} */
    public function status(string $key): array
    {
        $this->maybeCleanup();

        $state = $this->readState($key);
        if ($state === null) {
            return ['active' => false, 'remaining' => 0, 'strikes' => 0];
        }

        $now = time();
        $expires = (int)($state['expires'] ?? 0);
        $strikes = max(0, (int)($state['strikes'] ?? 0));

        if ($expires <= $now) {
            return ['active' => false, 'remaining' => 0, 'strikes' => 0];
        }

        return ['active' => true, 'remaining' => $expires - $now, 'strikes' => $strikes];
    }

    /** @return array{seconds:int, strikes:int} */
    public function penalize(string $key, int $baseSeconds = 15, int $maxSeconds = 900, int $strikeWindowSeconds = 600): array
    {
        $failure = ['seconds'=>0,'strikes'=>0];
        if ($baseSeconds < 1 || $maxSeconds < $baseSeconds || $strikeWindowSeconds < 0) {
            return $failure;
        }
        $file = $this->filePath($key);
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $fp = $this->open($key);
            if ($fp === null) {
                return $failure;
            }
            try {
                if (!flock($fp, LOCK_EX)) {
                    return $failure;
                }
                if (!$this->isCurrentFile($fp, $file)) {
                    continue;
                }
                if (!rewind($fp)) {
                    return $failure;
                }
                $raw = stream_get_contents($fp);
                if ($raw === false) {
                    return $failure;
                }
                $state = $raw !== '' ? json_decode($raw, true) : null;
                if ($raw !== '' && !is_array($state)) {
                    return $failure;
                }
                $now = time();
                $last = is_array($state) ? (int)($state['last'] ?? 0) : 0;
                $oldStrikes = is_array($state) ? max(0, min(8, (int)($state['strikes'] ?? 0))) : 0;
                // Concurrent requests may have passed the initial status check.
                // Reuse an active penalty under the same exclusive lock.
                $expires = is_array($state) ? (int)($state['expires'] ?? 0) : 0;
                if ($expires > $now) {
                    return ['seconds'=>$expires - $now,'strikes'=>$oldStrikes];
                }
                $strikes = ($last > 0 && $now >= $last && ($now - $last) <= $strikeWindowSeconds)
                    ? min(8, $oldStrikes + 1) : 1;
                $seconds = min($maxSeconds, $baseSeconds * (2 ** min(7, $strikes - 1)));
                if ($seconds > PHP_INT_MAX - $now) {
                    return $failure;
                }
                $payload = json_encode(['expires'=>$now + $seconds,'last'=>$now,'strikes'=>$strikes]);
                if (!is_string($payload) || !rewind($fp) || !ftruncate($fp, 0)
                    || fwrite($fp, $payload) !== strlen($payload) || !fflush($fp)) {
                    return $failure;
                }
                return ['seconds'=>$seconds,'strikes'=>$strikes];
            } catch (\Throwable $error) {
                return $failure;
            } finally {
                @flock($fp, LOCK_UN);
                fclose($fp);
            }
        }
        return $failure;
    }

    /** Verify the locked handle is still the regular file at this path. */
    private function isCurrentFile($fp, string $path): bool
    {
        clearstatcache(true, $path);
        $opened = fstat($fp);
        $current = @lstat($path);
        return is_array($opened) && is_array($current)
            && ($current['mode'] & 0170000) === 0100000
            && (int)$opened['ino'] === (int)$current['ino']
            && (int)$opened['dev'] === (int)$current['dev'];
    }

    /**
     * Remove expired penalty files without scanning the whole directory.
     *
     * Penalties are short-lived by design (15 seconds to 15 minutes today),
     * so a one-hour stale threshold is safely beyond every active penalty.
     */
    public function cleanup(
        int $staleAfterSeconds = self::DEFAULT_STALE_AFTER,
        int $maxEntries = self::DEFAULT_MAX_ENTRIES
    ): int {
        if ($staleAfterSeconds < 1 || $maxEntries < 1 || !is_dir($this->directory)) {
            return 0;
        }

        $removed = 0;
        $cutoff = time() - $staleAfterSeconds;
        $scanned = 0;

        try {
            $iterator = new \FilesystemIterator(
                $this->directory,
                \FilesystemIterator::SKIP_DOTS
            );

            foreach ($iterator as $file) {
                if (++$scanned > self::MAX_CLEANUP_SCAN) {
                    break;
                }

                if (!$file->isFile() || $file->isLink() || $file->getExtension() !== 'json') {
                    continue;
                }

                if ($file->getMTime() >= $cutoff) {
                    continue;
                }

                $path = $file->getPathname();
                $fp = @fopen($path, 'r+');
                if ($fp === false) {
                    continue;
                }

                try {
                    // Never unlink a penalty while an active writer owns it.
                    if (!@flock($fp, LOCK_EX | LOCK_NB)) {
                        continue;
                    }

                    $stat = fstat($fp);
                    if (!is_array($stat) || (int)($stat['mtime'] ?? 0) >= $cutoff) {
                        continue;
                    }

                    rewind($fp);
                    $raw = stream_get_contents($fp);
                    $state = is_string($raw) ? json_decode($raw, true) : null;
                    if (is_array($state) && (int)($state['expires'] ?? 0) > time()) {
                        // An old mtime alone does not mean an active ban expired.
                        continue;
                    }

                    clearstatcache(true, $path);
                    $onDisk = @lstat($path);
                    if (!is_array($onDisk)
                        || (int)($onDisk['ino'] ?? -1) !== (int)($stat['ino'] ?? -2)
                        || (int)($onDisk['dev'] ?? -1) !== (int)($stat['dev'] ?? -2)) {
                        continue;
                    }

                    if (@unlink($path)) {
                        $removed++;
                        if ($removed >= $maxEntries) {
                            break;
                        }
                    }
                } finally {
                    @flock($fp, LOCK_UN);
                    fclose($fp);
                }
            }
        } catch (\Throwable) {
            return $removed;
        }

        return $removed;
    }

    private function maybeCleanup(): void
    {
        static $calls = 0;

        $calls++;

        if ($calls >= self::AUTO_CLEANUP_INTERVAL) {
            $calls = 0;
            $this->cleanup();
        }
    }

    private function open(string $key): mixed
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            return null;
        }

        $file = $this->filePath($key);
        clearstatcache(true, $file);
        $stat = @lstat($file);
        if (is_array($stat) && ($stat['mode'] & 0170000) !== 0100000) {
            return null;
        }
        $fp = @fopen($file, 'c+');
        return $fp === false ? null : $fp;
    }

    private function filePath(string $key): string
    {
        return $this->directory . '/' . hash('sha256', $key) . '.json';
    }

    private function readState(string $key): ?array
    {
        $file = $this->filePath($key);
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            clearstatcache(true, $file);
            if (is_link($file) || !is_file($file)) {
                return null;
            }
            $fp = @fopen($file, 'r');
            if ($fp === false) {
                return null;
            }
            try {
                if (!flock($fp, LOCK_SH)) {
                    return null;
                }
                if (!$this->isCurrentFile($fp, $file)) {
                    continue;
                }
                if (!rewind($fp)) {
                    return null;
                }
                $raw = stream_get_contents($fp);
                $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
                return is_array($state) ? $state : null;
            } catch (\Throwable $error) {
                return null;
            } finally {
                @flock($fp, LOCK_UN);
                fclose($fp);
            }
        }
        return null;
    }
}
