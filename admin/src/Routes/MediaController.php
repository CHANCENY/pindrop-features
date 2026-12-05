<?php
    
namespace Simp\Pindrop\Modules\admin\src\Routes;

use Simp\Pindrop\Controller\ControllerBase;
use Simp\Pindrop\Entity\File\File;
use Simp\Pindrop\Routing\AttributeRoute;
use Symfony\Component\HttpFoundation\Request;

class MediaController extends ControllerBase
{
    #[AttributeRoute('/media/windows',['POST', 'GET'])]
    public function _mediaWindow(Request $request, string $route_name, array $options)
    {
        $limit = max(1, min(100, (int) $request->query->get('limit', 12)));
        $page = max(1, (int) $request->query->get('page', 1));
        $search = trim((string) $request->query->get('search', ''));
        $database = \getAppContainer()->get('database');

        $countQuery = $database->table('file_managed')->whereNull('deleted_at');
        if ($search !== '') {
            $countQuery->where('filename', 'LIKE', '%' . $search . '%');
        }

        $totalItems = $countQuery->count();
        $totalPages = max(1, (int) ceil($totalItems / $limit));
        $page = min($page, $totalPages);
        $files = File::getFiles($limit, $page, $search, $database);

        return $this->renderTwig("@admin/media/media_window.twig", [
            'files' => $files,
            'filters' => [
                'search' => $search,
                'limit' => $limit,
            ],
            'pagination' => [
                'current_page' => $page,
                'total_pages' => $totalPages,
                'total_items' => $totalItems,
                'showing_start' => $totalItems > 0 ? (($page - 1) * $limit) + 1 : 0,
                'showing_end' => min($page * $limit, $totalItems),
                'has_previous' => $page > 1,
                'has_next' => $page < $totalPages,
                'previous_page' => $page - 1,
                'next_page' => $page + 1,
            ],
        ]);
    }
}