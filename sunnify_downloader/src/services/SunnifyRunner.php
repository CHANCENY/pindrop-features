<?php

declare(strict_types=1);

namespace Simp\Pindrop\Modules\sunnify_downloader\src\services;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Simp\Pindrop\Modules\sunnify_downloader\src\binary\SunnifyBinary;
use Throwable;

/**
 * Runs `sunnify download --json` for one queued link and hands the result
 * to the music_cron inbox.
 *
 * Why staging: Sunnify writes a resume manifest and a lock file next to the
 * audio, and creates the album/playlist subfolder as it goes. Downloading
 * straight into music_cron's untrace/ would expose half-finished albums to
 * the importer and leave dotfiles that stop it removing the folder. So each
 * link downloads into var/sunnify_staging/link-<id>/ (re-used across retries
 * so Sunnify's resume skips tracks already fetched) and only finished
 * folders are moved into the real destination, minus the dotfiles.
 *
 * Success is read from Sunnify's NDJSON stream (run_summary / error events)
 * and its documented exit codes (0 ok, 1 partial, 2 usage, 3 fatal), not
 * guessed from "the process ran".
 *
 * Optional environment settings:
 *   SUNNIFY_BINARY, SUNNIFY_FORMAT (mp3|m4a|opus|flac|wav, default mp3),
 *   SUNNIFY_QUALITY (128|192|256|320), SUNNIFY_SAMPLE_RATE (auto|44100|48000),
 *   SUNNIFY_LOOSE_MATCH (1/true), SUNNIFY_TIMEOUT (seconds, default 10800)
 */
class SunnifyRunner
{
    private const AUDIO_EXTENSIONS = ['mp3', 'm4a', 'opus', 'flac', 'wav', 'ogg', 'aac'];
    private const FORMATS = ['mp3', 'm4a', 'opus', 'flac', 'wav'];
    private const QUALITIES = ['128', '192', '256', '320'];
    private const SAMPLE_RATES = ['auto', '44100', '48000'];

    /** Error codes retrying cannot fix. */
    private const FATAL_CODES = ['invalid_url', 'conflicting_flags', 'out_dir_unusable', 'ffmpeg_missing'];

    private const MAX_LOG_LINES = 400;

    // ------------------------------------------------------------------
    // Paths
    // ------------------------------------------------------------------

