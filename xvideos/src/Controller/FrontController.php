<?php

declare(strict_types=1);

namespace Simp\Pindrop\Modules\xvideos\src\Controller;

use DateTime;
use Psr\Container\ContainerInterface;
use Simp\Pindrop\Controller\ControllerBase;
use Simp\Pindrop\Database\DatabasePermissionException;
use Simp\Pindrop\Entity\User\User;
use Simp\Pindrop\Events\SystemEvents\Events;
use Simp\Pindrop\Modules\api_auth\src\Auth\ApiTokenUser;
use Simp\Pindrop\Modules\api_auth\src\Plugin\Events\EventsSubscriber;
use Simp\Pindrop\Modules\api_auth\src\Service\TokenManager;
use Simp\Pindrop\Modules\xvideos\src\Security\FileRateLimiter;
use Simp\Pindrop\Modules\xvideos\src\Security\PortalCsrf;
use Simp\Pindrop\Modules\xvideos\src\Service\ClientAccountService;
use Simp\Pindrop\Modules\xvideos\src\Service\ValidationException;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public website for API clients, mounted under /portal.
 *
 *   GET        /portal                          landing page
 *   GET        /portal/about                    about us
 *   GET, POST  /portal/support                  support form (emailed to SUPPORT_EMAIL)
 *   GET, POST  /portal/register                 create an account (email verification required)
 *   GET        /portal/verify/[token]           confirm the email address
 *   GET, POST  /portal/login                    sign in
 *   POST       /portal/logout                   sign out
 *   GET        /portal/keys                     API keys panel
 *   POST       /portal/keys/{create,revoke,delete}
 *
 * Everything that changes state is POST with a CSRF token, and the keys panel is only reachable by
 * a signed-in client (role "developer") using a normal browser session, never an API key.
 */
class FrontController extends ControllerBase
{
    private const string BASE = '/portal';
    private const string KEYS_PATH = '/portal/keys';
    private const int RATE_WINDOW = 600;

    private const array SECURITY_HEADERS = [
        'X-Frame-Options' => 'DENY',
        'Content-Security-Policy' => "frame-ancestors 'none'",
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'same-origin',
    ];

    private const array SUPPORT_TOPICS = [
        'general' => 'General question',
        'api' => 'Problem with the API',
        'account' => 'My account or sign-in',
        'billing' => 'Billing',
        'removal' => 'Data removal or abuse report',
    ];

    /** Query-string keys that may select a fixed banner. Anything else is ignored, never echoed. */
    private const array LOGIN_MESSAGES = [
        'registered' => 'Check your inbox for the verification link, then sign in.',
        'verified' => 'Your email is verified. You can sign in now.',
        'login_required' => 'Please sign in to continue.',
        'logged_out' => 'You have been signed out.',
    ];

    private const array KEYS_MESSAGES = [
        'revoked' => 'Key revoked. Requests using it are now rejected.',
        'deleted' => 'Key deleted.',
        'missing' => 'That key was not found, or it was already revoked.',
    ];

    /** Shown on the landing page and the keys panel. */
    public const array ENDPOINTS = [
        ['GET', '/api/xvideos/videos', 'List videos, newest first'],
        ['GET', '/api/xvideos/videos/{video_id}', 'One video by its video id'],
        ['GET', '/api/xvideos/search?q=', 'Search videos by title'],
        ['GET', '/api/xvideos/search/tags?q=', 'Videos with a tag matching the text'],
        ['GET', '/api/xvideos/search/performers?q=', 'Videos with a matching performer'],
        ['GET', '/api/xvideos/search/categories?q=', 'Videos in a matching category'],
        ['GET', '/api/xvideos/search/channels?q=', 'Videos from a matching channel'],
        ['GET', '/api/xvideos/tags', 'List tags (also /performers, /categories, /channels)'],
        ['GET', '/api/xvideos/tags/{name}/videos', 'Videos for one exact tag (same for the other areas)'],
    ];

