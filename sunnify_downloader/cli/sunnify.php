<?php

/**
 * CLI commands for the sunnify_downloader plugin.
 *
 *   sunnify:install [--force] [--all]   download + SHA256-verify the Sunnify binary
 *   sunnify:version                     print the installed Sunnify version
 *   sunnify:doctor                      run `sunnify doctor` (ffmpeg, config, Spotify reachability)
 *   sunnify:info -u <url>               print metadata for a link (no download)
 *   sunnify:download -u <url> [-d <dir>] [-n <name>]   one-off download + hand-off, bypassing the queue
 *   sunnify:run                         process the next pending queued link right now
 *   sunnify:help
 */

use Simp\Pindrop\Modules\sunnify_downloader\src\binary\SunnifyBinary;
use Simp\Pindrop\Modules\sunnify_downloader\src\services\SunnifyLinks;
use Simp\Pindrop\Modules\sunnify_downloader\src\services\SunnifyRunner;

return [
    'sunnify:install'  => 'sunnify_cli_install',
    'sunnify:version'  => 'sunnify_cli_version',
    'sunnify:doctor'   => 'sunnify_cli_doctor',
    'sunnify:info'     => 'sunnify_cli_info',
    'sunnify:download' => 'sunnify_cli_download',
    'sunnify:run'      => 'sunnify_cli_run',
    'sunnify:help'     => function (\CLIPrinter $printer, ...$values): void {
        $printer->printLine('sunnify:install [--force] [--all]                 Download and verify the Sunnify binary.');
        $printer->printLine('sunnify:version                                   Print the installed Sunnify version.');
        $printer->printLine('sunnify:doctor                                    Self-check (ffmpeg, config, Spotify reachability).');
        $printer->printLine('sunnify:info -u <url>                             Show metadata for a link, no download.');
        $printer->printLine('sunnify:download -u <url> [-d <dir>] [-n <name>]  One-off download, not using the queue.');
        $printer->printLine('sunnify:run                                       Process the next pending queued link now.');
    },
    'sunnify:clear'   => 'sunnify_cli_clear'
];

/** Value following $flag in the raw argv array, wherever that array sits in $values. */
function sunnify_cli_arg(array $values, string $flag): ?string
{
    foreach ($values as $value) {
        if (is_array($value)) {
            $i = array_search($flag, $value, true);
            if ($i !== false && isset($value[$i + 1])) {
                return (string) $value[$i + 1];
            }
        }
    }
    return null;
}

function sunnify_cli_has(array $values, string $flag): bool
{
    foreach ($values as $value) {
        if (is_array($value) && in_array($flag, $value, true)) {
            return true;
        }
    }
    return false;
}

/** Run the binary with the plugin's isolated HOME and return [exit code, combined output]. */
function sunnify_cli_exec(array $args): array
{
    $binary = SunnifyBinary::resolve();
    $home = SunnifyRunner::homeDir();
    $env = array_merge(getenv() ?: [], [
        'HOME' => $home, 'USERPROFILE' => $home, 'APPDATA' => $home, 'LOCALAPPDATA' => $home,
        'XDG_CONFIG_HOME' => $home . '/.config', 'XDG_STATE_HOME' => $home . '/.local/state',
        'XDG_DATA_HOME' => $home . '/.local/share', 'XDG_CACHE_HOME' => $home . '/.cache',
        'NO_COLOR' => '1', 'PYTHONIOENCODING' => 'utf-8',
    ]);

    $process = proc_open(array_merge([$binary], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start Sunnify.');
    }
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), trim($output)];
}

function sunnify_cli_install(\CLIPrinter $printer, ...$values): void
{
    $force = sunnify_cli_has($values, '--force');
    $targets = sunnify_cli_has($values, '--all') ? ['linux', 'windows'] : [SunnifyBinary::currentOs()];

    foreach ($targets as $os) {
        $printer->printLine('Installing Sunnify ' . SunnifyBinary::VERSION . " for {$os} (about 200MB, verified against checksums.txt)...");
        try {
            $path = SunnifyBinary::install($os, $force);
            $printer->printLine("Installed: {$path}", GREEN);
        } catch (\Throwable $e) {
            $printer->printLine("Failed ({$os}): " . $e->getMessage());
        }
    }
}

function sunnify_cli_version(\CLIPrinter $printer, ...$values): void
{
    try {
        [$code, $out] = sunnify_cli_exec(['--version']);
    } catch (\Throwable $e) {
        $printer->printLine($e->getMessage());
        return;
    }
    if ($code === 0) {
        $printer->printLine($out, GREEN);
    } else {
        $printer->printLine("Sunnify failed to run (exit {$code}): {$out}");
    }
}

