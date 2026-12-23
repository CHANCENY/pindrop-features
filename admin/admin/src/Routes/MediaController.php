<?php

namespace Simp\Pindrop\Modules\admin\src\Routes;

use Simp\Pindrop\Controller\ControllerBase;
use Simp\Pindrop\Entity\File\File;
use Simp\Pindrop\Entity\User\CurrentUser;
use Simp\Pindrop\FileSystem\FileSystem;
use Simp\Pindrop\FileSystem\FileSystemService;
use Simp\Pindrop\Routing\AttributeRoute;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

class MediaController extends ControllerBase
{
    #[AttributeRoute('/media/windows', ['POST', 'GET'])]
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

        if ($totalItems === 0) {
            return $this->renderTwig("@admin/media/media_window.twig", [
                'files' => [],
                'filters' => [
                    'search' => $search,
                    'limit' => $limit,
                ],
                'pagination' => [
                    'current_page' => 1,
                    'total_pages' => 1,
                    'total_items' => 0,
                    'showing_start' => 0,
                    'showing_end' => 0,
                    'has_previous' => false,
                    'has_next' => false,
                    'previous_page' => null,
                    'next_page' => null,
                ],
            ]);
        }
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

    #[AttributeRoute('/media/upload', ['POST', 'GET'])]
    public function _mediaUpload(Request $request, string $route_name, array $options)
    {
        if (!$request->isMethod('POST')) {
            return $this->json([]);
        }

        $uploadedFiles = $request->files->all('file');

        if (empty($uploadedFiles)) {
            return $this->json([
                'status' => false,
                'message' => 'No file uploaded'
            ]);
        }

        $container = \getAppContainer();

        /**
         * @var FileSystemService
         */
        $fileSystem = $container->get('filesystem');
        $fileSystem = $fileSystem->getFileSystem();
        $files = [];
        /**
         * @var UploadedFile $uploadedFile
         */
        foreach ($uploadedFiles as $uploadedFile) {

            $name = $uploadedFile->getClientOriginalName();

            $files[] = $fileSystem->uploadAndSaveFileEntity($uploadedFile, "public://uploads/$name", [
                'unique' => true,
                'max_size' => 10000000,
                'allowed_types' => ['*']
            ]);
        }

        if ($files) {
            return $this->json([
                'status' => true,
                'message' => 'Upload the file successfully'
            ]);
        }
        return $this->json([
            'status' => false,
            'message' => 'Upload the file successfully'
        ]);
    }


    #[AttributeRoute('/media/pick-file/[fid:int]', ['GET'])]
    public function _pickFile(Request $request, string $route_name, array $options)
    {
        $fid = $request->query->get('fid');
        if (empty($fid)) {
            return $this->json([]);
        }
        $file = File::load((int) $fid, getAppContainer()->get('database'));

        if (empty($file)) {
            return $this->json([]);
        }

        $object = [
            'fid'  => $file->getId(),
            'name' => $file->getFilename(),
            'type' => $file->getFilemime(),
            'uri'  => $file->getPublicUrl(),
            'size' => $file->getFormattedSize()
        ];

        return $this->json($object);
    }
}