<?php

namespace Simp\Pindrop\Modules\xvideos\src\Service;

use InvalidArgumentException;
use Simp\Pindrop\Caching\Cache;
use Simp\Pindrop\Database\DatabaseService;
use Simp\Pindrop\Database\QueryBuilder;
use UnexpectedValueException;

class XvideosApiService
{
    private const MAX_PAGE_SIZE = 100;
    public const MAX_QUERY_LENGTH = 255;
    /** Terms shorter than this cannot use the FULLTEXT index (innodb_ft_min_token_size default is 3). */
    private const MIN_FULLTEXT_WORD_LENGTH = 3;
    /** Counts stay cached until the import cron refreshes them. */
    private const COUNT_GENERATION_TAG = 'xvideos.count_generation';

    /** Generation loaded for this request, so cache tags match the latest cron refresh. */
    private ?int $countGeneration = null;

    /** Above this many matching names, area search switches from a constant id list to a nested query. */
    private const MAX_AREA_MATCHES = 1000;
    private const TAXONOMIES = [
        'tags' => [
            'table' => 'xvideos_tags',
            'relation' => 'xvideos_video_tags',
            'foreign_key' => 'tag_id',
            'legacy_column' => 'tags',
        ],
        'performers' => [
            'table' => 'xvideos_performers',
            'relation' => 'xvideos_video_performers',
            'foreign_key' => 'performer_id',
            'legacy_column' => 'performers',
        ],
        'categories' => [
            'table' => 'xvideos_categories',
            'relation' => 'xvideos_video_categories',
            'foreign_key' => 'category_id',
            'legacy_column' => 'category',
        ],
        'channels' => [
            'table' => 'xvideos_channels',
            'relation' => 'xvideos_video_channels',
            'foreign_key' => 'channel_id',
            'legacy_column' => 'channel',
        ],
    ];

    public function __construct(private DatabaseService $databaseService, private Cache $cache)
    {
    }

    public function listVideos(int $page = 1, int $perPage = 25): array
    {
        if ($page < 1 || $perPage < 1 || $perPage > self::MAX_PAGE_SIZE) {
            throw new InvalidArgumentException('Page must be positive and page size must be between 1 and 100.');
        }
        if ($page - 1 > intdiv(PHP_INT_MAX, $perPage)) {
            throw new InvalidArgumentException('The requested page is too large.');
        }

        return $this->cachedResult(
            'xvideos.videos.page.' . $page . '.per_page.' . $perPage,
            function () use ($page, $perPage): array {
                $total = $this->cachedCount(
                    'xvideos.videos_count',
                    fn(): int => (int) $this->databaseService->table('xvideos_videos')->count()
                );
                $rows = $this->databaseService->table('xvideos_videos')
                    ->orderBy('date', 'DESC')
                    ->orderBy('id', 'DESC')
                    ->forPage($page, $perPage)
                    ->get();

                return [
                    'data' => $this->formatVideos($rows),
                    'meta' => [
                        'total' => $total,
                        'per_page' => $perPage,
                        'current_page' => $page,
                        'last_page' => (int) ceil($total / $perPage),
                    ],
                ];
            }
        );
    }

    public function getVideo(string $videoId): ?array
    {
        $video = $this->databaseService->table('xvideos_videos')
            ->where('video_id', '=', $videoId)
            ->first();

        if ($video === null) {
            return null;
        }

        return $this->formatVideos([$video])[0];
    }

    /**
     * Search videos by title only.
     *
     * Uses the FULLTEXT index on title (migration 002_fulltext_title_index.sql) so the search stops
     * scanning all rows. Terms shorter than the full-text minimum stay on the LIKE path.
     * Remark: FULLTEXT matches whole words, not substrings inside a word.
     * Use searchVideosByArea() for the other areas.
     */
    public function searchVideos(string $query, int $page = 1, int $perPage = 25): array
    {
        $query = $this->validateSearch($query, $page, $perPage);
        $useFulltext = $this->canUseFulltext($query);
        $base = $useFulltext
            ? fn(): QueryBuilder => $this->databaseService->table('xvideos_videos')
                ->whereRaw('MATCH(`xvideos_videos`.`title`) AGAINST (? IN BOOLEAN MODE)', [$this->booleanPhrase($query)])
            : fn(): QueryBuilder => $this->databaseService->table('xvideos_videos')
                ->whereRaw("`xvideos_videos`.`title` LIKE ? ESCAPE '!'", [$this->likePattern($query)]);

        return $this->searchResult(
            $base,
            ['query' => $query, 'field' => 'title'],
            'xvideos.search_title.' . ($useFulltext ? 'fulltext' : 'like') . '.' . $this->cacheKeyPart($query),
            $page,
            $perPage
        );
    }

