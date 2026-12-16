<?php

namespace Simp\Pindrop\Modules\xvideos\src\Plugin\CronDefinition;

use Simp\Pindrop\Modules\cron\src\Plugin\Cron\interface\CronDefinitionInterface;

class CsvSplitDefinition implements CronDefinitionInterface
{
    public function key(): string
    {
        return 'csv_split';
    }

    public function name(): string
    {
        return 'Xvideos CSV splitting';
    }

    public function getSubscribers(): array
    {
        return [];
    }

    public function description(): string
    {
        return 'Split uploaded CSV files into size-limited chunks.';
    }
}