    public function __construct(
        private readonly ClientAccountService $accounts,
        private readonly FileRateLimiter $limiter
    ) {
        parent::__construct();
    }

    public static function create(ContainerInterface $container): static
    {
        return new self($container->get('xvideos.client_accounts'), new FileRateLimiter());
    }

    // ── Public pages ─────────────────────────────────────────────────────────

    public function landing(Request $request, string $route_name, array $options): Response
    {
        return $this->page('landing.html.twig', [
            'page_title' => 'Video metadata API',
            'endpoints' => self::ENDPOINTS,
        ]);
    }

    public function about(Request $request, string $route_name, array $options): Response
    {
        return $this->page('about.html.twig', ['page_title' => 'About us']);
    }

    public function support(Request $request, string $route_name, array $options): Response
    {
        $client = $this->clientUser();
        $form = [
            'name' => $client?->getUsername() ?? '',
            'email' => $client?->getEmail() ?? '',
            'topic' => 'general',
            'message' => '',
        ];

        if (!$request->isMethod('POST')) {
            return $this->supportPage($form, [], null, $request->query->all()['sent'] ?? null);
        }

        $input = $request->request->all();
        $form = [
            'name' => $this->singleLine($input['name'] ?? '', 100),
            'email' => mb_strtolower($this->singleLine($input['email'] ?? '', 254)),
            'topic' => is_string($input['topic'] ?? null) && isset(self::SUPPORT_TOPICS[$input['topic']]) ? $input['topic'] : 'general',
            'message' => is_string($input['message'] ?? null) ? trim($input['message']) : '',
        ];

        if (!PortalCsrf::isValid($request)) {
            return $this->supportPage($form, [], 'Your session expired. Reload the page and try again.', null, 403);
        }
        if (!$this->limiter->hit('support', (string) $request->getClientIp(), 3, self::RATE_WINDOW)) {
            return $this->supportPage($form, [], 'You have sent several messages recently. Please wait a few minutes.', null, 429);
        }
        // Hidden field that people never see. Bots fill it in. Pretend it worked and do nothing.
        if (!empty($input['website'])) {
            return $this->redirect(self::BASE . '/support?sent=1');
        }

        $errors = [];
        if (mb_strlen($form['name']) < 2) {
            $errors['name'] = 'Please tell us your name.';
        }
        if (filter_var($form['email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Enter a valid email address so we can reply.';
        }
        $length = mb_strlen($form['message']);
        if ($length < 20 || $length > 5000) {
            $errors['message'] = 'Describe your question in 20 to 5000 characters.';
        }
        if ($errors !== []) {
            return $this->supportPage($form, $errors, null, null, 422);
        }

        $to = $this->supportAddress();
        if ($to === null) {
            $this->logger()->error('Support form used but SUPPORT_EMAIL is not configured');
            return $this->supportPage($form, [], 'Support email is not available right now. Please try again later.', null, 503);
        }

        $topic = self::SUPPORT_TOPICS[$form['topic']];
        $html = \getAppContainer()->get('twig')->render('@xvideos/front/email/support.html.twig', [
            'brand' => $this->brand(),
            'form' => $form,
            'topic' => $topic,
            'ip' => $request->getClientIp(),
            'user_id' => $client?->getId(),
        ]);

        $sent = false;
        try {
            $sent = (bool) \getAppContainer()->get('mail.manager')->send(
                $to,
                '[Support] ' . $topic . ' from ' . $form['name'],
                $html,
                [
                    'html' => true,
                    'text' => "{$topic}\nFrom: {$form['name']} <{$form['email']}>\n\n{$form['message']}",
                    'reply_to' => $form['email'],
                ]
            );
        } catch (\Throwable $e) {
            $this->logger()->error('Support email failed', ['error' => $e->getMessage()]);
        }

        if (!$sent) {
            return $this->supportPage($form, [], 'We could not send your message. Please try again in a moment.', null, 502);
        }

        return $this->redirect(self::BASE . '/support?sent=1');
    }

    // ── Accounts ─────────────────────────────────────────────────────────────

    public function register(Request $request, string $route_name, array $options): Response
    {
        if ($this->clientUser() !== null) {
            return $this->redirect(self::KEYS_PATH);
        }

        $form = ['username' => '', 'email' => ''];
        if (!$request->isMethod('POST')) {
            return $this->page('register.html.twig', ['page_title' => 'Create an account', 'form' => $form, 'errors' => []]);
        }

        $input = $request->request->all();
        $form = [
            'username' => $this->singleLine($input['username'] ?? '', 64),
            'email' => $this->singleLine($input['email'] ?? '', 254),
        ];
        $show = fn(array $errors, ?string $error = null, int $status = 422): Response => $this->page(
            'register.html.twig',
            ['page_title' => 'Create an account', 'form' => $form, 'errors' => $errors, 'error' => $error],
            $status
        );

        if (!PortalCsrf::isValid($request)) {
            return $show([], 'Your session expired. Reload the page and try again.', 403);
        }
        if (!$this->limiter->hit('register', (string) $request->getClientIp(), 5, self::RATE_WINDOW)) {
            return $show([], 'Too many sign-up attempts. Please wait a few minutes and try again.', 429);
        }
        // Honeypot: real visitors never see this field.
        if (!empty($input['company'])) {
            return $this->page('register_done.html.twig', ['page_title' => 'Check your email']);
        }

        try {
            $result = $this->accounts->register($input, $request->getClientIp(), $request->headers->get('User-Agent'));
        } catch (ValidationException $e) {
            return $show($e->errors());
        } catch (\Throwable $e) {
            $this->logger()->error('Client registration failed', ['error' => $e->getMessage()]);
            return $show([], 'We could not create your account right now. Please try again later or contact support.', 500);
        }

        if ($result['token'] !== null && $result['user'] !== null) {
            $this->sendVerificationEmail($request, $result['user'], $result['token']);
        }

        // Identical for a new account, a re-sent link and an address that already has an account,
        // so this form cannot be used to discover who is registered.
        return $this->page('register_done.html.twig', ['page_title' => 'Check your email']);
    }

    public function verify(Request $request, string $route_name, array $options): Response
    {
        $token = $options['token'] ?? $request->query->all()['token'] ?? '';
        $ok = is_string($token) && $this->accounts->verifyEmail($token);

        return $this->page('verify.html.twig', ['page_title' => 'Verify your email', 'ok' => $ok], $ok ? 200 : 400, true);
    }

    public function login(Request $request, string $route_name, array $options): Response
    {
        $next = $this->safeNext($request->query->all()['next'] ?? $request->request->all()['next'] ?? null);

        if ($this->clientUser() !== null) {
            return $this->redirect($next);
        }

        $messageKey = $request->query->all()['message'] ?? null;
        $banner = is_string($messageKey) ? (self::LOGIN_MESSAGES[$messageKey] ?? null) : null;
        $show = fn(?string $error, string $email = '', int $status = 200): Response => $this->page(
            'login.html.twig',
            ['page_title' => 'Sign in', 'error' => $error, 'banner' => $banner, 'email' => $email, 'next' => $next],
            $status,
            true
        );

        if (!$request->isMethod('POST')) {
            return $show(null);
        }

        $input = $request->request->all();
        $email = $this->singleLine($input['email'] ?? '', 254);
        $password = is_string($input['password'] ?? null) ? $input['password'] : '';

        if (!PortalCsrf::isValid($request)) {
            return $show('Your session expired. Reload the page and try again.', $email, 403);
        }
        if (!$this->limiter->hit('login', (string) $request->getClientIp(), 15, self::RATE_WINDOW)) {
            return $show('Too many sign-in attempts. Please wait a few minutes and try again.', $email, 429);
        }

        $ip = $request->getClientIp();
        $agent = $request->headers->get('User-Agent');
        $result = $this->accounts->attempt($email, $password, $ip, $agent);

        if ($result['status'] !== ClientAccountService::SIGN_IN_OK) {
            \appEvents()->invokeEvents(Events::AUTH_LOGIN_FAILED, ['email' => $email]);

            return $show(match ($result['status']) {
                ClientAccountService::SIGN_IN_PENDING => 'Please verify your email first. Open the link we sent you, or register again with the same address to get a new one.',
                ClientAccountService::SIGN_IN_BLOCKED => 'This account cannot sign in. Please contact support.',
                ClientAccountService::SIGN_IN_STAFF => 'This is a staff account. Staff sign in at /user/login.',
                default => 'Incorrect email or password.',
            }, $email, 401);
        }

        /** @var User $user */
        $user = $result['user'];

        try {
            $challenge = $this->accounts->twoFactorChallengeUrl($user);
        } catch (\Throwable) {
            return $show('Sign-in is temporarily unavailable. Please try again later.', $email, 503);
        }
        if ($challenge !== null) {
            // No session is created yet. The two-factor provider completes the sign-in.
            return $this->redirect($challenge);
        }

        $sessionId = $this->accounts->openSession($user, $ip, $agent);
        if ($sessionId === null) {
            return $show('We could not start your session. Please try again.', $email, 500);
        }

        PortalCsrf::rotate();
        \appEvents()->invokeEvents(Events::AUTH_LOGIN, ['session_id' => $sessionId]);

        $response = $this->redirect($next);
        $response->headers->setCookie($this->sessionCookie($request, $sessionId));

        return $response;
    }

    public function logout(Request $request, string $route_name, array $options): Response
    {
        if (!PortalCsrf::isValid($request)) {
            return $this->page('message.html.twig', [
                'page_title' => 'Sign out',
                'heading' => 'Could not sign you out',
                'text' => 'Your session expired. Reload the page and try again.',
            ], 403, true);
        }

        $this->accounts->closeSession();

        $response = $this->redirect(self::BASE . '/login?message=logged_out');
        $response->headers->clearCookie('session_id');

        return $response;
    }

    // ── API keys panel ───────────────────────────────────────────────────────

    public function keys(Request $request, string $route_name, array $options): Response
    {
        if (($denied = $this->denyUnlessClient($request)) !== null) {
            return $denied;
        }

        $messageKey = $request->query->all()['status'] ?? null;

        return $this->keysPage($request, [
            'status_message' => is_string($messageKey) ? (self::KEYS_MESSAGES[$messageKey] ?? null) : null,
        ]);
    }

    public function keysCreate(Request $request, string $route_name, array $options): Response
    {
        if (($denied = $this->denyUnlessClient($request)) !== null) {
            return $denied;
        }
        if (!PortalCsrf::isValid($request)) {
            return $this->keysPage($request, ['error' => 'Your session expired. Reload the page and try again.'], 403);
        }

        $input = $request->request->all();
        $rawExpiry = is_string($input['expires_in_days'] ?? null) ? $input['expires_in_days'] : '';
        // Anything that is not plain digits becomes -1, which the manager rejects. This stops bad
        // input from silently turning into 0, which means "never expires".
        $expiry = ctype_digit($rawExpiry) ? (int) $rawExpiry : -1;

        try {
            $created = $this->tokens()->createToken(
                (int) $this->clientUser()->getId(),
                is_string($input['name'] ?? null) ? $input['name'] : '',
                $expiry
            );
        } catch (\InvalidArgumentException $e) {
            return $this->keysPage($request, ['error' => $e->getMessage()], 422);
        } catch (DatabasePermissionException) {
            return $this->forbidden();
        }

        return $this->keysPage($request, [
            'new_token' => $created['token'],
            'new_token_name' => $created['name'],
            'status_message' => 'Key created. Copy it now. It will not be shown again.',
        ]);
    }

    public function keysRevoke(Request $request, string $route_name, array $options): Response
    {
        return $this->keysMutate($request, 'revoked');
    }

    public function keysDelete(Request $request, string $route_name, array $options): Response
    {
        return $this->keysMutate($request, 'deleted');
    }

    private function keysMutate(Request $request, string $action): Response
    {
        if (($denied = $this->denyUnlessClient($request)) !== null) {
            return $denied;
        }
        if (!PortalCsrf::isValid($request)) {
            return $this->keysPage($request, ['error' => 'Your session expired. Reload the page and try again.'], 403);
        }

        $userId = (int) $this->clientUser()->getId();
        $id = $request->request->all()['id'] ?? '';
        $keyId = (is_string($id) && ctype_digit($id)) ? (int) $id : 0;

        try {
            // The owner id is always the signed-in client, so another client's key id never matches.
            $done = $keyId > 0 && match ($action) {
                'revoked' => $this->tokens()->revoke($keyId, $userId, $userId),
                'deleted' => $this->tokens()->delete($keyId, $userId, $userId),
            };
        } catch (DatabasePermissionException) {
            return $this->forbidden();
        }

        return $this->redirect(self::KEYS_PATH . '?status=' . ($done ? $action : 'missing'));
    }

    /** @param array<string,mixed> $extra */
    private function keysPage(Request $request, array $extra = [], int $status = 200): Response
    {
        try {
            $keys = $this->tokens()->listTokens((int) $this->clientUser()->getId());
        } catch (DatabasePermissionException) {
            return $this->forbidden();
        }

        return $this->page('keys.html.twig', array_merge([
            'page_title' => 'API keys',
            'keys' => $keys,
            'expiry_options' => TokenManager::EXPIRY_OPTIONS,
            'max_keys' => TokenManager::MAX_ACTIVE_TOKENS,
            'min_name' => TokenManager::MIN_NAME_LENGTH,
            'max_name' => TokenManager::MAX_NAME_LENGTH,
            'endpoints' => self::ENDPOINTS,
            'base_url' => $this->baseUrl($request),
            'status_message' => null,
            'error' => null,
            'new_token' => null,
            'new_token_name' => null,
        ], $extra), $status, true);
    }

    /** Returns a response when the visitor may not use the panel, null when allowed. */
    private function denyUnlessClient(Request $request): ?Response
    {
        $current = $this->currentUser();

        if ($current instanceof ApiTokenUser) {
            return $this->page('message.html.twig', [
                'page_title' => 'Not available',
                'heading' => 'Use the website to manage keys',
                'text' => 'API keys cannot be managed with an API key. Sign in through the browser.',
            ], 403, true);
        }

        $user = $current?->getUser();
        if (!$user instanceof User) {
            // Always come back to the panel itself: the other keys routes are POST-only.
            return $this->redirect(self::BASE . '/login?message=login_required&next=' . rawurlencode(self::KEYS_PATH));
        }

        if ($user->getRole() !== ClientAccountService::CLIENT_ROLE) {
            return $this->forbidden();
        }

        return null;
    }

    private function tokens(): TokenManager
    {
        return \getAppContainer()->get('api_auth.token_manager');
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** @param array<string,mixed> $data */
    private function page(string $template, array $data = [], int $status = 200, bool $private = false): Response
    {
        $client = $this->clientUser();
        $data += [
            'brand' => $this->brand(),
            'base' => self::BASE,
            'csrf_token' => PortalCsrf::token(),
            'client' => $client === null ? null : ['username' => $client->getUsername()],
            'api_header' => EventsSubscriber::API_HEADER,
            'year' => date('Y'),
            'error' => null,
            'errors' => [],
        ];

        $headers = self::SECURITY_HEADERS;
        if ($private) {
            $headers['Cache-Control'] = 'no-store, no-cache, must-revalidate';
            $headers['Pragma'] = 'no-cache';
        }

        return $this->renderTwig('@xvideos/front/' . $template, $data, $status, $headers);
    }

    /** @param array<string,string> $errors */
    private function supportPage(array $form, array $errors, ?string $error, mixed $sent, int $status = 200): Response
    {
        return $this->page('support.html.twig', [
            'page_title' => 'Support',
            'form' => $form,
            'errors' => $errors,
            'error' => $error,
            'sent' => $sent === '1',
            'topics' => self::SUPPORT_TOPICS,
        ], $status);
    }

    private function forbidden(): Response
    {
        return $this->page('message.html.twig', [
            'page_title' => 'Access denied',
            'heading' => 'Access denied',
            'text' => 'This area is for API client accounts.',
        ], 403, true);
    }

    private function sendVerificationEmail(Request $request, User $user, string $token): void
    {
        try {
            $html = \getAppContainer()->get('twig')->render('@xvideos/front/email/verify.html.twig', [
                'brand' => $this->brand(),
                'username' => $user->getUsername(),
                'link' => $this->baseUrl($request) . self::BASE . '/verify/' . rawurlencode($token),
            ]);

            $sent = \getAppContainer()->get('mail.manager')->sendHtml(
                $user->getEmail(),
                $this->env('MAIL_VERIFICATION_SUBJECT') ?? 'Verify your email',
                $html
            );
            if (!$sent) {
                $this->logger()->error('Verification email was not accepted for delivery', ['user_id' => $user->getId()]);
            }
        } catch (\Throwable $e) {
            // The account exists; the visitor can register again to get a new link.
            $this->logger()->error('Verification email failed', ['user_id' => $user->getId(), 'error' => $e->getMessage()]);
        }
    }

    /** Configured PORTAL_BASE_URL wins, which stops a forged Host header from poisoning emailed links. */
    private function baseUrl(Request $request): string
    {
        $configured = $this->env('PORTAL_BASE_URL');
        if ($configured !== null && preg_match('#^https?://[A-Za-z0-9.-]+(:\d+)?$#', rtrim($configured, '/')) === 1) {
            return rtrim($configured, '/');
        }

        return $request->getSchemeAndHttpHost();
    }

    private function brand(): string
    {
        $name = $this->env('PORTAL_NAME');

        return $name !== null ? mb_substr($name, 0, 60) : 'Xvideos API';
    }

    private function supportAddress(): ?string
    {
        foreach (['SUPPORT_EMAIL', 'ADMIN_EMAIL'] as $key) {
            $value = $this->env($key);
            // ADMIN_EMAIL ships as a placeholder in .env.example, so never mail that.
            if ($value !== null && $value !== 'example@gmail.com' && filter_var($value, FILTER_VALIDATE_EMAIL) !== false) {
                return $value;
            }
        }

        return null;
    }

    private function env(string $key): ?string
    {
        $value = $_ENV[$key] ?? getenv($key);

        return is_string($value) && trim($value) !== '' ? trim($value, " \t\n\r\0\x0B\"'") : null;
    }

    /** One line, no control characters (blocks header injection), trimmed and length-limited. */
    private function singleLine(mixed $value, int $max): string
    {
        if (!is_string($value)) {
            return '';
        }
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';

        return mb_substr(trim($value), 0, $max);
    }

    /** Only same-site paths inside the portal are allowed as a post-login destination. */
    private function safeNext(mixed $next): string
    {
        if (!is_string($next) || preg_match('#^/portal(?:/[A-Za-z0-9_-]+)*/?$#D', $next) !== 1) {
            return self::KEYS_PATH;
        }

        return $next;
    }

    private function sessionCookie(Request $request, string $sessionId): Cookie
    {
        return new Cookie(
            'session_id',
            $sessionId,
            new DateTime('+24 hours'),
            '/',
            null,
            $request->isSecure(),
            true,
            false,
            Cookie::SAMESITE_LAX
        );
    }

    private function currentUser(): mixed
    {
        $container = \getAppContainer();

        return $container->has('current_user') ? $container->get('current_user') : null;
    }

    /** The signed-in user when it is a client account, otherwise null. */
    private function clientUser(): ?User
    {
        $user = $this->currentUser()?->getUser();

        return ($user instanceof User && $user->getRole() === ClientAccountService::CLIENT_ROLE) ? $user : null;
    }

    private function logger(): object
    {
        return \getAppContainer()->get('logger');
    }
}
