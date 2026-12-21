<?php

use Simp\Pindrop\Modules\xvideos\src\Service\SpliterService;

return [
    'xvideos:split' => '__xvideosSplitCsv',
    'xvideos:help' => function (\CLIPrinter $printer, ...$values) {
        $printer->printLines([
            "Xvideos cli commands",
            "",
            "xvideos:split :- input=xvideos.com-export-week.csv max-mb=5 output-dir=./parts"
        ]);
    },
];

function __xvideosSplitCsv(\CLIPrinter $printer, ...$values)
{
    /**
     * @var SpliterService
     */
    $splitService = getAppContainer()->get('xvideos.split.service');

    $input = (string) param('input');
    $size = (int) param('max-mb');

    if (!is_dir($_ENV['PUBLIC_STREAM_DIR'])) {
        mkdir($_ENV['PUBLIC_STREAM_DIR'], 0777, true);
    }

    $output = $_ENV['PUBLIC_STREAM_DIR'] . DIRECTORY_SEPARATOR . trim(param('output-dir'), '/');

    if (!is_dir($output)) {
        mkdir($output, 0777);
    }

    if (file_exists($input) && is_dir($output)) {
        $size = $size <= 0 ? 5 : $size;

        try {
            $splitService->setChunkSize($size);
            $splitService->setLargeFileCSV(realpath($input));

            $splitService->split($output);

            $files = $splitService->getChunkFiles();
            $printer->printLine("Chunk files created:");
            $printer->printLines($files, GREEN);
        } catch (Throwable $e) {
            $printer->printLine($e->getMessage(), RED);
        }
    }
}