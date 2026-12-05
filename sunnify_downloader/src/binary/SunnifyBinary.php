<?php

declare(strict_types=1);

namespace Simp\Pindrop\Modules\sunnify_downloader\src\binary;

use RuntimeException;

/**
 * Resolves, installs and verifies the Sunnify standalone CLI binary.
 *
 * Release v2.4.3 assets this plugin uses:
 *   Sunnify-Linux              (x86_64 only; ffmpeg + yt-dlp bundled inside)
 *   Sunnify-Windows-CLI.exe    (console-subsystem build, safe to pipe)
 *
 * There is no standalone macOS binary in that set (macOS ships as an .app
 * zip), so on macOS set SUNNIFY_BINARY to the executable inside the app
 * bundle. Binaries are ~200MB, so they are downloaded, not bundled.
 */
final class SunnifyBinary
{
    public const VERSION = '2.4.3';
    private const RELEASE_URL = 'https://github.com/sunnypatell/sunnify-spotify-downloader/releases/download/v';

    /** os family => release asset name */
    private const ASSETS = [
        'linux'   => 'Sunnify-Linux',
        'windows' => 'Sunnify-Windows-CLI.exe',
    ];

    public static function binDirectory(): string
    {
        // src/binary -> src -> plugin root
        return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'bin';
    }

    public static function currentOs(): string
    {
        return strtolower(PHP_OS_FAMILY);
    }

    public static function assetFor(string $os): string
    {
        if (!isset(self::ASSETS[$os])) {
            throw new RuntimeException(
                "No standalone Sunnify CLI asset is used for '{$os}'. "
                . 'Set SUNNIFY_BINARY to the path of a Sunnify executable instead.'
            );
        }
        return self::ASSETS[$os];
    }

    public static function downloadUrl(string $os): string
    {
        return self::RELEASE_URL . self::VERSION . '/' . self::assetFor($os);
    }

    public static function checksumsUrl(): string
    {
        return self::RELEASE_URL . self::VERSION . '/checksums.txt';
    }

    public static function path(?string $os = null): string
    {
        $os ??= self::currentOs();
        return self::binDirectory() . DIRECTORY_SEPARATOR . self::assetFor($os);
    }

    public static function isInstalled(?string $os = null): bool
    {
        try {
            $path = self::path($os);
        } catch (RuntimeException) {
            return false;
        }
        return is_file($path) && filesize($path) > 1_000_000;
    }

    /** Explicit override (system install, macOS app bundle, ARM build...). */
    public static function override(): ?string
    {
        $value = $_ENV['SUNNIFY_BINARY'] ?? getenv('SUNNIFY_BINARY');
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * Path to a usable binary.
     *
     * @throws RuntimeException if none is available for this host.
     */
    public static function resolve(): string
    {
        if (($override = self::override()) !== null) {
            return $override;
        }

        $os = self::currentOs();
        self::assertSupportedHost($os);

        $path = self::path($os);
        if (!self::isInstalled($os)) {
            throw new RuntimeException("Sunnify binary not installed. Run `sunnify:install` first (expected {$path}).");
        }

        if ($os !== 'windows' && !is_executable($path)) {
            @chmod($path, 0755);
        }

        return $path;
    }

    private static function assertSupportedHost(string $os): void
    {
        self::assetFor($os);
        if ($os === 'linux' && !in_array(php_uname('m'), ['x86_64', 'amd64'], true)) {
            throw new RuntimeException(
                'The Sunnify Linux binary is x86_64 only; this host is ' . php_uname('m') . '. '
                . 'Set SUNNIFY_BINARY to an executable built for this architecture.'
            );
        }
    }

    /**
     * Download the binary for $os (default: current OS) into bin/ and
     * verify its SHA256 against the release's own checksums.txt. The
     * download is streamed to a .part file and only renamed into place
     * once the hash matches, so a truncated or tampered file is never
     * accepted by isInstalled().
     *
     * @throws RuntimeException
     */
    public static function install(?string $os = null, bool $force = false): string
    {
        $os ??= self::currentOs();
        self::assertSupportedHost($os);
        $target = self::path($os);

        if (!$force && self::isInstalled($os)) {
            return $target;
        }

        $dir = self::binDirectory();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Could not create {$dir}");
        }

        $expected = self::expectedSha256(self::assetFor($os));

        $tmp = $target . '.part';
        self::streamTo(self::downloadUrl($os), $tmp);

        $actual = hash_file('sha256', $tmp);
        if (!is_string($actual) || !hash_equals($expected, $actual)) {
            @unlink($tmp);
            throw new RuntimeException(
                'SHA256 mismatch for ' . self::assetFor($os) . " (expected {$expected}, got " . ($actual ?: 'n/a') . '). File discarded.'
            );
        }

        if (!@rename($tmp, $target)) {
            @unlink($tmp);
            throw new RuntimeException("Could not move download into place at {$target}");
        }

        if ($os !== 'windows') {
            @chmod($target, 0755);
        }

        return $target;
    }

    private static function expectedSha256(string $asset): string
    {
        $ctx = stream_context_create(['http' => [
            'follow_location' => 1, 'max_redirects' => 5, 'timeout' => 30, 'user_agent' => 'pindrop-sunnify-installer',
        ]]);
        $body = @file_get_contents(self::checksumsUrl(), false, $ctx);
        if (!is_string($body) || $body === '') {
            throw new RuntimeException('Could not fetch ' . self::checksumsUrl() . ' — refusing to install an unverified binary.');
        }

        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            if (preg_match('/^([0-9a-f]{64})\s+\*?(\S+)$/i', trim($line), $m) && $m[2] === $asset) {
                return strtolower($m[1]);
            }
        }

        throw new RuntimeException("No checksum listed for {$asset} in checksums.txt.");
    }

    private static function streamTo(string $url, string $destination): void
    {
        $in = @fopen($url, 'rb', false, stream_context_create([
            'http' => ['follow_location' => 1, 'max_redirects' => 5, 'timeout' => 60, 'user_agent' => 'pindrop-sunnify-installer'],
        ]));
        if ($in === false) {
            throw new RuntimeException("Could not open {$url} (allow_url_fopen disabled or network blocked?).");
        }

        $out = @fopen($destination, 'wb');
        if ($out === false) {
            fclose($in);
            throw new RuntimeException("Could not write {$destination}");
        }

        $bytes = stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);

        if ($bytes === false || $bytes < 1_000_000) {
            @unlink($destination);
            throw new RuntimeException("Download of {$url} looks incomplete (" . (int) $bytes . ' bytes).');
        }
    }
}
