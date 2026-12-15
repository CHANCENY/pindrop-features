<?php

declare(strict_types=1);

namespace Simp\Pindrop\Modules\api_auth\src\Controller;

use Psr\Container\ContainerInterface;
use Simp\Pindrop\Controller\ControllerBase;
use Simp\Pindrop\Database\DatabasePermissionException;
use Simp\Pindrop\Entity\User\User;
use Simp\Pindrop\Modules\api_auth\src\Auth\ApiTokenUser;
use Simp\Pindrop\Modules\api_auth\src\Plugin\Events\EventsSubscriber;
use Simp\Pindrop\Modules\api_auth\src\Service\TokenManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Token management panel.
 *
 *   GET  /admin/api-tokens          list (?scope=all for super_admin)
 *   POST /admin/api-tokens/create   store: create a token, shows the plain token once
 *   POST /admin/api-tokens/revoke   revoke by id
 *   POST /admin/api-tokens/delete   delete by id
 *
 * Access rules (checked here because the route middleware also admits the "admin" role):
 *   - only super_admin and developer
 *   - never from a request authenticated by an API token, so a leaked token cannot mint more tokens
 *   - developers only ever touch their own tokens; super_admin may act on anyone's
 */
class TokenController extends ControllerBase
{
    private const array ALLOWED_ROLES = ['super_admin', 'developer'];
    private const string LIST_PATH = '/admin/api-tokens';
    private const string CSRF_KEY = '_api_auth_csrf';

    /** Whitelist: only these keys can ever be echoed back from the query string. */
    private const array STATUS_MESSAGES = [
        'revoked' => 'Token revoked. Requests using it are now rejected.',
        'deleted' => 'Token deleted.',
        'missing' => 'That token was not found, or it was already revoked.',
    ];

    public function __construct(private readonly TokenManager $tokens)
    {
        parent::__construct();
    }

    public static function create(ContainerInterface $container): static
    {
        return new self($container->get('api_auth.token_manager'));
    }

    public function index(Request $request, string $route_name, array $options): Response
    {
        if (($denied = $this->deny()) !== null) {
            return $denied;
        }

        $statusKey = (string) $request->query->get('status', '');

        return $this->page($request, [
            'status_message' => self::STATUS_MESSAGES[$statusKey] ?? null,
        ]);
    }

    public function store(Request $request, string $route_name, array $options): Response
    {
        if (($denied = $this->deny()) !== null) {
            return $denied;
        }

        if (!$this->validCsrf($request)) {
            return $this->page($request, ['error' => $this->csrfError()], 403);
        }

        $rawExpiry = (string) $request->request->get('expires_in_days', '');
        // Anything that is not plain digits becomes -1, which the manager rejects. This stops
        // garbage input from silently turning into 0, which means "never expires".
        $expiry = ctype_digit($rawExpiry) ? (int) $rawExpiry : -1;

        try {
            $created = $this->tokens->createToken(
                $this->user()->getId(),
                (string) $request->request->get('name', ''),
                $expiry
            );
        } catch (\InvalidArgumentException $e) {
            return $this->page($request, ['error' => $e->getMessage()], 422);
        } catch (DatabasePermissionException) {
            return $this->forbidden();
        }

        return $this->page($request, [
            'new_token' => $created['token'],
            'new_token_name' => $created['name'],
            'status_message' => 'Token created. Copy it now. It will not be shown again.',
        ]);
    }

    public function revoke(Request $request, string $route_name, array $options): Response
    {
        return $this->mutate($request, 'revoked');
    }

    public function delete(Request $request, string $route_name, array $options): Response
    {
        return $this->mutate($request, 'deleted');
    }

    // ── Internals ────────────────────────────────────────────────────────────

    private function mutate(Request $request, string $action): Response
    {
        if (($denied = $this->deny()) !== null) {
            return $denied;
        }

        if (!$this->validCsrf($request)) {
            return $this->page($request, ['error' => $this->csrfError()], 403);
        }

        $tokenId = (int) $request->request->get('id', 0);
        $actor = $this->user();
        $ownerId = $this->isSuperAdmin($actor) ? null : $actor->getId();

        try {
            $done = $tokenId > 0 && match ($action) {
                'revoked' => $this->tokens->revoke($tokenId, $ownerId, $actor->getId()),
                'deleted' => $this->tokens->delete($tokenId, $ownerId, $actor->getId()),
            };
        } catch (DatabasePermissionException) {
            return $this->forbidden();
        }

        $query = ['status' => $done ? $action : 'missing'];
        if ($this->isSuperAdmin($actor) && $request->request->get('scope') === 'all') {
            $query['scope'] = 'all';
        }

        return $this->redirect(self::LIST_PATH . '?' . http_build_query($query));
    }

    /**
     * @param array<string,mixed> $extra
     */
    private function page(Request $request, array $extra = [], int $status = 200): Response
    {
        $actor = $this->user();
        $isSuper = $this->isSuperAdmin($actor);
        $viewAll = $isSuper && $request->query->get('scope') === 'all';

        try {
            $tokens = $this->tokens->listTokens($viewAll ? null : $actor->getId());
        } catch (DatabasePermissionException) {
            return $this->forbidden();
        }

        $context = array_merge([
            'tokens' => $tokens,
            'view_all' => $viewAll,
            'can_view_all' => $isSuper,
            'csrf_token' => $this->csrfToken(),
            'expiry_options' => TokenManager::EXPIRY_OPTIONS,
            'api_header' => EventsSubscriber::API_HEADER,
            'max_tokens' => TokenManager::MAX_ACTIVE_TOKENS,
            'min_name' => TokenManager::MIN_NAME_LENGTH,
            'max_name' => TokenManager::MAX_NAME_LENGTH,
            'list_path' => self::LIST_PATH,
            'status_message' => null,
            'error' => null,
            'new_token' => null,
            'new_token_name' => null,
        ], $extra);

        // no-store: this response may contain a plain token and must never be cached.
        return $this->renderTwig('@api_auth/tokens.html.twig', $context, $status, [
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'Pragma' => 'no-cache',
        ]);
    }

    /** Returns a response when access must be refused, null when allowed. */
    private function deny(): ?Response
    {
        $current = \getAppContainer()->get('current_user');

        if ($current instanceof ApiTokenUser) {
            return $this->json([
                'error' => 'forbidden',
                'message' => 'Token management needs an interactive login, not an API token.',
            ], 403);
        }

        $user = $current?->getUser();
        if (!$user instanceof User || !in_array($user->getRole(), self::ALLOWED_ROLES, true)) {
            return $this->forbidden();
        }

        return null;
    }

    private function forbidden(): Response
    {
        return new Response('Access denied', 403, ['Cache-Control' => 'no-store']);
    }

    private function user(): User
    {
        return \getAppContainer()->get('current_user')->getUser();
    }

    private function isSuperAdmin(User $user): bool
    {
        return $user->getRole() === 'super_admin';
    }

    private function csrfError(): string
    {
        return 'Your form token is invalid or has expired. Reload the page and try again.';
    }

    /** Per-session CSRF token. Empty string when no session is available, in which case POSTs are refused. */
    private function csrfToken(): string
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return '';
        }

        if (empty($_SESSION[self::CSRF_KEY]) || !is_string($_SESSION[self::CSRF_KEY])) {
            $_SESSION[self::CSRF_KEY] = bin2hex(random_bytes(32));
        }

        return $_SESSION[self::CSRF_KEY];
    }

    private function validCsrf(Request $request): bool
    {
        $expected = $this->csrfToken();
        $given = (string) $request->request->get('_token', '');

        return $expected !== '' && hash_equals($expected, $given);
    }
}
