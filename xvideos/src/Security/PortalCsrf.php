<?php

declare(strict_types=1);

namespace Simp\Pindrop\Modules\xvideos\src\Security;

use Symfony\Component\HttpFoundation\Request;

/**
 * Per-session CSRF token for the client portal forms.
 *
 * Works regardless of the framework-wide CSRF_TOKEN_SECRET setting, and is checked with
 * hash_equals(). The token lives in the session, which is cleared on logout and
 * rotated on login, so it does not survive a change of identity.
 */
final class PortalCsrf
{
    private const KEY = '_xvideos_portal_csrf';
    public const FIELD = '_token';

    /** Empty string when no session is available, in which case every POST is refused. */
    public static function token(): string
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return '';
        }

        if (empty($_SESSION[self::KEY]) || !is_string($_SESSION[self::KEY])) {
            $_SESSION[self::KEY] = bin2hex(random_bytes(32));
        }

        return $_SESSION[self::KEY];
    }

    public static function isValid(Request $request): bool
    {
        $expected = self::token();
        $given = $request->request->all()[self::FIELD] ?? '';

        return $expected !== '' && is_string($given) && hash_equals($expected, $given);
    }

    public static function rotate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            unset($_SESSION[self::KEY]);
        }
    }
}
