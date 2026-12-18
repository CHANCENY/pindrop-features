<?php

declare(strict_types=1);

namespace Simp\Pindrop\Modules\api_auth\src\Service;

use InvalidArgumentException;
use Simp\Pindrop\Database\DatabasePermissionGuard;
use Simp\Pindrop\Database\DatabaseService;
use Simp\Pindrop\Entity\User\User;
use Simp\Pindrop\Logger\LoggerInterface;
use Simp\Pindrop\Modules\api_auth\src\Auth\BearerToken;
use Throwable;

/**
 * Data access and rules for API tokens.
 *
 * Two kinds of caller:
 *  - The management panel (createToken/listTokens/revoke/delete) runs through the normal
 *    DatabasePermissionGuard, so the db.api_tokens.full permission applies. Every query is
 *    additionally scoped to an owner id unless the caller passes null (super_admin only).
 *  - The authenticator (authenticate/purgeForUser) runs before any user is known, so it
 *    deliberately runs as system context via asSystem().
 */
final class TokenManager
{
    public const string TABLE = 'api_tokens';
    public const string PLUGIN = 'api_auth';

    /** Allowed lifetimes in days. 0 means "never expires". */
    public const array EXPIRY_OPTIONS = [7, 30, 90, 365, 0];

    public const int MIN_NAME_LENGTH = 3;
    public const int MAX_NAME_LENGTH = 100;

    /** Maximum non-revoked tokens per user. */
    public const int MAX_ACTIVE_TOKENS = 25;

    /** last_used_at is only rewritten when older than this, so a request does not cost a write. */
    private const int LAST_USED_RESOLUTION_SECONDS = 60;

    private const array LIST_COLUMNS = [
        'id', 'user_id', 'name', 'token_prefix', 'created_at',
        'expires_at', 'last_used_at', 'last_used_ip', 'revoked_at', 'revoked_by',
    ];

    public function __construct(
        private readonly DatabaseService $db,
        private readonly LoggerInterface $logger
    ) {
    }

    // ── Management ───────────────────────────────────────────────────────────

