<?php

declare(strict_types=1);

namespace Simp\Pindrop\Modules\sunnify_downloader\src\services;

use InvalidArgumentException;

/**
 * Confines download destinations to sites/default/files.
 *
 * yt_dlp_downloader accepts any local_path from the form; since this
 * plugin writes files from a remote source, destinations are restricted
 * to the public files tree. Paths are normalised textually (the target
 * may not exist yet, so realpath() is not usable).
 */
final class PathGuard
{
    public static function projectRoot(): string
    {
        // src/services -> src -> sunnify_downloader -> modules -> root
        return str_replace('\\', '/', dirname(__DIR__, 4));
    }

    public static function allowedBase(): string
    {
        return self::projectRoot() . '/sites/default/files';
    }

    /**
     * @return string absolute, normalised path inside the allowed base
     * @throws InvalidArgumentException
     */
    public static function resolve(string $path): string
    {
        $path = trim(str_replace('\\', '/', $path));
        if ($path === '' || str_contains($path, "\0")) {
            throw new InvalidArgumentException('Local path is empty.');
        }

        $isAbsolute = str_starts_with($path, '/') || (bool) preg_match('#^[A-Za-z]:/#', $path);
        $full = $isAbsolute ? $path : self::projectRoot() . '/' . $path;

        $parts = [];
        foreach (explode('/', $full) as $i => $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $segment;
        }

        $prefix = str_starts_with($full, '/') ? '/' : '';
        $normalised = $prefix . implode('/', $parts);

        $base = self::allowedBase();
        if ($normalised !== $base && !str_starts_with($normalised . '/', $base . '/')) {
            throw new InvalidArgumentException("Local path must be inside sites/default/files (got {$path}).");
        }

        return $normalised;
    }
}
