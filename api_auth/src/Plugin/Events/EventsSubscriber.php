<?php

namespace Simp\Pindrop\Modules\api_auth\src\Plugin\Events;

use Simp\Pindrop\Entity\User\CurrentUser;
use Simp\Pindrop\Events\EventEmitter;
use Simp\Pindrop\Events\EventsSubscriberInterface;
use Simp\Pindrop\Events\SystemEvents\Events;
use Simp\Pindrop\Modules\api_auth\src\Auth\ApiTokenUser;
use Simp\Pindrop\Modules\api_auth\src\Auth\BearerToken;
use Simp\Pindrop\Modules\api_auth\src\Service\TokenManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Authenticates REST API requests with a bearer token.
 *
 * A request is an API request ONLY when it carries the marker header below. Without it this
 * subscriber does nothing at all, so normal browser traffic (sessions, forms, CSRF) is untouched.
 *
 * For an API request:
 *   1. "Authorization: Bearer <token>" is required, otherwise 401.
 *   2. The token must exist, not be revoked, not be expired, and belong to an active user,
 *      otherwise 401.
 *   3. On success the token's owner becomes the request's current user, so route permissions,
 *      controllers and the database permission guard all act as that user.
 *
 * Example:
 *   curl -H "X-Pindrop-API: 1" -H "Authorization: Bearer pdt_..." https://example.com/some/endpoint
 */
class EventsSubscriber implements EventsSubscriberInterface
{
    /** Mandatory marker header. Its value must be 1 or true. */
    public const string API_HEADER = 'X-Pindrop-API';

    private const string REALM = 'pindrop-api';

    /** @var (callable(): void)|null Replaced in tests so the process is not killed. */
    private $terminator = null;

    public function getSubscribedEvents(): array
    {
        return [
            Events::REQUEST_RECEIVED => $this->onRequestReceived(...),
            Events::USER_DELETED => $this->onUserDeleted(...),
        ];
    }

    public function setTerminator(?callable $terminator): void
    {
        $this->terminator = $terminator;
    }

    public static function isApiRequest(Request $request): bool
    {
        $value = strtolower(trim((string) $request->headers->get(self::API_HEADER, '')));

        return $value === '1' || $value === 'true';
    }

    public function onRequestReceived(EventEmitter $event): void
    {
        $request = $event->request;
        if (!$request instanceof Request || !self::isApiRequest($request)) {
            return;
        }

        $token = BearerToken::fromAuthorizationHeader($request->headers->get('Authorization'));
        if ($token === null) {
            $this->reject($request, 'missing_token', 'A bearer token is required: Authorization: Bearer <token>.');
            return;
        }

        $manager = $this->tokenManager();
        $result = $manager->authenticate($token, $request->getClientIp());
        if ($result === null) {
            $this->reject($request, 'invalid_token', 'The access token is invalid, expired or revoked.');
            return;
        }

        $container = \getAppContainer();
        $apiUser = new ApiTokenUser(
            $container->get('database'),
            $container->get('logger'),
            $result['user'],
            (int) $result['token']['id']
        );

        // Make the token's owner the current user for everything that runs after this event.
        $container->set('current_user', $apiUser);
        $container->set(CurrentUser::class, $apiUser);

        $request->attributes->set('api_auth.token_id', $apiUser->getTokenId());
        $request->attributes->set('api_auth.user_id', $apiUser->getUserId());

        // CSRF protects ambient credentials (cookies) that a browser attaches on its own. A bearer
        // token is not ambient, and we only reach this line after validating one, so mark the request
        // as AJAX-style, which is what the router's CSRF check exempts. Without this every API POST
        // would fail with "Missing CSRF token".
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
    }

    public function onUserDeleted(EventEmitter $event): void
    {
        $uid = $event->uid;
        if (!is_numeric($uid) || (int) $uid <= 0) {
            return;
        }

        try {
            $this->tokenManager()->purgeForUser((int) $uid);
        } catch (\Throwable $e) {
            // Never block a user deletion because token cleanup failed. Orphans cannot authenticate.
            \error_log('[api_auth] Could not purge tokens for deleted user ' . (int) $uid . ': ' . $e->getMessage());
        }
    }

    private function tokenManager(): TokenManager
    {
        $container = \getAppContainer();

        return $container->has('api_auth.token_manager')
            ? $container->get('api_auth.token_manager')
            : new TokenManager($container->get('database'), $container->get('logger'));
    }

    /** Send a 401 and stop the request. Never includes the presented token in the output or log. */
    private function reject(Request $request, string $error, string $message): void
    {
        try {
            \getAppContainer()->get('logger')->warning('API request rejected', [
                'reason' => $error,
                'ip' => $request->getClientIp(),
                'method' => $request->getMethod(),
                'path' => $request->getPathInfo(),
            ]);
        } catch (\Throwable) {
            // Logging must not change the outcome.
        }

        $response = $this->rejection($request, $error, $message);

        $response->send();

        if ($this->terminator !== null) {
            ($this->terminator)();
            return;
        }

        exit;
    }

    /** Build the 401 response. Separate from sending so it can be inspected without terminating. */
    private function rejection(Request $request, string $error, string $message): JsonResponse
    {
        // RFC 6750: no error code when credentials are absent, "invalid_token" when they are bad.
        $challenge = 'Bearer realm="' . self::REALM . '"';
        if ($error === 'invalid_token') {
            $challenge .= ', error="invalid_token"';
        }

        $response = new JsonResponse(['error' => $error, 'message' => $message], 401, [
            'WWW-Authenticate' => $challenge,
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);

        // Mirror the router's CORS behaviour so browser clients can read the 401.
        $origin = $request->headers->get('Origin');
        $apiSupport = filter_var($_ENV['API_SUPPORT'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($apiSupport && $origin !== null && $origin !== '') {
            $response->headers->set('Access-Control-Allow-Origin', $origin);
            $response->headers->set('Vary', 'Origin');
        }

        return $response;
    }
}
