<?php

namespace Simp\Pindrop\Modules\xvideos\src\Plugin\Cron;

use Simp\Pindrop\Caching\Cache;
use Simp\Pindrop\Database\DatabaseService;
use Simp\Pindrop\Modules\cron\src\Plugin\Cron\interface\CronDefinitionSubscriberInterface;
use Simp\Pindrop\Modules\cron\src\Plugin\Cron\Schedule;
use Simp\Pindrop\Modules\xvideos\src\Service\ListingCacheRules;
use Simp\Pindrop\Modules\xvideos\src\Service\XvideosApiService;

class ListingCacheWarmSubscriber implements CronDefinitionSubscriberInterface
{
    private XvideosApiService $apiService;
    private ListingCacheRules $rules;

    public function __construct(DatabaseService $databaseService)
    {
        $cache = \getAppContainer()->get('cache');
        $this->apiService = new XvideosApiService(
            $databaseService,
            $cache instanceof Cache ? $cache : new Cache($databaseService)
        );
        $this->rules = new ListingCacheRules($databaseService);
    }

    public function name(): string
    {
        return 'Xvideos listing cache prewarm';
    }

    public function id(): string
    {
        return 'xvideos.listing_cache_warm.subscriber';
    }

    /**
     * @param array<Schedule> $schedules
     */
    public function runSchedules(array $schedules): string
    {
        $messages = '';

        foreach ($schedules as $schedule) {
            $schedule->addLog('Xvideos listing cache prewarm started.', 'start');

            try {
                $summary = $this->warmListings();
                $schedule->addLog($summary, 'ok');
                $messages .= $summary . PHP_EOL;
            } catch (\Exception $exception) {
                $message = 'Xvideos listing cache prewarm failed: ' . $exception->getMessage();
                $schedule->addLog($message, 'error');
                $messages .= $message . PHP_EOL;
            } finally {
                $schedule->finished();
            }
        }

        return $messages;
    }

    private function warmListings(): string
    {
        $rules = $this->rules->all();
        if ($rules === []) {
            return 'No listing cache rules configured; nothing to prewarm.';
        }

        $built = 0;
        $skipped = 0;

        foreach ($rules as $rule) {
            for ($page = $rule['page_from']; $page <= $rule['page_to']; $page++) {
                if ($this->apiService->warmListingPage($rule['type'], $rule['name'], $page, $rule['per_page'])) {
                    $built++;
                } else {
                    $skipped++;
                }
            }
        }

        return sprintf('Listing cache prewarm finished: %d pages built, %d pages already cached.', $built, $skipped);
    }
}
