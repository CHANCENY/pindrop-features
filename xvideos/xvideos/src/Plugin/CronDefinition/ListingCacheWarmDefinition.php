<?php

namespace Simp\Pindrop\Modules\xvideos\src\Plugin\CronDefinition;

use Simp\Pindrop\Modules\cron\src\Plugin\Cron\interface\CronDefinitionInterface;

class ListingCacheWarmDefinition implements CronDefinitionInterface
{
    public function key(): string
    {
        return 'listing_cache_warm';
    }

    public function name(): string
    {
        return 'Xvideos listing cache prewarm';
    }

    public function getSubscribers(): array
    {
        return [];
    }

    public function description(): string
    {
        return 'Build listing cache pages in advance from the admin listing cache rules.';
    }
}
