<?php

declare(strict_types=1);

namespace Simp\Pindrop\Modules\sunnify_downloader\src\services;

use InvalidArgumentException;
use Simp\Pindrop\Database\DatabaseService;

/**
 * Queue storage for sunnify_links. Uses only DatabaseService::table().
 */
class SunnifyLinks
{
    private const TABLE = 'sunnify_links';

    /** music_cron's inbox: finished album folders are delivered here. */
    public const DEFAULT_LOCAL_PATH = 'sites/default/files/music/albums/untrace';

    /** Attempts before a link is parked as 'failed'. */
    public const MAX_ATTEMPTS = 3;

    /** A 'downloading' row untouched for this long is assumed crashed. */
    public const STALE_AFTER_MINUTES = 360;

    public function __construct(protected DatabaseService $database)
    {
    }

    // ------------------------------------------------------------------
    // Validation / helpers
    // ------------------------------------------------------------------

    /** Sunnify supports playlist, album and track links (not artist pages). */
    public static function validateUrl(string $url): string
    {
        $url = trim($url);
        $ok = preg_match(
            '#^https://open\.spotify\.com/(?:intl-[a-z]{2}(?:-[A-Za-z]{2})?/)?(track|album|playlist)/[A-Za-z0-9]{10,40}(?:\?[^\s]*)?$#',
            $url
        ) === 1;

        if (!$ok) {
            throw new InvalidArgumentException(
                'Link must be an open.spotify.com track, album or playlist URL (artist pages are not supported).'
            );
        }
        return $url;
    }

    /** Safe single path segment from a free-text label. */
    public static function folderName(string $name): string
    {
        $name = preg_replace('/[^\p{L}\p{N} _().&\'-]+/u', '_', $name) ?? '';
        $name = trim($name, " ._");
        $name = mb_substr($name, 0, 120);
        return $name !== '' ? $name : 'Sunnify Download';
    }

    // ------------------------------------------------------------------
    // CRUD
    // ------------------------------------------------------------------

    /** @throws InvalidArgumentException on bad input or duplicate link */
    public function add(string $url, string $localPath, string $name): int
    {
        $url = self::validateUrl($url);
        $localPath = trim($localPath) ?: self::DEFAULT_LOCAL_PATH;
        PathGuard::resolve($localPath);
        $name = trim($name) ?: $url;

        if ($this->database->table(self::TABLE)->where('link', '=', $url)->exists()) {
            throw new InvalidArgumentException('That link is already in the queue.');
        }

        return (int) $this->database->table(self::TABLE)->insert([
            'link'       => $url,
            'local_path' => $localPath,
            'name'       => mb_substr($name, 0, 500),
        ]);
    }

    public function all(): array
    {
        return $this->database->table(self::TABLE)->orderBy('id', 'DESC')->get();
    }

    public function find(int $id): ?array
    {
        return $this->database->table(self::TABLE)->where('id', '=', $id)->first();
    }

    public function delete(int $id): int
    {
        return (int) $this->database->table(self::TABLE)->where('id', '=', $id)->delete();
    }

    /** @throws InvalidArgumentException */
    public function edit(int $id, array $data): int
    {
        $update = [];

        if (isset($data['link'])) {
            $update['link'] = self::validateUrl((string) $data['link']);
        }
        if (isset($data['local_path'])) {
            PathGuard::resolve((string) $data['local_path']);
            $update['local_path'] = trim((string) $data['local_path']);
        }
        if (isset($data['name'])) {
            $update['name'] = mb_substr(trim((string) $data['name']), 0, 500);
        }
        if (isset($data['status']) && in_array($data['status'], ['pending', 'downloading', 'completed', 'failed'], true)) {
            $update['status'] = $data['status'];
        }

        if (empty($update)) {
            return 0;
        }
        return (int) $this->database->table(self::TABLE)->where('id', '=', $id)->update($update);
    }

    /** Put a finished/failed link back in the queue with a fresh attempt budget. */
    public function requeue(int $id): int
    {
        return (int) $this->database->table(self::TABLE)->where('id', '=', $id)->update([
            'status'      => 'pending',
            'attempts'    => 0,
            'last_error'  => null,
            'finished_at' => null,
        ]);
    }

    // ------------------------------------------------------------------
    // Worker API (cron subscriber / CLI)
    // ------------------------------------------------------------------

    /** Crashed 'downloading' rows go back to 'pending' (or 'failed' if out of attempts). */
    public function recoverStale(): int
    {
        $cutoff = date('Y-m-d H:i:s', time() - self::STALE_AFTER_MINUTES * 60);
        $stale = $this->database->table(self::TABLE)
            ->where('status', '=', 'downloading')
            ->where('updated_at', '<', $cutoff)
            ->get();

        foreach ($stale as $row) {
            $exhausted = (int) $row['attempts'] >= self::MAX_ATTEMPTS;
            $this->database->table(self::TABLE)->where('id', '=', (int) $row['id'])->update([
                'status'     => $exhausted ? 'failed' : 'pending',
                'last_error' => 'Run interrupted (no completion recorded within ' . self::STALE_AFTER_MINUTES . ' minutes).',
            ]);
        }

        return count($stale);
    }

    public function nextPending(int $limit = 1): array
    {
        return $this->database->table(self::TABLE)
            ->where('status', '=', 'pending')
            ->orderBy('id', 'ASC')
            ->limit($limit)
            ->get();
    }

    /**
     * Atomically claim a pending link: the UPDATE is conditional on
     * status = 'pending', so overlapping runs can't both take it.
     */
    public function claim(int $id): bool
    {
        $row = $this->find($id);
        if (!$row || $row['status'] !== 'pending') {
            return false;
        }

        $affected = $this->database->table(self::TABLE)
            ->where('id', '=', $id)
            ->where('status', '=', 'pending')
            ->update([
                'status'      => 'downloading',
                'attempts'    => (int) $row['attempts'] + 1,
                'started_at'  => date('Y-m-d H:i:s'),
                'finished_at' => null,
            ]);

        return (int) $affected > 0;
    }

    public function attemptsExhausted(int $id): bool
    {
        $row = $this->find($id);
        return !$row || (int) $row['attempts'] >= self::MAX_ATTEMPTS;
    }

    public function markCompleted(int $id, int $filesCount, ?string $note = null): void
    {
        $this->database->table(self::TABLE)->where('id', '=', $id)->update([
            'status'      => 'completed',
            'files_count' => $filesCount,
            'last_error'  => $note,
            'finished_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Record a failed attempt: back to 'pending' while attempts remain,
     * otherwise 'failed'. $fatal skips the retries (e.g. invalid URL).
     *
     * @return string the status the link ended up in
     */
    public function markAttemptFailed(int $id, string $error, bool $fatal = false): string
    {
        $status = ($fatal || $this->attemptsExhausted($id)) ? 'failed' : 'pending';

        $this->database->table(self::TABLE)->where('id', '=', $id)->update([
            'status'      => $status,
            'last_error'  => mb_substr($error, 0, 4000),
            'finished_at' => date('Y-m-d H:i:s'),
        ]);

        return $status;
    }

    public function clearAll() 
    {
        return $this->database->table(self::TABLE)->delete();
    }
}
