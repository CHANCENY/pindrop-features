<?php

namespace Simp\Pindrop\Modules\admin\src\Plugin\Twig;

use Simp\Pindrop\Documentation\DocumentationManager;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class TwigExtension extends AbstractExtension
{

    protected DocumentationManager $documentationManager;

    public function __construct()
    {
        $this->documentationManager = getAppContainer()->get(DocumentationManager::class);
    }

    public function getFunctions()
    {
        return [
            new TwigFunction("admin_docs_list",[$this, 'documentations'])
        ];
    }

    public function documentations(): array
    {
        return $this->documentationManager->getDocumentations();
    }
}