function sunnify_cli_doctor(\CLIPrinter $printer, ...$values): void
{
    try {
        [$code, $out] = sunnify_cli_exec(['doctor']);
    } catch (\Throwable $e) {
        $printer->printLine($e->getMessage());
        return;
    }
    $printer->printLine($out ?: '(no output)');
}

function sunnify_cli_info(\CLIPrinter $printer, ...$values): void
{
    $url = sunnify_cli_arg($values, '-u');
    if (!$url) {
        $printer->printLine('Usage: sunnify:info -u <spotify url>');
        return;
    }

    try {
        SunnifyLinks::validateUrl($url);
        [$code, $out] = sunnify_cli_exec(['info', $url]);
    } catch (\Throwable $e) {
        $printer->printLine($e->getMessage());
        return;
    }
    $printer->printLine($out ?: '(no output)');
}

function sunnify_cli_download(\CLIPrinter $printer, ...$values): void
{
    $url = sunnify_cli_arg($values, '-u');
    $dir = sunnify_cli_arg($values, '-d') ?? SunnifyLinks::DEFAULT_LOCAL_PATH;
    $name = sunnify_cli_arg($values, '-n') ?? 'CLI download';

    if (!$url) {
        $printer->printLine('Usage: sunnify:download -u <spotify url> [-d <dir inside sites/default/files>] [-n <name>]');
        return;
    }

    /** @var SunnifyRunner $runner */
    $runner = \getAppContainer()->get('sunnify.runner');
    $log = fn (string $message, string $type) => $printer->printLine("[{$type}] {$message}");
    $link = ['id' => 'cli-' . bin2hex(random_bytes(3)), 'link' => $url, 'local_path' => $dir, 'name' => $name];

    $result = $runner->download($link, $log);

    if ($result['outcome'] === 'failed' && $runner->stagedAudioCount($link) === 0) {
        $runner->discardStaging($link);
        $printer->printLine('Failed: ' . $result['error']);
        return;
    }

    $delivered = $runner->handoff($link, $log);
    $printer->printLine("Done — {$delivered} file(s) delivered to {$dir}.", GREEN);
    if ($result['outcome'] !== 'complete') {
        $printer->printLine(($result['outcome'] === 'partial' ? 'Partial: ' : 'Error: ') . $result['error']);
    }
}

function sunnify_cli_run(\CLIPrinter $printer, ...$values): void
{
    /** @var SunnifyLinks $links */
    $links = \getAppContainer()->get('sunnify.links');
    /** @var SunnifyRunner $runner */
    $runner = \getAppContainer()->get('sunnify.runner');

    $links->recoverStale();
    $pending = $links->nextPending(1);

    if (empty($pending)) {
        $printer->printLine('No pending links.');
        return;
    }

    $id = (int) $pending[0]['id'];
    if (!$links->claim($id)) {
        $printer->printLine("Link #{$id} was claimed by another run.");
        return;
    }

    $link = $links->find($id) ?? $pending[0];
    $log = fn (string $message, string $type) => $printer->printLine("[{$type}] {$message}");
    $printer->printLine("Processing link #{$id}: {$link['link']}");

    $result = $runner->download($link, $log);
    $final = $links->attemptsExhausted($id);

    if ($result['outcome'] === 'complete') {
        $delivered = $runner->handoff($link, $log);
        $links->markCompleted($id, $delivered);
        $printer->printLine("Link #{$id} completed — {$delivered} file(s) delivered.", GREEN);
    } elseif ($result['outcome'] === 'partial') {
        $note = 'Partial: ' . $result['error'];
        if ($final) {
            $delivered = $runner->handoff($link, $log);
            $links->markCompleted($id, $delivered, $note);
            $printer->printLine("Link #{$id} completed with failures — {$delivered} file(s) delivered. {$note}");
        } else {
            $links->markAttemptFailed($id, $note . ' (will retry)');
            $printer->printLine("{$note} — will retry on a later run.");
        }
    } else {
        $status = $links->markAttemptFailed($id, (string) $result['error'], (bool) $result['fatal']);
        $printer->printLine("Link #{$id} failed ({$status}): " . $result['error']);
        if ($status === 'failed') {
            if ($runner->stagedAudioCount($link) > 0) {
                $runner->handoff($link, $log);
            } else {
                $runner->discardStaging($link);
            }
        }
    }
}

function sunnify_cli_clear(\CLIPrinter $printer, ...$values) {
    /** @var SunnifyLinks $links */
    $links = \getAppContainer()->get('sunnify.links');
    $all_links = $links->all();
    $printer->printLine("Cleaning in progress", GREEN);
    $printer->eachWithProgress($all_links,function($item) use($links) {
        $links->delete($item['id']);
        usleep(100000);
    });

    $printer->printLine("Cleaning done!", GREEN);
}
