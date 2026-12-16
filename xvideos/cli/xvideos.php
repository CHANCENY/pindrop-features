<?php

use Simp\Pindrop\Modules\xvideos\src\Service\SpliterService;
use Simp\Pindrop\Modules\xvideos\src\Service\ZipDownloader;

return [
    'xvideos:split' => '__xvideosSplitCsv',
    'xvideos:help' => function (\CLIPrinter $printer, ...$values) {
        $printer->printLines([
            "Xvideos cli commands",
            "",
            "xvideos:split :- input=xvideos.com-export-week.csv max-mb=5 output-dir=./parts"
        ]);

    },
    'xvideos:export-download' => 'download_weekly_zip'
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


function download_weekly_zip(\CLIPrinter $printer, ...$values)
{
    $downloder = getAppContainer()->get(ZipDownloader::class);

    $download_dir = "public://splitter/large";
    $url = 'https://public-assets.xvideos-cdn.com/webmaster-tools/xvideos.com-export-week.csv.zip';

    $printer->printLine("Downloading has started... $url", GREEN);
    if ($downloder->downloadAndExtractZip($url, $download_dir)) {
        $printer->printLine("Download completed.", YELLOW);
        return 0;
    }

    $printer->printLine("Download not completed.", RED);

}