    public static function stagingDir(array $link): string
    {
        $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($link['id'] ?? 'x')) ?: 'x';
        return PathGuard::projectRoot() . '/var/sunnify_staging/link-' . $id;
    }

    /** Sunnify's config, logs and PyInstaller temp live here, outside the web root. */
    public static function homeDir(): string
    {
        $home = PathGuard::projectRoot() . '/var/sunnify_home';
        if (!is_dir($home)) {
            @mkdir($home, 0775, true);
        }
        return is_dir($home) ? $home : sys_get_temp_dir();
    }

    // ------------------------------------------------------------------
    // Download
    // ------------------------------------------------------------------

    /**
     * @param array $link a sunnify_links row
     * @param callable(string $message, string $type): void $log
     * @return array{outcome:string, landed:int, skipped:int, failed:int, failed_titles:string[], error:?string, fatal:bool}
     *         outcome: 'complete' | 'partial' | 'failed'
     */
    public function download(array $link, callable $log): array
    {
        try {
            $url = SunnifyLinks::validateUrl((string) $link['link']);
            PathGuard::resolve((string) $link['local_path']);
            $binary = SunnifyBinary::resolve();
        } catch (Throwable $e) {
            return $this->failed($e->getMessage(), true);
        }

        $staging = self::stagingDir($link);
        if (!is_dir($staging) && !@mkdir($staging, 0775, true) && !is_dir($staging)) {
            return $this->failed("Could not create staging directory {$staging}", false);
        }

        $argv = [
            $binary, 'download', $url,
            '--out', $staging,
            '--format', $this->choice('SUNNIFY_FORMAT', self::FORMATS, 'mp3'),
            '--track-numbers',   // "01. Title - Artist.mp3": music_cron reads the leading number
            '--json',
        ];
        if (($quality = $this->choice('SUNNIFY_QUALITY', self::QUALITIES, '')) !== '') {
            array_push($argv, '--quality', $quality);
        }
        if (($rate = $this->choice('SUNNIFY_SAMPLE_RATE', self::SAMPLE_RATES, '')) !== '') {
            array_push($argv, '--sample-rate', $rate);
        }
        if (in_array(strtolower($this->env('SUNNIFY_LOOSE_MATCH')), ['1', 'true', 'yes'], true)) {
            $argv[] = '--loose-match';
        }

        $timeout = max(60, (int) ($this->env('SUNNIFY_TIMEOUT') ?: 10800));

        $summary = null;
        $errorEvent = null;
        $tail = [];
        $logged = 0;
        $last = null;

        $onLine = function (string $line) use (&$summary, &$errorEvent, &$tail, &$logged, &$last, $log): void {
            $line = trim(preg_replace('/\x1B\[[0-9;?]*[A-Za-z]/', '', $line) ?? $line);
            if ($line === '' || $line === $last) {
                return;
            }
            $last = $line;
            $tail[] = $line;
            if (count($tail) > 25) {
                array_shift($tail);
            }

            $event = $line[0] === '{' ? json_decode($line, true) : null;
            if (!is_array($event) || !isset($event['event'])) {
                if ($logged < self::MAX_LOG_LINES) {
                    $logged++;
                    $log($line, 'info');
                }
                return;
            }

            // Always keep errors and the summary; cap the chatty per-track events.
            switch ($event['event']) {
                case 'run_summary':
                    $summary = $event;
                    $log(sprintf(
                        'Sunnify finished: %d landed, %d already present, %d failed in %ss.',
                        (int) ($event['landed'] ?? 0), (int) ($event['skipped'] ?? 0),
                        (int) ($event['failed'] ?? 0), (string) ($event['elapsed_s'] ?? '?')
                    ), 'info');
                    return;
                case 'error':
                    $errorEvent = $event;
                    $log(sprintf('[%s] %s%s', $event['code'] ?? 'error', $event['message'] ?? 'error',
                        !empty($event['hint']) ? ' — ' . $event['hint'] : ''), 'error');
                    return;
            }

            if ($logged >= self::MAX_LOG_LINES) {
                return;
            }
            $logged++;
            switch ($event['event']) {
                case 'run_started':
                    $log(sprintf('Downloading %s as %s %skbps', $event['type'] ?? 'item', $event['format'] ?? '?', $event['quality'] ?? '?'), 'info');
                    break;
                case 'track_done':
                    $log('✓ ' . basename((string) ($event['file'] ?? $event['title'] ?? 'track')), 'ok');
                    break;
                case 'track_skipped':
                    $log('= ' . basename((string) ($event['file'] ?? $event['title'] ?? 'track')) . ' (already downloaded)', 'info');
                    break;
                case 'warning':
                    $log((string) ($event['message'] ?? 'warning'), 'warn');
                    break;
            }
            if ($logged === self::MAX_LOG_LINES) {
                $log('Further Sunnify output omitted from the log.', 'info');
            }
        };

        $log("Starting Sunnify for {$url}", 'info');

        try {
            [$exit, $timedOut] = $this->execute($argv, $timeout, $onLine);
        } catch (Throwable $e) {
            return $this->failed($e->getMessage(), false);
        }

        $landed = (int) ($summary['landed'] ?? 0);
        $skipped = (int) ($summary['skipped'] ?? 0);
        $failedCount = (int) ($summary['failed'] ?? 0);
        $titles = array_map('strval', (array) ($summary['failed_titles'] ?? []));

        if ($timedOut) {
            return $this->failed("Sunnify exceeded the {$timeout}s time limit and was stopped.", false, $landed, $skipped);
        }

        if ($summary !== null) {
            $code = (int) ($summary['exit_code'] ?? $exit);
            if ($code === 0) {
                return $this->result('complete', $landed, $skipped, 0, [], null, false);
            }
            if ($landed + $skipped > 0) {
                return $this->result('partial', $landed, $skipped, $failedCount, $titles,
                    $failedCount . ' track(s) failed: ' . implode('; ', array_slice($titles, 0, 10)), false);
            }
            return $this->failed(
                'No tracks could be downloaded' . ($titles ? ': ' . implode('; ', array_slice($titles, 0, 10)) : '.'),
                false, 0, 0, $failedCount, $titles
            );
        }

        if ($errorEvent !== null) {
            $code = (string) ($errorEvent['code'] ?? 'error');
            return $this->failed(
                sprintf('[%s] %s%s', $code, $errorEvent['message'] ?? 'Sunnify reported an error.',
                    !empty($errorEvent['hint']) ? ' — ' . $errorEvent['hint'] : ''),
                in_array($code, self::FATAL_CODES, true)
            );
        }

        return $this->failed("Sunnify exited with code {$exit} without a summary.\n" . implode("\n", array_slice($tail, -8)), false);
    }

    // ------------------------------------------------------------------
    // Hand-off to the destination
    // ------------------------------------------------------------------

    /**
     * Move finished folders out of staging into the link's local_path.
     * Albums/playlists arrive as one subfolder each; a single track is
     * filed under a folder named after the link (music_cron only reads
     * folders, never loose files). Returns the number of audio files delivered.
     */
    public function handoff(array $link, callable $log): int
    {
        $staging = self::stagingDir($link);
        if (!is_dir($staging)) {
            return 0;
        }

        try {
            $dest = PathGuard::resolve((string) $link['local_path']);
        } catch (Throwable $e) {
            $log('Hand-off skipped: ' . $e->getMessage(), 'error');
            return 0;
        }
        if (!$this->ensureDir($dest)) {
            $log("Hand-off failed: could not create {$dest}", 'error');
            return 0;
        }

        $delivered = 0;
        foreach (scandir($staging) ?: [] as $entry) {
            if ($entry[0] === '.') {          // ., .., .sunnify-cli.lock, ...
                continue;
            }
            $path = $staging . '/' . $entry;

            if (is_dir($path)) {
                $delivered += $this->deliverDirectory($path, $dest . '/' . SunnifyLinks::folderName($entry), $log);
            } elseif (is_file($path) && $this->isAudio($entry)) {
                $folder = $dest . '/' . SunnifyLinks::folderName((string) $link['name']);
                $delivered += $this->deliverFile($path, $folder, $entry, $log) ? 1 : 0;
            }
        }

        $this->removeTree($staging);
        return $delivered;
    }

    public function stagedAudioCount(array $link): int
    {
        return $this->countAudio(self::stagingDir($link));
    }

    public function discardStaging(array $link): void
    {
        $this->removeTree(self::stagingDir($link));
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    private function deliverDirectory(string $src, string $destDir, callable $log): int
    {
        // Sunnify bookkeeping (.sunnify-manifest.jsonl etc.) would block
        // music_cron from ever removing the emptied folder.
        foreach (scandir($src) ?: [] as $f) {
            if ($f !== '.' && $f !== '..' && $f[0] === '.') {
                @unlink($src . '/' . $f);
            }
        }

        $count = $this->countAudio($src);

        if (!file_exists($destDir) && $this->ensureDir(dirname($destDir)) && @rename($src, $destDir)) {
            $log("Delivered album folder '" . basename($destDir) . "' ({$count} files).", 'ok');
            return $count;
        }

        // Destination exists (or a cross-device rename failed): merge file by file.
        $moved = 0;
        foreach (scandir($src) ?: [] as $f) {
            if ($f === '.' || $f === '..' || !is_file($src . '/' . $f)) {
                continue;
            }
            if ($this->deliverFile($src . '/' . $f, $destDir, $f, $log) && $this->isAudio($f)) {
                $moved++;
            }
        }
        $log("Merged {$moved} file(s) into '" . basename($destDir) . "'.", 'ok');
        return $moved;
    }

    private function deliverFile(string $src, string $destDir, string $name, callable $log): bool
    {
        if (!$this->ensureDir($destDir)) {
            $log("Could not create {$destDir}", 'error');
            return false;
        }

        $target = $destDir . '/' . $name;
        if (file_exists($target)) {
            $log("'{$name}' already exists in the destination — skipped.", 'info');
            return false;
        }

        if (@rename($src, $target)) {
            return true;
        }
        if (@copy($src, $target)) {
            @unlink($src);
            return true;
        }

        $log("Could not move '{$name}' to {$destDir}", 'error');
        return false;
    }

    /**
     * @param string[] $argv
     * @param callable(string): void $onLine
     * @return array{0:int,1:bool} exit code, timed out
     */
    private function execute(array $argv, int $timeout, callable $onLine): array
    {
        @set_time_limit(0);

        $home = self::homeDir();
        $tmp = $home . '/tmp';
        if (!is_dir($tmp)) {
            @mkdir($tmp, 0775, true);
        }

        $env = array_merge(getenv() ?: [], [
            'HOME'             => $home,
            'USERPROFILE'      => $home,
            'APPDATA'          => $home,
            'LOCALAPPDATA'     => $home,
            'XDG_CONFIG_HOME'  => $home . '/.config',
            'XDG_STATE_HOME'   => $home . '/.local/state',
            'XDG_DATA_HOME'    => $home . '/.local/share',
            'XDG_CACHE_HOME'   => $home . '/.cache',
            'TMPDIR'           => is_dir($tmp) ? $tmp : sys_get_temp_dir(),   // PyInstaller unpacks here
            'PYTHONUNBUFFERED' => '1',
            'PYTHONIOENCODING' => 'utf-8',
            'NO_COLOR'         => '1',
        ]);

        $process = @proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start Sunnify.');
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $buffers = [1 => '', 2 => ''];
        $started = time();
        $timedOut = false;
        $exit = null;

        while (true) {
            $gotData = false;
            foreach ([1, 2] as $i) {
                $chunk = fread($pipes[$i], 8192);
                if ($chunk !== false && $chunk !== '') {
                    $gotData = true;
                    $buffers[$i] .= $chunk;
                    while (($pos = strpos($buffers[$i], "\n")) !== false) {
                        $onLine(rtrim(substr($buffers[$i], 0, $pos), "\r"));
                        $buffers[$i] = substr($buffers[$i], $pos + 1);
                    }
                }
            }

            $status = proc_get_status($process);
            // The real exit code is only reported by the FIRST proc_get_status()
            // call after the process ends; proc_close() then returns -1.
            if (!$status['running'] && $exit === null) {
                $exit = (int) $status['exitcode'];
            }
            if (!$status['running'] && !$gotData) {
                break;
            }
            if ((time() - $started) > $timeout) {
                $timedOut = true;
                proc_terminate($process);
                break;
            }
            if (!$gotData) {
                usleep(150000);
            }
        }

        foreach ([1, 2] as $i) {
            if (trim($buffers[$i]) !== '') {
                $onLine($buffers[$i]);
            }
            fclose($pipes[$i]);
        }

        $closeCode = proc_close($process);
        if ($exit === null || $exit < 0) {
            $exit = $closeCode;
        }

        return [$timedOut ? -1 : $exit, $timedOut];
    }

    private function isAudio(string $filename): bool
    {
        return in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), self::AUDIO_EXTENSIONS, true);
    }

    private function countAudio(string $dir): int
    {
        if (!is_dir($dir)) {
            return 0;
        }
        $count = 0;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile() && $this->isAudio($file->getFilename())) {
                $count++;
            }
        }
        return $count;
    }

    private function ensureDir(string $dir): bool
    {
        return is_dir($dir) || @mkdir($dir, 0775, true) || is_dir($dir);
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    private function failed(string $error, bool $fatal, int $landed = 0, int $skipped = 0, int $failed = 0, array $titles = []): array
    {
        return $this->result('failed', $landed, $skipped, $failed, $titles, $error, $fatal);
    }

    private function result(string $outcome, int $landed, int $skipped, int $failed, array $titles, ?string $error, bool $fatal): array
    {
        return [
            'outcome' => $outcome, 'landed' => $landed, 'skipped' => $skipped, 'failed' => $failed,
            'failed_titles' => $titles, 'error' => $error, 'fatal' => $fatal,
        ];
    }

    private function env(string $key): string
    {
        $value = $_ENV[$key] ?? getenv($key);
        return is_string($value) ? trim($value) : '';
    }

    private function choice(string $key, array $allowed, string $default): string
    {
        $value = $this->env($key);
        return in_array($value, $allowed, true) ? $value : $default;
    }
}
