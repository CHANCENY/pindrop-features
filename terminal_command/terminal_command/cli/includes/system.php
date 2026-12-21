<?php

/**
 * Commands for checking and applying Pindrop system updates.
 */

use Simp\Pindrop\Database\DatabaseException;
use Simp\Pindrop\System\System;

return [
    'system' => 'systemHelp',
    'system:latest-check' => 'checkLatestVersion',
    'system:version' => 'checkSystemVersion',
    'system:download' => 'downloadVersion',
    'system:local-update' => 'localUpdate',
];

function systemHelp(\CLIPrinter $printer): void
{
    $printer->printLine(<<<HELP
System commands manage Pindrop releases.

  system:latest-check             Show the newest available release and installed version
  system:version                  Show the installed version
  system:download <version>       Download and validate a release archive
  system:download <version> -update
                                  Download and apply a release
  system:local-update <version>   Apply an already downloaded release

Versions must be release tags such as 1.2.3 or v1.2.3. Updates preserve the current config directory, Composer files, and installed
dependencies. Releases with changed requirements must be prepared separately.
Keep the generated backup
until the updated site has been verified.
HELP);
}

function systemObject(): System
{
    return new System(\getAppContainer()->get('database'));
}

function checkLatestVersion(\CLIPrinter $printer): void
{
    try {
        $system = systemObject();
        $latestVersion = $system->checkLatestVersion();
        $currentVersion = $system->checkSystemVersion();

        $printer->printLine("Latest version: $latestVersion", GREEN);
        $printer->printLine("Current version: $currentVersion");
        if ($currentVersion !== 'unknown') {
            $latest = ltrim($latestVersion, 'v');
            $current = ltrim($currentVersion, 'v');
            $updateAvailable = version_compare($latest, $current, '>');
            $message = $updateAvailable ? 'An update is available.' : 'Pindrop is up to date.';
            $printer->printLine($message, $updateAvailable ? YELLOW : GREEN);
        }
    } catch (RuntimeException|DatabaseException $exception) {
        $printer->printLine('Unable to check for updates: ' . $exception->getMessage(), RED);
    }
}

function checkSystemVersion(\CLIPrinter $printer): void
{
    try {
        $version = systemObject()->checkSystemVersion();
        $printer->printLine("Current version: $version", GREEN);
    } catch (DatabaseException $exception) {
        $printer->printLine('Unable to read the installed version: ' . $exception->getMessage(), RED);
    }
}

function downloadVersion(\CLIPrinter $printer, ...$values): void
{
    $arguments = $values[1] ?? [];
    $version = $arguments[2] ?? null;
    $flag = $arguments[3] ?? null;

    if (!is_string($version) || !System::isValidVersion($version)) {
        $printer->printLine('Usage: system:download <version> [-update]', RED);
        return;
    }
    if (\count($arguments) > 4 || $flag !== null && !\in_array($flag, ['-update', '-download'], true)) {
        $printer->printLine('The only supported flags are -update and -download.', RED);
        return;
    }

    try {
        $system = systemObject();
        $progress = static function (float $value, float $maximum, string $label) use ($printer): void {
            $printer->printProgress($value, 0, $maximum, null, $label);
        };

        $printer->printLine("Downloading and validating version $version...");
        $system->downloadVersion($version, $progress);
        $printer->printLine("Version $version downloaded and verified.", GREEN);

        if ($flag === '-update') {
            $currentVersion = $system->checkSystemVersion();
            $printer->printLine("Applying version $version...");
            $system->updateSystem($version, $progress);
            $printer->printLine(
                "System files updated from $currentVersion to $version.",
                GREEN
            );
            $printer->printLine('Backup: ' . $system->getLastBackupDirectory(), YELLOW);
            $printer->printLine(
                'Configuration and Composer dependencies were preserved. Run Composer separately if required before serving traffic.',
                YELLOW
            );
        }
    } catch (RuntimeException|DatabaseException $exception) {
        echo PHP_EOL;
        $printer->printLine('System download/update failed: ' . $exception->getMessage(), RED);
    }
}

function localUpdate(\CLIPrinter $printer, ...$values): void
{
    $arguments = $values[1] ?? [];
    $version = $arguments[2] ?? null;
    if (!is_string($version) || !System::isValidVersion($version) || count($arguments) > 3) {
        $printer->printLine('Usage: system:local-update <version>', RED);
        return;
    }

    try {
        $system = systemObject();
        $currentVersion = $system->checkSystemVersion();
        $progress = static function (float $value, float $maximum, string $label) use ($printer): void {
            $printer->printProgress($value, 0, $maximum, null, $label);
        };

        $printer->printLine("Applying version $version...");
        $system->updateSystem($version, $progress);
        $printer->printLine(
            "System files updated from $currentVersion to $version.",
            GREEN
        );
        $printer->printLine('Backup: ' . $system->getLastBackupDirectory(), YELLOW);
        $printer->printLine(
            'Configuration and Composer dependencies were preserved. Run Composer separately if required before serving traffic.',
            YELLOW
        );
    } catch (RuntimeException|DatabaseException $exception) {
        echo PHP_EOL;
        $printer->printLine('System update failed: ' . $exception->getMessage(), RED);
    }
}
