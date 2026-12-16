<?php

namespace Simp\Pindrop\Modules\xvideos\src\Plugin\Cron;

use DirectoryIterator;
use RuntimeException;
use Simp\Pindrop\Database\DatabaseService;
use Simp\Pindrop\Modules\cron\src\Plugin\Cron\interface\CronDefinitionSubscriberInterface;
use Simp\Pindrop\Modules\cron\src\Plugin\Cron\Schedule;
use Simp\Pindrop\Modules\xvideos\src\Service\CsvToJson;
use Simp\Pindrop\Modules\xvideos\src\Service\Xvideos;

class XvideosImportSubscriber implements CronDefinitionSubscriberInterface
{
    private Xvideos $videoService;

    public function __construct(DatabaseService $databaseService)
    {
        $this->videoService = new Xvideos($databaseService);
    }

    public function name(): string
    {
        return 'Xvideos CSV importer';
    }

    public function id(): string
    {
        return 'xvideos.csv_import.subscriber';
    }

    /**
     * @param array<Schedule> $schedules
     */
    public function runSchedules(array $schedules): string
    {
        $messages = '';

        foreach ($schedules as $schedule) {
            $schedule->addLog('Xvideos CSV import started.', 'start');

            try {
                $summary = $this->processChunks();
                $schedule->addLog($summary, 'ok');
                $messages .= $summary . PHP_EOL;
            } catch (\Exception $exception) {
                $message = 'Xvideos CSV import failed: ' . $exception->getMessage();
                $schedule->addLog($message, 'error');
                $messages .= $message . PHP_EOL;
            } finally {
                $schedule->finished();
            }
        }

        return $messages;
    }

    private function processChunks(): string
    {
        $container = \getAppContainer();
        $fileSystem = $container->get('filesystem');
        $converter = $container->get('xvideos.csv_to_json');

        if (!$converter instanceof CsvToJson) {
            throw new RuntimeException('The configured CSV-to-JSON service has an unexpected type.');
        }

        $chunkDirectory = $fileSystem->resolvedRealPath('public://splitter/chunks');
        if (!is_dir($chunkDirectory)) {
            return 'CSV chunks directory does not exist; nothing to import.';
        }
        if (!is_readable($chunkDirectory)) {
            throw new RuntimeException("CSV chunks directory is not readable: {$chunkDirectory}");
        }

        $processed = [];
        foreach (new DirectoryIterator($chunkDirectory) as $file) {
            if ($file->isDot() || !$file->isFile() || strtolower($file->getExtension()) !== 'csv') {
                continue;
            }
            if (!$file->isReadable()) {
                throw new RuntimeException("CSV chunk is not readable: {$file->getPathname()}");
            }

            $jsonPath = tempnam(sys_get_temp_dir(), 'xvideos-import-');
            if ($jsonPath === false) {
                throw new RuntimeException('Could not create a temporary JSON file.');
            }

            try {
                $converter->json($file->getPathname(), $jsonPath, true);
                $json = file_get_contents($jsonPath);
                if ($json === false) {
                    throw new RuntimeException("Could not read converted JSON for {$file->getFilename()}.");
                }

                $records = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($records)) {
                    throw new RuntimeException("Converted JSON is not a record list: {$file->getFilename()}");
                }

                $saved = $this->videoService->save($records);
                if ($saved !== count($records)) {
                    throw new RuntimeException(sprintf(
                        'Only %d of %d records were saved from %s.',
                        $saved,
                        count($records),
                        $file->getFilename()
                    ));
                }

                if (!$fileSystem->delete($file->getPathname())) {
                    throw new RuntimeException("Could not delete processed CSV chunk: {$file->getPathname()}");
                }

                $processed[] = sprintf('%s (%d records)', $file->getFilename(), $saved);
            } finally {
                if (is_file($jsonPath) && !unlink($jsonPath)) {
                    throw new RuntimeException("Could not remove temporary JSON file: {$jsonPath}");
                }
            }
        }

        return $processed
            ? 'Imported CSV chunks: ' . implode(', ', $processed)
            : 'No CSV chunks found to import.';
    }
}
