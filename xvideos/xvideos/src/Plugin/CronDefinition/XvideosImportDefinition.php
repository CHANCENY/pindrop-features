<?php

namespace Simp\Pindrop\Modules\xvideos\src\Plugin\CronDefinition;

use Simp\Pindrop\Modules\cron\src\Plugin\Cron\interface\CronDefinitionInterface;

class XvideosImportDefinition implements CronDefinitionInterface
{
    public function key(): string
    {
        return 'csv_import';
    }

    public function name(): string
    {
        return 'Xvideos CSV import';
    }

    public function getSubscribers(): array
    {
        return [];
    }

    public function description(): string
    {
        return 'Convert CSV chunks to JSON and import video records into the database.';
    }
}
