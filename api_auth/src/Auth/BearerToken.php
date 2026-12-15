<?php

declare(strict_types=1);

namespace Simp\Pindrop\Modules\api_auth\src\Auth;

/**
 * Pure helpers for API bearer tokens (RFC 6750). No framework dependencies.
 *
 * Token format:  pdt_<43 base64url chars>   (256 bits from random_bytes)
 *
 * Only the SHA-256 hash of a token is ever stored. A plain hash is the accepted
 * approach here because the tokens are high-entropy random values, not passwords,
 * so a slow KDF adds nothing and would make every API request expensive.
 */
final class BearerToken
{
    public const string PREFIX = 'pdt_';

    /** Length of the stored, display-only prefix, e.g. "pdt_Ab12Cd34". */
    public const int DISPLAY_PREFIX_LENGTH = 12;

    private const string PATTERN = '/^pdt_[A-Za-z0-9_-]{43}$/D';

    /** Reject absurd header values before running any regex on them. */
    private const int MAX_HEADER_LENGTH = 512;

    public static function generate(): string
    {
        return self::PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function isWellFormed(string $token): bool
    {
        return preg_match(self::PATTERN, $token) === 1;
    }

    public static function displayPrefix(string $token): string
    {
        return substr($token, 0, self::DISPLAY_PREFIX_LENGTH);
    }

    /**
     * Extract the token from an "Authorization: Bearer <token>" header value.
     * Returns null for a missing header, another scheme, or a malformed value.
     */
    public static function fromAuthorizationHeader(?string $header): ?string
    {
        if ($header === null) {
            return null;
        }

        $header = trim($header);
        if ($header === '' || strlen($header) > self::MAX_HEADER_LENGTH) {
            return null;
        }

        if (preg_match('/^Bearer[ \t]+(\S+)$/i', $header, $matches) !== 1) {
            return null;
        }
        
        return $matches[1];
    }
}
