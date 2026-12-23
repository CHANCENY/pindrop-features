<?php

namespace Simp\Pindrop\Modules\admin\src\Routes;

use DI\Container;
use Simp\Pindrop\Controller\ControllerBase;
use Simp\Pindrop\Documentation\DocumentationManager;
use Simp\Pindrop\Routing\AttributeRoute;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

class DocumentationController extends ControllerBase
{

    public function __construct(protected DocumentationManager $documentationManager)
    {
        parent::__construct();
    }

    public static function create(Container $container)
    {
        return new static($container->get(DocumentationManager::class));
    }

    #[AttributeRoute("/admin/help/center", ['GET'], permission: ['can_access_admin_help_docs'])]
    public function documentation(Request $request, string $route_name, array $options)
    {
       return $this->renderTwig("@admin/docs/index.html.twig");
    }

    #[AttributeRoute("/admin/help/center/documentation", ['GET'], permission: ['can_access_admin_help_docs'])]
    public function loadDocumentationContent(Request $request, string $route_name, array $options)
    {
        $groupId = $request->query->get('groupId');
        $docName = $request->query->get('docname');

        $content = $this->documentationManager->getContent($groupId, $docName);

        return $this->render($content);
    }

    #[AttributeRoute("/admin/help/center/documentation/deep/seek", ['GET'], permission: ['can_access_admin_help_docs'])]
    public function loadDocumentationContentDeep(Request $request, string $route_name, array $options)
    {
        $groupId = $request->query->get('groupId');
        $docName = $request->query->get('docname');
        $type = $request->query->get('type');

        if ($type !== 'deep') {
            $content = $this->documentationManager->getContent($groupId, $docName);

            return $this->render($content);
        }

        $content = $this->documentationManager->getDeepDocContent($groupId, $docName);

        return $this->render($content);
    }
}
