<?php

declare(strict_types=1);

namespace Simp\Pindrop\Modules\xvideos\src\Security;

/**
 * Small sliding-window rate limiter keyed by bucket + client key (usually an IP).
 *
 * State is one tiny file per key under a temp directory, guarded with flock(), so it works on a
 * single server with no extra services. The key is hashed, so no IP addresses are stored.
 * For several app servers behind a load balancer, put the limit at the proxy as well.
 */
final class FileRateLimiter
{
    private readonly string $dir;

    public function __construct(?string $dir = null)
    {
        $this->dir = rtrim($dir ?? (sys_get_temp_dir() . '/xvideos_portal_rl'), '/');
    }

    /**
     * Record an attempt and report whether it is allowed.
     *
     * @return bool true when under the limit (the attempt is counted), false when the limit is reached
     */
    public function hit(string $bucket, string $key, int $max, int $windowSeconds, ?int $now = null): bool
    {
        $now ??= time();

        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            return true; // Cannot store state: fail open rather than lock every visitor out.
        }

        $handle = @fopen($this->dir . '/' . hash('sha256', $bucket . '|' . $key) . '.json', 'c+');
        if ($handle === false) {
            return true;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                return true;
            }

            $decoded = json_decode((string) stream_get_contents($handle), true);
            $times = is_array($decoded) ? array_values(array_filter($decoded, 'is_int')) : [];
            $times = array_values(array_filter($times, static fn(int $t): bool => $t > $now - $windowSeconds));

            $allowed = count($times) < $max;
            if ($allowed) {
                $times[] = $now;
            }

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, json_encode($times));
            fflush($handle);
            flock($handle, LOCK_UN);

            return $allowed;
        } finally {
            fclose($handle);
            $this->maybeCollectGarbage($now);
        }
    }

    /** About 1% of calls remove files that have not been touched for a day. */
    private function maybeCollectGarbage(int $now): void
    {
        if (random_int(1, 100) !== 1) {
            return;
        }
        foreach (glob($this->dir . '/*.json') ?: [] as $file) {
            if (@filemtime($file) < $now - 86400) {
                @unlink($file);
            }
        }
    }
}
