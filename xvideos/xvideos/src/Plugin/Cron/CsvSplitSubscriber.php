<?php

namespace Simp\Pindrop\Modules\xvideos\src\Plugin\Cron;

use DirectoryIterator;
use RuntimeException;
use Simp\Pindrop\Database\DatabaseService;
use Simp\Pindrop\Modules\cron\src\Plugin\Cron\interface\CronDefinitionSubscriberInterface;
use Simp\Pindrop\Modules\cron\src\Plugin\Cron\Schedule;
use Simp\Pindrop\Modules\xvideos\src\Service\SpliterService;

class CsvSplitSubscriber implements CronDefinitionSubscriberInterface
{
    public function __construct(DatabaseService $databaseService)
    {
    }

    public function name(): string
    {
        return 'Xvideos CSV splitter';
    }

    public function id(): string
    {
        return 'xvideos.csv_split.subscriber';
    }

    /**
     * @param array<Schedule> $schedules
     */
    public function runSchedules(array $schedules): string
    {
        $messages = '';
        foreach ($schedules as $schedule) {
            $schedule->addLog('CSV splitting started.', 'start');

            try {
                $summary = $this->processFiles();
                $schedule->addLog($summary, 'ok');
                $messages .= $summary . PHP_EOL;
            } catch (\Exception $exception) {
                $message = 'CSV splitting failed: ' . $exception->getMessage();
                $schedule->addLog($message, 'error');
                $messages .= $message . PHP_EOL;
            } finally {
                $schedule->finished();
            }
        }

        return $messages;
    }

    private function processFiles(): string
    {
        $fileSystem = \getAppContainer()->get('filesystem');
        $inputDirectory = $fileSystem->resolvedRealPath('public://splitter/large');
        $outputDirectory = $fileSystem->resolvedRealPath('public://splitter/chunks');

        if (!is_dir($inputDirectory)) {
            return 'CSV input directory does not exist; nothing to split.';
        }
        if (!is_readable($inputDirectory)) {
            throw new RuntimeException("CSV input directory is not readable: {$inputDirectory}");
        }
        if (!is_dir($outputDirectory) && !$fileSystem->mkdir($outputDirectory, 0755, true) && !is_dir($outputDirectory)) {
            throw new RuntimeException("Could not create CSV output directory: {$outputDirectory}");
        }

        $processedDirectory = $inputDirectory . DIRECTORY_SEPARATOR . 'processed';
        $processed = [];

        foreach (new DirectoryIterator($inputDirectory) as $file) {
            if ($file->isDot() || !$file->isFile() || strtolower($file->getExtension()) !== 'csv') {
                continue;
            }
            if (!$file->isReadable()) {
                throw new RuntimeException("CSV input file is not readable: {$file->getPathname()}");
            }

            $splitter = \getAppContainer()->get('xvideos.split.service');
            if (!$splitter instanceof SpliterService) {
                throw new RuntimeException('The configured CSV splitter service has an unexpected type.');
            }

            $chunkCountBefore = count($splitter->getChunkFiles());
            $splitter->setLargeFileCSV($file->getPathname())->split($outputDirectory);
            $chunkCount = count($splitter->getChunkFiles()) - $chunkCountBefore;

            if (!is_dir($processedDirectory) && !$fileSystem->mkdir($processedDirectory, 0755, true) && !is_dir($processedDirectory)) {
                throw new RuntimeException("Could not create processed CSV directory: {$processedDirectory}");
            }

            $archivePath = $this->getAvailableArchivePath($processedDirectory, $file->getFilename());
            if (!$fileSystem->move($file->getPathname(), $archivePath)) {
                throw new RuntimeException("Could not archive processed CSV file: {$file->getPathname()}");
            }

            $processed[] = sprintf('%s (%d chunks)', $file->getFilename(), $chunkCount);
        }

        return $processed
            ? 'Processed CSV files: ' . implode(', ', $processed)
            : 'No CSV files found to split.';
    }

    private function getAvailableArchivePath(string $directory, string $filename): string
    {
        $path = $directory . DIRECTORY_SEPARATOR . $filename;
        if (!file_exists($path)) {
            return $path;
        }

        $name = pathinfo($filename, PATHINFO_FILENAME);
        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        $suffix = 1;
        do {
            $path = $directory . DIRECTORY_SEPARATOR . $name . '-' . $suffix . '.' . $extension;
            $suffix++;
        } while (file_exists($path));

        return $path;
    }
}
