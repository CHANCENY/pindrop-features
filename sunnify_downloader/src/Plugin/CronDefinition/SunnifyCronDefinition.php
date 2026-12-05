<?php

namespace Simp\Pindrop\Modules\sunnify_downloader\src\Plugin\CronDefinition;

use Simp\Pindrop\Modules\cron\src\Plugin\Cron\interface\CronDefinitionInterface;

class SunnifyCronDefinition implements CronDefinitionInterface
{
    public function key(): string
    {
        return 'sunnify_downloader_cron';
    }

    public function name(): string
    {
        return 'Sunnify Downloader Cron';
    }

    public function getSubscribers(): array
    {
        return [];
    }

    public function description(): string
    {
        return 'Downloads queued Spotify links with the Sunnify CLI, one link per run, '
            . 'and delivers finished album folders to the music_cron inbox.';
    }
}