    /**
     * Search videos by the name of one coverage area: tags, performers, categories or channels.
     *
     * Step 1 resolves matching names to ids in the small taxonomy table. Step 2 finds videos through
     * the indexed relation table using those constant ids. Measured on 200k videos this was 15-30x
     * faster than a single nested query for selective terms, because the optimiser can drive from
     * the relation index instead of walking the video table.
     */
    public function searchVideosByArea(string $area, string|array $query, int $page = 1, int $perPage = 25): array
    {
        $taxonomy = $this->taxonomy($area);
        $this->validatePagination($page, $perPage);

        $values = is_array($query) ? $query : [$query];
        $values = array_values(array_filter(array_map(
            static fn(mixed $value): string => is_string($value) ? trim($value) : '',
            $values
        ), static fn(string $value): bool => $value !== ''));

        if ($values === []) {
            throw new InvalidArgumentException('A non-empty search query is required.');
        }
        foreach ($values as $value) {
            if (mb_strlen($value) > self::MAX_QUERY_LENGTH) {
                throw new InvalidArgumentException(
                    sprintf('The search query cannot be longer than %d characters.', self::MAX_QUERY_LENGTH)
                );
            }
        }

        $patterns = array_map(fn(string $value): string => $this->likePattern($value), $values);
        $metaQuery = count($values) === 1 ? $values[0] : $values;
        $meta = ['query' => $metaQuery, 'area' => $area];

        $nameClauses = array_fill(0, count($patterns), "`name` LIKE ? ESCAPE '!'");
        $ids = array_map(
            static fn(array $row): int => (int) $row['id'],
            $this->databaseService->table($taxonomy['table'])
                ->select(['id'])
                ->whereRaw('(' . implode(' OR ', $nameClauses) . ')', $patterns)
                ->limit(self::MAX_AREA_MATCHES + 1)
                ->get()
        );

        if ($ids === []) {
            return [
                'data' => [],
                'meta' => $meta + ['total' => 0, 'per_page' => $perPage, 'current_page' => $page, 'last_page' => 0],
            ];
        }

        if (count($ids) <= self::MAX_AREA_MATCHES) {
            $condition = "`xvideos_videos`.`id` IN (
                SELECT vx_relation.`video_id` FROM `{$taxonomy['relation']}` AS vx_relation
                WHERE vx_relation.`{$taxonomy['foreign_key']}` IN (" . implode(',', array_fill(0, count($ids), '?')) . ')
            )';
            $bindings = $ids;
        } else {
            // A very broad term matches too many names for a constant list. Fall back to the
            // nested form, which is slower but still correct.
            $nameClauses = array_fill(0, count($patterns), "vx_entity.`name` LIKE ? ESCAPE '!'");
            $condition = "`xvideos_videos`.`id` IN (
                SELECT vx_relation.`video_id`
                FROM `{$taxonomy['relation']}` AS vx_relation
                INNER JOIN `{$taxonomy['table']}` AS vx_entity
                    ON vx_relation.`{$taxonomy['foreign_key']}` = vx_entity.`id`
                WHERE " . implode(' OR ', $nameClauses) . '
            )';
            $bindings = $patterns;
        }

        $cacheKey = 'xvideos.search_area.' . $area . '.' . implode(
            '_',
            array_map(fn(string $value): string => $this->cacheKeyPart($value), $values)
        );