    /**
     * Create a token for a user.
     *
     * @return array{id:int, token:string, prefix:string, name:string, expires_at:?string}
     *         "token" is the only copy of the plain token and must be shown once, never stored.
     *
     * @throws InvalidArgumentException with a message that is safe to show to the user.
     */
    public function createToken(int $userId, string $name, int $expiresInDays): array
    {
        $name = $this->normaliseName($name);

        if (!in_array($expiresInDays, self::EXPIRY_OPTIONS, true)) {
            throw new InvalidArgumentException('Choose one of the listed expiry options.');
        }

        $active = $this->db->table(self::TABLE, self::PLUGIN)
            ->where('user_id', '=', $userId)
            ->whereNull('revoked_at')
            ->count();

        if ($active >= self::MAX_ACTIVE_TOKENS) {
            throw new InvalidArgumentException(
                'You have reached the limit of ' . self::MAX_ACTIVE_TOKENS . ' tokens. Revoke or delete one first.'
            );
        }

        $token = BearerToken::generate();
        $expiresAt = $expiresInDays === 0
            ? null
            : date('Y-m-d H:i:s', strtotime("+{$expiresInDays} days"));

        $id = $this->db->table(self::TABLE, self::PLUGIN)->insert([
            'user_id' => $userId,
            'name' => $name,
            'token_prefix' => BearerToken::displayPrefix($token),
            'token_hash' => BearerToken::hash($token),
            'created_at' => date('Y-m-d H:i:s'),
            'expires_at' => $expiresAt,
        ]);

        $this->logger->info('API token created', [
            'token_id' => $id,
            'user_id' => $userId,
        ]);

        return [
            'id' => $id,
            'token' => $token,
            'prefix' => BearerToken::displayPrefix($token),
            'name' => $name,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * List tokens, newest first. Never returns the token hash.
     *
     * @param int|null $ownerId Restrict to one user. Null lists every user's tokens (super_admin only).
     * @return list<array<string,mixed>> Rows with an added "status" (active|revoked|expired) and,
     *         when $ownerId is null, an "owner" label.
     */
    public function listTokens(?int $ownerId): array
    {
        $query = $this->db->table(self::TABLE, self::PLUGIN)->select(self::LIST_COLUMNS);
        if ($ownerId !== null) {
            $query->where('user_id', '=', $ownerId);
        }
        $rows = $query->latest('created_at')->get();

        $owners = $ownerId === null ? $this->ownerLabels($rows) : [];

        foreach ($rows as &$row) {
            $row['status'] = self::statusOf($row);
            if ($ownerId === null) {
                $row['owner'] = $owners[(int) $row['user_id']] ?? ('user #' . $row['user_id']);
            }
        }
        unset($row);

        return array_values($rows);
    }

    /**
     * Revoke a token. It stays listed (for audit) but stops authenticating immediately.
     *
     * @param int|null $ownerId Only revoke if the token belongs to this user. Null = any (super_admin).
     */
    public function revoke(int $tokenId, ?int $ownerId, int $actorId): bool
    {
        $query = $this->db->table(self::TABLE, self::PLUGIN)
            ->where('id', '=', $tokenId)
            ->whereNull('revoked_at');
        if ($ownerId !== null) {
            $query->where('user_id', '=', $ownerId);
        }

        $revoked = $query->update([
            'revoked_at' => date('Y-m-d H:i:s'),
            'revoked_by' => $actorId,
        ]) > 0;

        if ($revoked) {
            $this->logger->info('API token revoked', ['token_id' => $tokenId, 'by_user_id' => $actorId]);
        }

        return $revoked;
    }

    /**
     * Permanently delete a token.
     *
     * @param int|null $ownerId Only delete if the token belongs to this user. Null = any (super_admin).
     */
    public function delete(int $tokenId, ?int $ownerId, int $actorId): bool
    {
        $query = $this->db->table(self::TABLE, self::PLUGIN)->where('id', '=', $tokenId);
        if ($ownerId !== null) {
            $query->where('user_id', '=', $ownerId);
        }

        $deleted = $query->delete() > 0;

        if ($deleted) {
            $this->logger->info('API token deleted', ['token_id' => $tokenId, 'by_user_id' => $actorId]);
        }

        return $deleted;
    }

    // ── Authentication (system context) ──────────────────────────────────────

    /**
     * Validate a presented bearer token.
     *
     * Fails closed: any problem, including a database error, returns null. The reason is
     * deliberately not exposed so callers cannot be used to probe which tokens exist.
     *
     * @return array{token:array<string,mixed>, user:User}|null
     */
    public function authenticate(string $token, ?string $ip): ?array
    {
        if (!BearerToken::isWellFormed($token)) {
            return null;
        }

        $hash = BearerToken::hash($token);

        try {
            return $this->asSystem(function () use ($hash, $ip): ?array {
                $row = $this->db->table(self::TABLE, self::PLUGIN)
                    ->where('token_hash', '=', $hash)
                    ->first();

                if ($row === null || !hash_equals((string) $row['token_hash'], $hash)) {
                    return null;
                }

                if (self::statusOf($row) !== 'active') {
                    return null;
                }

                $user = User::loadById((int) $row['user_id'], $this->db);
                if ($user === null || $user->getDeletedAt() !== null || !$user->canLogin()) {
                    return null;
                }

                $this->touch($row, $ip);

                return ['token' => $row, 'user' => $user];
            });
        } catch (Throwable $e) {
            $this->logger->error('API token authentication failed unexpectedly', [
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /** Remove every token of a user, e.g. after the user is deleted. */
    public function purgeForUser(int $userId): int
    {
        return $this->asSystem(
            fn(): int => $this->db->table(self::TABLE, self::PLUGIN)->where('user_id', '=', $userId)->delete()
        );
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * Run a callable with the database permission guard bypassed.
     *
     * DatabaseService::withoutPermissions() cannot be used here: it detaches the guard, and
     * DatabaseService::table() then refuses to build a query without one. The guard's own bypass
     * flag does the same job while leaving the guard attached. Never nest calls to this method.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function asSystem(callable $callback): mixed
    {
        DatabasePermissionGuard::bypass(true);
        try {
            return $callback();
        } finally {
            DatabasePermissionGuard::bypass(false);
        }
    }

    /** @param array<string,mixed> $row */
    public static function statusOf(array $row): string
    {
        if (!empty($row['revoked_at'])) {
            return 'revoked';
        }

        if (!empty($row['expires_at'])) {
            $expires = strtotime((string) $row['expires_at']);
            if ($expires === false || $expires <= time()) {
                return 'expired';
            }
        }

        return 'active';
    }

    private function normaliseName(string $name): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name) ?? '';
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');

        $length = mb_strlen($name);
        if ($length < self::MIN_NAME_LENGTH || $length > self::MAX_NAME_LENGTH) {
            throw new InvalidArgumentException(sprintf(
                'Give the token a name between %d and %d characters.',
                self::MIN_NAME_LENGTH,
                self::MAX_NAME_LENGTH
            ));
        }

        return $name;
    }

    /** @param array<string,mixed> $row */
    private function touch(array $row, ?string $ip): void
    {
        try {
            $last = empty($row['last_used_at']) ? 0 : (int) strtotime((string) $row['last_used_at']);
            if (time() - $last < self::LAST_USED_RESOLUTION_SECONDS) {
                return;
            }

            $this->db->table(self::TABLE, self::PLUGIN)
                ->where('id', '=', (int) $row['id'])
                ->update([
                    'last_used_at' => date('Y-m-d H:i:s'),
                    'last_used_ip' => $ip === null ? null : substr($ip, 0, 45),
                ]);
        } catch (Throwable $e) {
            // Bookkeeping must never fail an otherwise valid request.
            $this->logger->warning('Could not update API token last_used_at', ['error' => $e->getMessage()]);
        }
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,string> user id => "username (email)"
     */
    private function ownerLabels(array $rows): array
    {
        $ids = array_values(array_unique(array_map(static fn(array $r): int => (int) $r['user_id'], $rows)));
        if ($ids === []) {
            return [];
        }

        $labels = [];
        foreach ($this->db->table('users')->select(['id', 'username', 'email'])->whereIn('id', $ids)->get() as $user) {
            $labels[(int) $user['id']] = $user['username'] . ' (' . $user['email'] . ')';
        }

        return $labels;
    }
}
