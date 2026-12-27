<?php

namespace Simp\Pindrop\Modules\admin\src\Middleware;

use Simp\Pindrop\Entity\User\CurrentUser;
use Simp\Pindrop\Permission\Permission;
use Simp\Router\middleware\access\Access;
use Simp\Router\middleware\interface\Middleware;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthMiddleware implements Middleware
{
    public function __invoke(Request $request, Access $access_interface, $next)
    {
        $options = $access_interface->options;
        $required_permissions = $options['options']['_permissions'] ?? [];
        $permissionManager = getAppContainer()->get(Permission::class);
        $general_permissions = $permissionManager->getPermissions();

        if (empty($required_permissions)) {
            $access_interface->access_granted = true;
            return $next($request, $access_interface);
        }

        /**
         * @var CurrentUser|null $currentUser
         */
        $currentUser = getAppContainer()->get('current_user');

        if ($currentUser === null) {
            // Check if anonymous role is allowed to access
            $general_anonymous_permissions = $general_permissions['anonymous'] ?? [];
            if (!empty(array_intersect($required_permissions, $general_anonymous_permissions))) {
                $access_interface->access_granted = true;
                return $next($request, $access_interface);
            }

            $access_interface->access_granted = false;
            $access_interface->response = $this->createForbiddenResponse();
            return $next($request, $access_interface);
        }

        if ($currentUser->getUser()->isAdmin()) {
            $access_interface->access_granted = true;
            return $next($request, $access_interface);
        }

        if (empty(array_intersect($required_permissions, $currentUser->getUser()->getPermissions()))) {
            // Check if general role permissions grant access
            $general_role_permissions = $general_permissions[$currentUser->getUser()->getRole()] ?? [];
            if (!empty(array_intersect($required_permissions, $general_role_permissions))) {
                $access_interface->access_granted = true;
                return $next($request, $access_interface);
            }

            $access_interface->access_granted = false;
            $access_interface->response = $this->createForbiddenResponse();
            return $next($request, $access_interface);
        }

        $access_interface->access_granted = true;
        return $next($request, $access_interface);
    }

    private function createForbiddenResponse(): Response
    {
        // Update this path to point to your 403.html file
        $htmlPath = $_ENV['ROOT'] . '/errors/403.html';

        $content = file_exists($htmlPath)
            ? file_get_contents($htmlPath)
            : '<h1>403 Forbidden</h1><p>Access denied.</p>';

        return new Response($content, Response::HTTP_FORBIDDEN, [
            'Content-Type' => 'text/html; charset=UTF-8',
        ]);
    }
}
