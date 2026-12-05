<?php

namespace Simp\Pindrop\Modules\sunnify_downloader\src\Routes;

use DI\Container;
use InvalidArgumentException;
use RuntimeException;
use Shuchkin\SimpleCSV;
use Shuchkin\SimpleXLS;
use Shuchkin\SimpleXLSX;
use Simp\Pindrop\Controller\ControllerBase;
use Simp\Pindrop\Message\Message;
use Simp\Pindrop\Modules\sunnify_downloader\src\binary\SunnifyBinary;
use Simp\Pindrop\Modules\sunnify_downloader\src\services\SunnifyLinks;
use Simp\Pindrop\Routing\AttributeRoute;
use Simp\Pindrop\Routing\Url;
use Symfony\Component\HttpFoundation\Request;

class SunnifyController extends ControllerBase
{
    public function __construct(protected SunnifyLinks $links)
    {
        parent::__construct();
    }

    public static function create(Container $container): static
    {
        return new static($container->get('sunnify.links'));
    }

    #[AttributeRoute('/admin/sunnify/links', 'GET', permission: ['sunnify_downloader_links'])]
    public function links(Request $request, string $route_name, array $options)
    {
        return $this->renderTwig('@sunnify_downloader/links.html.twig', [
            'links' => $this->links->all(),
            'binary_installed' => SunnifyBinary::override() !== null || SunnifyBinary::isInstalled(),
        ]);
    }

    #[AttributeRoute('/admin/sunnify/links/new', ['GET', 'POST'], permission: ['sunnify_downloader_links'])]
    public function addLink(Request $request, string $route_name, array $options)
    {
        if ($request->isMethod('POST')) {
            $uploadedFile = $request->files->get('import_file');
            $uploadedFileId = trim((string) $request->request->get('import_file_ids', ''));
            if ($uploadedFile || $uploadedFileId !== '') {
                try {
                    if ($uploadedFile) {
                        if (!$uploadedFile->isValid()) {
                            throw new InvalidArgumentException('The uploaded file could not be read.');
                        }
                        $extension = strtolower($uploadedFile->getClientOriginalExtension());
                        $filePath = $uploadedFile->getPathname();
                    } else {
                        $fileIds = array_values(array_filter(explode(',', $uploadedFileId), 'ctype_digit'));
                        if (count($fileIds) !== 1) {
                            throw new InvalidArgumentException('Select one CSV, XLS or XLSX file to import.');
                        }

                        $managedFile = getAppContainer()->get('database')->table('file_managed')
                            ->where('id', '=', (int) $fileIds[0])
                            ->whereNull('deleted_at')
                            ->first();
                        $managedFileUri = (string) ($managedFile['uri'] ?? '');
                        if ($managedFileUri === '' || !str_starts_with($managedFileUri, 'public://uploads/')) {
                            throw new InvalidArgumentException('The uploaded import file could not be found.');
                        }

                        $extension = strtolower(pathinfo($managedFileUri, PATHINFO_EXTENSION));
                        $filePath = getAppContainer()->get('filesystem')->resolvedRealPath($managedFileUri);
                        if (!is_file($filePath)) {
                            throw new InvalidArgumentException('The uploaded import file is no longer available.');
                        }
                    }

                    if (!\in_array($extension, ['csv', 'xls', 'xlsx'], true)) {
                        throw new InvalidArgumentException('Upload a CSV, XLS or XLSX file.');
                    }

                    $rows = $this->parseLinkImportFile($filePath, $extension);
                    if (empty($rows)) {
                        throw new InvalidArgumentException('The uploaded file contains no rows.');
                    }

                    $columns = $this->linkImportColumns($rows[0]);
                    $hasHeader = $columns !== null;
                    if ($hasHeader) {
                        array_shift($rows);
                    } else {
                        $columns = ['link' => 0, 'name' => 1, 'local_path' => 2];
                    }

                    $imported = 0;
                    $errors = [];
                    foreach ($rows as $index => $row) {
                        if (!\is_array($row) || !array_filter($row, static fn($value) => trim((string) $value) !== '')) {
                            continue;
                        }

                        $rowNumber = $index + ($hasHeader ? 2 : 1);
                        try {
                            $this->links->add(
                                (string) ($row[$columns['link']] ?? ''),
                                (string) ($row[$columns['local_path']] ?? SunnifyLinks::DEFAULT_LOCAL_PATH),
                                (string) ($row[$columns['name']] ?? '')
                            );
                            $imported++;
                        } catch (InvalidArgumentException $e) {
                            $errors[] = "Row {$rowNumber}: " . $e->getMessage();
                        }
                    }

                    if ($imported > 0) {
                        Message::info("Queued {$imported} link(s) from the file.");
                    }
                    if ($errors) {
                        $shownErrors = \array_slice($errors, 0, 10);
                        $remaining = \count($errors) - \count($shownErrors);
                        $message = implode(' ', $shownErrors);
                        if ($remaining > 0) {
                            $message .= " {$remaining} more row error(s) not shown.";
                        }
                        Message::error(($imported === 0 ? 'No links were imported. ' : '') . $message);
                    } elseif ($imported === 0) {
                        Message::error('No links found in the uploaded file.');
                    }
                } catch (\Throwable $e) {
                    Message::error($e->getMessage());
                }

                return $this->redirect(Url::routeByName('SunnifyController.links'));
            }

            $input = [
                'link' => (string) $request->request->get('link', ''),
                'name' => (string) $request->request->get('name', ''),
                'local_path' => (string) $request->request->get('local_path', ''),
            ];

            try {
                $this->links->add($input['link'], $input['local_path'], $input['name']);
                Message::info('Link queued.');
                return $this->redirect(Url::routeByName('SunnifyController.links'));
            } catch (InvalidArgumentException $e) {
                Message::error($e->getMessage());
                return $this->renderTwig('@sunnify_downloader/add_link.html.twig', ['link' => $input]);
            }
        }

        return $this->renderTwig('@sunnify_downloader/add_link.html.twig', [
            'link' => ['local_path' => SunnifyLinks::DEFAULT_LOCAL_PATH],
        ]);
    }

