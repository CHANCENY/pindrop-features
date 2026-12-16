<?php

namespace Simp\Pindrop\Modules\xvideos\src\Plugin\Cron;

use Simp\Pindrop\Database\DatabaseService;
use Simp\Pindrop\Modules\cron\src\Plugin\Cron\interface\CronDefinitionSubscriberInterface;
use Simp\Pindrop\Modules\cron\src\Plugin\Cron\Schedule;
use Simp\Pindrop\Modules\xvideos\src\Service\ZipDownloader;


class XvideosExportZipdownloaderSubscriber implements CronDefinitionSubscriberInterface
{
    public function __construct(DatabaseService $databaseService)
    {
    }

    public function name(): string
    {
        return 'Xvideos Weekly Export zip downloader';
    }

    public function id(): string
    {
        return 'xvideos.weekly.export.zip.downloader.subscriber';
    }

    public function runSchedules(array $schedules): string
    {
        $message = "";
        $downloder = getAppContainer()->get(ZipDownloader::class);

        $download_dir = "public://splitter/large";
        $url = 'https://public-assets.xvideos-cdn.com/webmaster-tools/xvideos.com-export-week.csv.zip';

        /**
         * @var Schedule $schedule
         */
        foreach ($schedules as $schedule) {
            if ($downloder->downloadAndExtractZip($url,$download_dir)) {
                $message .= "Download is complete.\n Unzipping is compelete.";
            }
            $schedule->addLog($message,'info');
            $schedule->finished();  
        }

        return $message;
    }

    

}
