<?php

namespace Simp\Pindrop\Modules\admin\src\Routes;

use DI\Container;
use Simp\Pindrop\Auth\AuthManager;
use Simp\Pindrop\Controller\ControllerBase;
use Simp\Pindrop\Routing\AttributeRoute;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

class AuthManagerController extends ControllerBase
{
    private const string MANAGE_PATH = '/admin/auth/manage';
    private const string CSRF_KEY = '_auth_manager_csrf';

    private const array STATUS_MESSAGES = [
        'enabled' => 'The auth provider was enabled.',
        'disabled' => 'The auth provider was disabled.',
    ];

    public function __construct(protected AuthManager $auth_manager)
    {
        parent::__construct();
    }

    public static function create(Container $container)
    {
        return new static($container->get(AuthManager::class));
    }

    #[AttributeRoute('/admin/auth/manage', ['GET', 'POST'], permission: ['can_manage_plugin_settings'])]
    public function auth_manager_list(Request $request, string $route_name, array $options)
    {
        $error = (string) $request->query->get('error', '') ?: null;

        if ($request->isMethod('POST')) {
            $action = (string) $request->request->get('action', '');
            $providerId = (string) $request->request->get('provider', '');

            return $this->changeProviderStatus($request, $providerId, $action);
        }

        $providers = [];
        foreach ($this->auth_manager->getAuthProviders() as $id => $provider) {
            $config = $this->auth_manager->configProvider($provider->id());
            $providers[] = [
                'id' => (string) $provider->id(),
                'label' => (string) $provider->label(),
                'class' => $provider::class,
                'is_active' => $config !== null && $config->isActive(),
            ];
        }

        $statusKey = (string) $request->query->get('status', '');

        return $this->renderTwig('@admin/auth/manage.html.twig', [
            'page_title' => 'Authentication Providers',
            'providers' => $providers,
            'csrf_token' => $this->csrfToken($request),
            'error' => $error,
            'status_message' => self::STATUS_MESSAGES[$statusKey] ?? null,
            'manage_url' => self::MANAGE_PATH,
            'enable_url' => '/admin/auth/enable',
            'disable_url' => '/admin/auth/disable',
        ]);
    }

    #[AttributeRoute('/admin/auth/enable/[provider:string]', ['POST'], permission: ['can_manage_plugin_settings'])]
    public function auth_manager_enable(Request $request, string $route_name, array $options)
    {
        $providerId = (string) $request->query->get('provider', '');

        return $this->changeProviderStatus($request, $providerId, 'enable');
    }

    #[AttributeRoute('/admin/auth/disable/[provider:string]', ['POST'], permission: ['can_manage_plugin_settings'])]
    public function auth_manager_disable(Request $request, string $route_name, array $options)
    {
        $providerId = (string) $request->query->get('provider', '');

        return $this->changeProviderStatus($request, $providerId, 'disable');
    }

    private function changeProviderStatus(Request $request, string $providerId, string $action): RedirectResponse
    {
        if (!$this->isValidCsrf($request)) {
            return $this->redirectToManage('', 'Your form token is invalid or has expired. Reload the page and try again.');
        }

        if (!in_array($action, ['enable', 'disable'], true)) {
            return $this->redirectToManage('', 'Unknown action.');
        }

        $config = $providerId !== '' ? $this->auth_manager->configProvider($providerId) : null;
        if ($config === null) {
            return $this->redirectToManage('', 'That auth provider does not exist.');
        }

        $config->setActiveStatus($action === 'enable')->save();

        return new RedirectResponse(self::MANAGE_PATH . '?' . http_build_query([
            'status' => $action === 'enable' ? 'enabled' : 'disabled',
        ]));
    }

    private function redirectToManage(string $status, string $error): RedirectResponse
    {
        $query = $error !== '' ? ['error' => $error] : ['status' => $status];

        return new RedirectResponse(self::MANAGE_PATH . '?' . http_build_query($query));
    }

    /**
     * Per-session CSRF token. Falls back to the PHP session when the request
     * has no Symfony session. Returns '' when no session is available.
     */
    private function csrfToken(Request $request): string
    {
        if ($request->hasSession()) {
            $session = $request->getSession();
            $token = $session->get(self::CSRF_KEY);
            if (!is_string($token) || $token === '') {
                $token = bin2hex(random_bytes(32));
                $session->set(self::CSRF_KEY, $token);
            }
            return $token;
        }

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

    private function isValidCsrf(Request $request): bool
    {
        $expected = $this->csrfToken($request);
        $given = (string) $request->request->get('_token', '');

        return $expected !== '' && hash_equals($expected, $given);
    }
}