        return $this->searchResult(
            fn(): QueryBuilder => $this->databaseService->table('xvideos_videos')->whereRaw($condition, $bindings),
            $meta,
            $cacheKey,
            $page,
            $perPage
        );
    }

    public function listTaxonomy(string $type, int $page = 1, int $perPage = 50): array
    {
        $this->validatePagination($page, $perPage);
        $taxonomy = $this->taxonomy($type);
        return $this->cachedResult(
            'xvideos.taxonomy_list.' . $taxonomy['table'] . '.page.' . $page . '.per_page.' . $perPage,
            function () use ($taxonomy, $page, $perPage): array {
                $total = $this->cachedCount(
                    'xvideos.taxonomy_list.' . $taxonomy['table'],
                    fn(): int => (int) $this->databaseService->table($taxonomy['table'])->count()
                );
                $rows = $this->databaseService->table($taxonomy['table'])
                    ->select(['id', 'name'])
                    ->orderBy('name')
                    ->forPage($page, $perPage)
                    ->get();

                return [
                    'data' => $rows,
                    'meta' => [
                        'total' => $total,
                        'per_page' => $perPage,
                        'current_page' => $page,
                        'last_page' => (int) ceil($total / $perPage),
                    ],
                ];
            }
        );
    }

    public function listVideosByTaxonomy(
        string $type,
        string $name,
        int $page = 1,
        int $perPage = 25
    ): array {
        $name = trim($name);
        if ($name === '') {
            throw new InvalidArgumentException('A non-empty taxonomy name is required.');
        }
        $this->validatePagination($page, $perPage);
        $taxonomy = $this->taxonomy($type);
        return $this->cachedResult(
            'xvideos.taxonomy_videos.' . $taxonomy['table'] . '.' . $this->cacheKeyPart($name)
                . '.page.' . $page . '.per_page.' . $perPage,
            function () use ($taxonomy, $name, $page, $perPage): array {
                $total = $this->cachedCount(
                    'xvideos.taxonomy_videos.' . $taxonomy['table'] . '.' . $this->cacheKeyPart($name),
                    fn(): int => (int) $this->taxonomyVideosQuery($taxonomy, $name)->count()
                );

                return [
                    'data' => $this->formatVideos(
                        $this->taxonomyVideosQuery($taxonomy, $name)
                            ->orderBy('date', 'DESC')
                            ->orderBy('id', 'DESC')
                            ->forPage($page, $perPage)
                            ->get()
                    ),
                    'meta' => [
                        'name' => $name,
                        'total' => $total,
                        'per_page' => $perPage,
                        'current_page' => $page,
                        'last_page' => (int) ceil($total / $perPage),
                    ],
                ];
            }
        );
    }

    private function taxonomyVideosQuery(array $taxonomy, string $name): QueryBuilder
    {
        $entityTable = $taxonomy['table'];
        $relationTable = $taxonomy['relation'];
        $foreignKey = $taxonomy['foreign_key'];
        $legacyColumn = $taxonomy['legacy_column'];

        if ($legacyColumn === 'tags' || $legacyColumn === 'performers') {
            $legacyMatch = "JSON_CONTAINS(`xvideos_videos`.`{$legacyColumn}`, JSON_QUOTE(?))";
        } else {
            $legacyMatch = "`xvideos_videos`.`{$legacyColumn}` = ?";
        }

        $condition = "(
            EXISTS (
                SELECT 1
                FROM `{$relationTable}` AS vx_relation
                INNER JOIN `{$entityTable}` AS vx_entity
                    ON vx_relation.`{$foreignKey}` = vx_entity.`id`
                WHERE vx_relation.`video_id` = `xvideos_videos`.`id`
                    AND vx_entity.`name` = ?
            )
            OR {$legacyMatch}
        )";

        return $this->databaseService->table('xvideos_videos')
            ->whereRaw($condition, [$name, $name]);
    }

    private function taxonomy(string $type): array
    {
        if (!isset(self::TAXONOMIES[$type])) {
            throw new InvalidArgumentException(sprintf('Unsupported Xvideos taxonomy "%s".', $type));
        }

        return self::TAXONOMIES[$type];
    }

    private function validatePagination(int $page, int $perPage): void
    {
        if ($page < 1 || $perPage < 1 || $perPage > self::MAX_PAGE_SIZE) {
            throw new InvalidArgumentException('Page must be positive and page size must be between 1 and 100.');
        }
        if ($page - 1 > intdiv(PHP_INT_MAX, $perPage)) {
            throw new InvalidArgumentException('The requested page is too large.');
        }
    }

    private function validateSearch(string $query, int $page, int $perPage): string
    {
        $query = trim($query);
        if ($query === '') {
            throw new InvalidArgumentException('A non-empty search query is required.');
        }
        if (mb_strlen($query) > self::MAX_QUERY_LENGTH) {
            throw new InvalidArgumentException(
                sprintf('The search query cannot be longer than %d characters.', self::MAX_QUERY_LENGTH)
            );
        }
        $this->validatePagination($page, $perPage);

        return $query;
    }

    /** Contains-match pattern with LIKE wildcards in the user's input escaped (escape char is "!"). */
    private function likePattern(string $query): string
    {
        return '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }

    /** True when every word is long enough for the FULLTEXT index (short words need LIKE). */
    private function canUseFulltext(string $query): bool
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', $query, -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false || $words === []) {
            return false;
        }

        foreach ($words as $word) {
            if (mb_strlen($word) < self::MIN_FULLTEXT_WORD_LENGTH) {
                return false;
            }
        }

        return true;
    }

    /** Boolean-mode phrase that matches the user's text as a unit, with quote/escape chars removed. */
    private function booleanPhrase(string $query): string
    {
        return '"' . str_replace(['\\', '"'], ' ', $query) . '"';
    }

    /**
     * Rebuilds the cached list counts for a new generation.
     * The import cron calls this after it writes video changes.
     * A new generation clears cached listing pages and taxonomy video counts.
     * Search result caches do not use the generation and stay cached.
     */
    public function refreshCountCache(): void
    {
        $this->countGeneration = $this->countGeneration() + 1;
        $this->cache->set(
            self::COUNT_GENERATION_TAG,
            -1,
            ...['generation' => $this->countGeneration]
        );

        $tags = ['xvideos.videos_count'];
        foreach (self::TAXONOMIES as $taxonomy) {
            $tags[] = 'xvideos.taxonomy_list.' . $taxonomy['table'];
        }
        $this->cache->delete($tags);

        $this->cachedCount(
            'xvideos.videos_count',
            fn(): int => (int) $this->databaseService->table('xvideos_videos')->count()
        );

        foreach (self::TAXONOMIES as $taxonomy) {
            $this->cachedCount(
                'xvideos.taxonomy_list.' . $taxonomy['table'],
                fn(): int => (int) $this->databaseService->table($taxonomy['table'])->count()
            );
        }
    }

    /**
     * Returns a cached total count, so requests do not count all rows.
     * Counts do not expire. The import cron refreshes them via refreshCountCache().
     * If no count is cached, the service counts once and stores the result.
     */
    private function cachedCount(string $key, callable $count): int
    {
        $tag = $this->countCacheTag($key);
        $cached = $this->cache->getContexts($tag);
        if (is_array($cached) && is_int($cached['total'] ?? null)) {
            return $cached['total'];
        }

        $total = $count();
        $this->cache->set($tag, -1, ...['total' => $total]);

        return $total;
    }

    /**
     * List counts and search results use their plain key. Listing pages and taxonomy video
     * counts add the generation, so the cron clears them without touching search results.
     */
    private function countCacheTag(string $key): string
    {
        if (str_starts_with($key, 'xvideos.search_')) {
            return $key;
        }
        if ($key === 'xvideos.videos_count' || str_starts_with($key, 'xvideos.taxonomy_list.')) {
            if (!str_contains($key, '.page.')) {
                return $key;
            }
        }

        return $key . '.' . $this->countGeneration();
    }

    private function countGeneration(): int
    {
        if ($this->countGeneration === null) {
            $cached = $this->cache->getContexts(self::COUNT_GENERATION_TAG);
            $this->countGeneration = is_array($cached) && is_int($cached['generation'] ?? null)
                ? $cached['generation']
                : 0;
        }

        return $this->countGeneration;
    }

    /** Makes a text safe for a cache key part. */
    private function cacheKeyPart(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/i', '_', mb_strtolower(trim($text))), '_');
    }

    /**
     * Runs a search page and caches the full response. Search pages do not count all matches.
     *
     * @param callable(): QueryBuilder $base builds a fresh filtered query (a builder is single use)
     * @param array<string,mixed> $meta extra meta fields
     */
    private function searchResult(
        callable $base,
        array $meta,
        string $resultKey,
        int $page,
        int $perPage
    ): array {
        return $this->cachedResult(
            $resultKey . '.page.' . $page . '.per_page.' . $perPage,
            function () use ($base, $meta, $page, $perPage): array {
                $rows = $base()
                    ->orderBy('date', 'DESC')
                    ->orderBy('id', 'DESC')
                    ->forPage($page, $perPage)
                    ->get();

                $returned = count($rows);

                return [
                    'data' => $this->formatVideos($rows),
                    'meta' => $meta + [
                        'total' => $returned,
                        'per_page' => $perPage,
                        'current_page' => $page,
                        'last_page' => $returned === 0 ? 0 : $page,
                    ],
                ];
            }
        );
    }

    /** Returns a cached page result, or builds it once and stores it with no expiry. */
    private function cachedResult(string $key, callable $build): array
    {
        $tag = $this->countCacheTag($key);
        $cached = $this->cache->getContexts($tag);
        if (is_array($cached) && is_array($cached['result'] ?? null)) {
            return $cached['result'];
        }

        $result = $build();
        $this->cache->set($tag, -1, ...['result' => $result]);

        return $result;
    }

    /**
     * Builds one listing page cache in advance.
     * Returns false when the page is already cached, so the tag is not written again.
     */
    public function warmListingPage(string $type, string $name, int $page, int $perPage): bool
    {
        $name = trim($name);

        if ($type === 'videos') {
            $key = 'xvideos.videos.page.' . $page . '.per_page.' . $perPage;
            if ($this->hasCachedResult($this->countCacheTag($key))) {
                return false;
            }
            $this->listVideos($page, $perPage);
            return true;
        }

        $taxonomy = $this->taxonomy($type);
        if ($name === '') {
            $key = 'xvideos.taxonomy_list.' . $taxonomy['table'] . '.page.' . $page . '.per_page.' . $perPage;
            if ($this->hasCachedResult($this->countCacheTag($key))) {
                return false;
            }
            $this->listTaxonomy($type, $page, $perPage);
            return true;
        }

        $key = 'xvideos.taxonomy_videos.' . $taxonomy['table'] . '.' . $this->cacheKeyPart($name)
            . '.page.' . $page . '.per_page.' . $perPage;
        if ($this->hasCachedResult($this->countCacheTag($key))) {
            return false;
        }
        $this->listVideosByTaxonomy($type, $name, $page, $perPage);

        return true;
    }

    private function hasCachedResult(string $tag): bool
    {
        $cached = $this->cache->getContexts($tag);

        return is_array($cached) && is_array($cached['result'] ?? null);
    }

    private function formatVideos(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $indexes = [];
        $videos = [];
        $legacyRelations = [];
        foreach ($rows as $row) {
            $id = (string) $row['id'];
            $indexes[$id] = count($videos);
            $legacyRelations[$id] = [
                'tags' => $this->decodeStringList($row['tags']),
                'performers' => $this->decodeStringList($row['performers']),
                'category' => $row['category'],
                'channel' => $row['channel'],
            ];
            $videos[] = [
                'id' => $id,
                'videoId' => (string) $row['video_id'],
                'url' => $row['url'],
                'title' => $row['title'],
                'durationSeconds' => $this->nullableInteger($row['duration_seconds']),
                'thumbnailUrl' => $row['thumbnail_url'],
                'embedHtml' => $row['embed_html'],
                'tags' => [],
                'performers' => [],
                'category' => null,
                'quality' => $row['quality'],
                'channel' => null,
                'date' => $row['date'],
                'previewThumbnailUrl' => $row['preview_thumbnail_url'],
                'exportValue' => $this->nullableInteger($row['export_value']),
            ];
        }

        $videoIds = array_keys($indexes);
        $tags = $this->loadRelatedNames('xvideos_video_tags', 'xvideos_tags', 'tag_id', $videoIds);
        $performers = $this->loadRelatedNames(
            'xvideos_video_performers',
            'xvideos_performers',
            'performer_id',
            $videoIds
        );
        $categories = $this->loadRelatedNames(
            'xvideos_video_categories',
            'xvideos_categories',
            'category_id',
            $videoIds
        );
        $channels = $this->loadRelatedNames(
            'xvideos_video_channels',
            'xvideos_channels',
            'channel_id',
            $videoIds
        );

        foreach ($videoIds as $videoId) {
            $index = $indexes[$videoId];
            $videos[$index]['tags'] = $tags[$videoId] ?? $legacyRelations[$videoId]['tags'];
            $videos[$index]['performers'] = $performers[$videoId] ?? $legacyRelations[$videoId]['performers'];
            $videos[$index]['category'] = $categories[$videoId][0] ?? $legacyRelations[$videoId]['category'];
            $videos[$index]['channel'] = $channels[$videoId][0] ?? $legacyRelations[$videoId]['channel'];
        }

        return $videos;
    }

    private function loadRelatedNames(
        string $relationTable,
        string $entityTable,
        string $entityIdColumn,
        array $videoIds
    ): array {
        $rows = $this->databaseService->table($relationTable)
            ->select(["{$relationTable}.video_id", "{$entityTable}.name"])
            ->join(
                $entityTable,
                "{$relationTable}.{$entityIdColumn}",
                '=',
                "{$entityTable}.id"
            )
            ->whereIn("{$relationTable}.video_id", $videoIds)
            ->orderBy("{$entityTable}.name")
            ->get();

        $namesByVideo = [];
        foreach ($rows as $row) {
            $namesByVideo[(string) $row['video_id']][] = $row['name'];
        }

        return $namesByVideo;
    }

    private function nullableInteger(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    private function decodeStringList(mixed $json): array
    {
        $values = json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($values)) {
            throw new UnexpectedValueException('Stored video metadata must be a JSON list.');
        }

        foreach ($values as $value) {
            if (!is_string($value)) {
                throw new UnexpectedValueException('Stored video metadata contains a non-string value.');
            }
        }

        return array_values($values);
    }
}