    private function parseLinkImportFile(string $filePath, string $extension): array
    {
        if ($extension === 'csv') {
            return SimpleCSV::import($filePath);
        }

        if ($extension === 'xlsx') {
            $spreadsheet = SimpleXLSX::parse($filePath);
            if ($spreadsheet === false) {
                throw new RuntimeException('Could not read the XLSX file: ' . SimpleXLSX::parseError());
            }
            return $spreadsheet->rows();
        }

        $spreadsheet = SimpleXLS::parse($filePath);
        if ($spreadsheet === false) {
            throw new RuntimeException('Could not read the XLS file: ' . SimpleXLS::parseError());
        }
        return $spreadsheet->rows();
    }

    private function linkImportColumns(array $header): ?array
    {
        $columns = ['link' => null, 'name' => null, 'local_path' => null];
        $aliases = [
            'link' => ['link', 'url', 'spotifyurl', 'spotifylink', 'linkurl'],
            'name' => ['name', 'title', 'label'],
            'local_path' => ['localpath', 'path', 'destination'],
        ];

        foreach ($header as $index => $value) {
            $key = strtolower(preg_replace('/[^a-z]/i', '', trim((string) $value)) ?? '');
            foreach ($aliases as $column => $names) {
                if (\in_array($key, $names, true)) {
                    $columns[$column] = $index;
                    break;
                }
            }
        }

        return $columns['link'] === null ? null : $columns;
    }

    #[AttributeRoute('/admin/sunnify/links/edit/[id:int]', ['GET', 'POST'], permission: ['sunnify_downloader_links'])]
    public function editLink(Request $request, string $route_name, array $options)
    {
        $id = (int) $request->query->get('id');
        $link = $this->links->find($id);

        if (!$link) {
            Message::error('Link not found.');
            return $this->redirect(Url::routeByName('SunnifyController.links'));
        }

        if ($request->isMethod('POST')) {
            $data = [
                'link' => (string) $request->request->get('link', ''),
                'name' => (string) $request->request->get('name', ''),
                'local_path' => (string) $request->request->get('local_path', ''),
                'status' => (string) $request->request->get('status', ''),
            ];

            try {
                $this->links->edit($id, $data);
                Message::info('Link updated.');
                return $this->redirect(Url::routeByName('SunnifyController.links'));
            } catch (InvalidArgumentException $e) {
                Message::error($e->getMessage());
                return $this->renderTwig('@sunnify_downloader/edit_link.html.twig', [
                    'link' => array_merge($link, $data),
                ]);
            }
        }

        return $this->renderTwig('@sunnify_downloader/edit_link.html.twig', ['link' => $link]);
    }

    /** POST only: state-changing actions must not be triggerable by a plain GET. */
    #[AttributeRoute('/admin/sunnify/links/requeue/[id:int]', 'POST', permission: ['sunnify_downloader_links'])]
    public function requeueLink(Request $request, string $route_name, array $options)
    {
        $id = (int) $request->query->get('id');

        if ($this->links->requeue($id) > 0) {
            Message::info('Link returned to the queue.');
        } else {
            Message::error('Could not requeue that link.');
        }
        return $this->redirect(Url::routeByName('SunnifyController.links'));
    }

    #[AttributeRoute('/admin/sunnify/links/delete/[id:int]', 'POST', permission: ['sunnify_downloader_links'])]
    public function deleteLink(Request $request, string $route_name, array $options)
    {
        $id = (int) $request->query->get('id');

        if ($this->links->delete($id) > 0) {
            Message::info('Link deleted.');
        } else {
            Message::error('Failed to delete link.');
        }
        return $this->redirect(Url::routeByName('SunnifyController.links'));
    }
}
