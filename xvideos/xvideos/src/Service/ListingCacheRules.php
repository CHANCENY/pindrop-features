<?php

namespace Simp\Pindrop\Modules\xvideos\src\Service;

use Simp\Pindrop\Database\DatabaseService;
use Simp\Pindrop\Settings\Settings;

/**
 * Reads and saves the admin rules that tell the prewarm cron which listing pages to cache.
 * Rule shape: type, name, page_from, page_to, per_page.
 */
class ListingCacheRules
{
    public const SETTING_KEY = 'xvideos.listing_cache_rules';
    public const TYPES = ['videos', 'tags', 'performers', 'categories', 'channels'];
    public const TAXONOMY_TYPES = ['tags', 'performers', 'categories', 'channels'];

    private Settings $settings;

    public function __construct(DatabaseService $databaseService)
    {
        $this->settings = new Settings($databaseService);
    }

    /** @return array<int, array{type: string, name: string, page_from: int, page_to: int, per_page: int}> */
    public function all(): array
    {
        $value = $this->settings->getSetting(self::SETTING_KEY)?->getValue();
        $rules = is_array($value['rules'] ?? null) ? $value['rules'] : [];
        $valid = [];

        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $type = $rule['type'] ?? null;
            $name = is_string($rule['name'] ?? null) ? trim($rule['name']) : '';
            $pageFrom = filter_var($rule['page_from'] ?? null, FILTER_VALIDATE_INT);
            $pageTo = filter_var($rule['page_to'] ?? null, FILTER_VALIDATE_INT);
            $perPage = filter_var($rule['per_page'] ?? null, FILTER_VALIDATE_INT);

            if (!is_string($type) || !in_array($type, self::TYPES, true)) {
                continue;
            }
            if ($pageFrom === false || $pageTo === false || $perPage === false) {
                continue;
            }
            if ($pageFrom < 1 || $pageTo < $pageFrom || $perPage < 1 || $perPage > 100) {
                continue;
            }
            if ($type === 'videos') {
                $name = '';
            }

            $valid[] = [
                'type' => $type,
                'name' => $name,
                'page_from' => $pageFrom,
                'page_to' => $pageTo,
                'per_page' => $perPage,
            ];
        }

        return $valid;
    }

    /** @param array<int, array{type: string, name: string, page_from: int, page_to: int, per_page: int}> $rules */
    public function save(array $rules): void
    {
        $this->settings->createSetting(self::SETTING_KEY, ['rules' => array_values($rules)]);
    }
}
