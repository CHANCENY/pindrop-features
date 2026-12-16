<?php

namespace Simp\Pindrop\Modules\xvideos\src\Service;

use Simp\Pindrop\Database\DatabaseService;
use UnexpectedValueException;

class Xvideos
{
    private array $lookupCache = [];

    public function __construct(protected DatabaseService $database_service)
    {
    }

    /**
     * Inserts or updates each video record atomically.
     */
    public function save(array $videos): int
    {
        if ($videos === []) {
            return 0;
        }

        $this->lookupCache = [];
        try {
            return $this->database_service->transaction(function () use ($videos): int {
                $table = $this->database_service->table('xvideos_videos');
                $saved = 0;

                foreach ($videos as $index => $video) {
                    if (!is_array($video)) {
                        throw new UnexpectedValueException(sprintf('Video record %d is not an object.', $index + 1));
                    }

                    $recordNumber = $index + 1;
                    $tags = $this->stringList($video, 'tags', $recordNumber);
                    $performers = $this->stringList($video, 'performers', $recordNumber);
                    $row = $this->mapVideo($video, $recordNumber, $tags, $performers);
                    $table->upsert($row);
                    $this->syncRelations(
                        $row['id'],
                        $tags,
                        $performers,
                        $row['category'],
                        $row['channel']
                    );
                    $saved++;
                }

                return $saved;
            });
        } finally {
            $this->lookupCache = [];
        }
    }

    private function mapVideo(array $video, int $recordNumber, array $tags, array $performers): array
    {
        $id = $this->stringValue($video, 'id', $recordNumber);
        $videoId = $this->stringValue($video, 'videoId', $recordNumber);
        if ($id === '' || $videoId === '') {
            throw new UnexpectedValueException(sprintf('Video record %d is missing an identifier.', $recordNumber));
        }

        return [
            'id' => $id,
            'video_id' => $videoId,
            'url' => $this->stringValue($video, 'url', $recordNumber),
            'title' => $this->stringValue($video, 'title', $recordNumber),
            'duration_seconds' => $this->nullableInteger($video, 'durationSeconds', $recordNumber),
            'thumbnail_url' => $this->nullableString($video, 'thumbnailUrl', $recordNumber),
            'embed_html' => $this->nullableString($video, 'embedHtml', $recordNumber),
            'tags' => $this->encodeStringList($tags),
            'performers' => $this->encodeStringList($performers),
            'category' => $this->nullableString($video, 'category', $recordNumber),
            'quality' => $this->nullableString($video, 'quality', $recordNumber),
            'channel' => $this->nullableString($video, 'channel', $recordNumber),
            'date' => $this->nullableString($video, 'date', $recordNumber),
            'preview_thumbnail_url' => $this->nullableString($video, 'previewThumbnailUrl', $recordNumber),
            'export_value' => $this->nullableInteger($video, 'exportValue', $recordNumber),
        ];
    }

    private function stringValue(array $video, string $key, int $recordNumber): string
    {
        $value = $video[$key] ?? null;
        if (!is_string($value)) {
            throw new UnexpectedValueException(sprintf(
                'Video record %d has an invalid "%s" value.',
                $recordNumber,
                $key
            ));
        }

        return $value;
    }

    private function nullableString(array $video, string $key, int $recordNumber): ?string
    {
        $value = $video[$key] ?? null;
        if ($value !== null && !is_string($value)) {
            throw new UnexpectedValueException(sprintf(
                'Video record %d has an invalid "%s" value.',
                $recordNumber,
                $key
            ));
        }

        return $value;
    }

    private function nullableInteger(array $video, string $key, int $recordNumber): ?int
    {
        $value = $video[$key] ?? null;
        if ($value !== null && !is_int($value)) {
            throw new UnexpectedValueException(sprintf(
                'Video record %d has an invalid "%s" value.',
                $recordNumber,
                $key
            ));
        }

        return $value;
    }

    private function stringList(array $video, string $key, int $recordNumber): array
    {
        $values = $video[$key] ?? [];
        if (!is_array($values)) {
            throw new UnexpectedValueException(sprintf(
                'Video record %d has an invalid "%s" list.',
                $recordNumber,
                $key
            ));
        }

        foreach ($values as $value) {
            if (!is_string($value)) {
                throw new UnexpectedValueException(sprintf(
                    'Video record %d has a non-string value in "%s".',
                    $recordNumber,
                    $key
                ));
            }
        }

        return $values;
    }

    private function encodeStringList(array $values): string
    {
        return json_encode($values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function syncRelations(
        string $videoId,
        array $tags,
        array $performers,
        ?string $category,
        ?string $channel
    ): void {
        $relations = [
            'xvideos_video_tags',
            'xvideos_video_performers',
            'xvideos_video_categories',
            'xvideos_video_channels',
        ];

        foreach ($relations as $relationTable) {
            $this->database_service->table($relationTable)
                ->where('video_id', '=', $videoId)
                ->delete();
        }

        foreach (array_unique(array_map('trim', $tags)) as $tag) {
            if ($tag === '') {
                continue;
            }

            $this->database_service->table('xvideos_video_tags')->insertIgnore([
                'video_id' => $videoId,
                'tag_id' => $this->lookupId('xvideos_tags', $tag),
            ]);
        }

        foreach (array_unique(array_map('trim', $performers)) as $performer) {
            if ($performer === '') {
                continue;
            }

            $this->database_service->table('xvideos_video_performers')->insertIgnore([
                'video_id' => $videoId,
                'performer_id' => $this->lookupId('xvideos_performers', $performer),
            ]);
        }

        if ($category !== null && trim($category) !== '') {
            $this->database_service->table('xvideos_video_categories')->insert([
                'video_id' => $videoId,
                'category_id' => $this->lookupId('xvideos_categories', trim($category)),
            ]);
        }

        if ($channel !== null && trim($channel) !== '') {
            $this->database_service->table('xvideos_video_channels')->insert([
                'video_id' => $videoId,
                'channel_id' => $this->lookupId('xvideos_channels', trim($channel)),
            ]);
        }
    }

    private function lookupId(string $table, string $name): int
    {
        if (isset($this->lookupCache[$table][$name])) {
            return $this->lookupCache[$table][$name];
        }

        $this->database_service->table($table)->upsert(['name' => $name], ['name']);

        $record = $this->database_service->table($table)
            ->select(['id'])
            ->where('name', '=', $name)
            ->first();

        if ($record === null) {
            throw new UnexpectedValueException(sprintf('Could not resolve "%s" in table "%s".', $name, $table));
        }

        return $this->lookupCache[$table][$name] = (int) $record['id'];
    }
}
