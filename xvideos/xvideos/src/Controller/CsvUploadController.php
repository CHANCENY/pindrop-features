<?php

namespace Simp\Pindrop\Modules\xvideos\src\Controller;

use Simp\Multiform\lib\field\File;
use Simp\Multiform\lib\field\Hidden;
use Simp\Multiform\lib\field\Number;
use Simp\Multiform\lib\field\Select;
use Simp\Multiform\lib\field\Submit;
use Simp\Multiform\lib\field\Text;
use Simp\Multiform\lib\form\Form;
use Simp\Multiform\lib\Helper;
use Simp\Pindrop\Controller\ControllerBase;
use Simp\Pindrop\Entity\File\File as ManagedFile;
use Simp\Pindrop\FileSystem\FileSystemService;
use Simp\Pindrop\Modules\xvideos\src\Service\ListingCacheRules;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class CsvUploadController extends ControllerBase
{
    public function upload(Request $request, string $route_name, array $options): Response
    {
        $message = '';

        if ($request->isMethod(Request::METHOD_POST)) {
            $fileId = $request->request->all()['csv_file_ids'] ?? null;

            if (!is_string($fileId) || !ctype_digit($fileId) || (int) $fileId < 1) {
                $message = 'Upload a CSV file before submitting the form.';
            } else {
                $managedFile = ManagedFile::load((int) $fileId, \getAppContainer()->get('database'));

                if ($managedFile === null) {
                    $message = 'The uploaded file could not be found. Please upload it again.';
                } elseif (strtolower(pathinfo($managedFile->getUri(), PATHINFO_EXTENSION)) !== 'csv') {
                    $message = 'Only CSV files can be submitted.';
                } else {
                    $fileSystem = \getAppContainer()->get('filesystem');
                    $sourceUri = $managedFile->getUri();
                    $fileName = basename($sourceUri);
                    $destination = $this->getAvailableDestination($fileSystem, $fileName);

                    if (!$fileSystem->exists($sourceUri)) {
                        $message = 'The uploaded CSV file is no longer available. Please upload it again.';
                    } elseif (!$fileSystem->copy($sourceUri, $destination)) {
                        $message = 'The uploaded CSV file could not be staged for splitting.';
                    } else {
                        $message = sprintf(
                            'Queued %s for the next scheduled cron run.',
                            basename($destination)
                        );
                    }
                }
            }
        }

        $fileField = new File();
        $fileField->setName('csv_file');
        $fileField->setLabel('CSV file');
        $fileField->setHtmlId('csv_file');
        $fileField->setAttribute('accept', '.csv,text/csv');

        $submitField = new Submit();
        $submitField->setValue('Upload CSV');

        $form = new Form();
        $form->setAction($request->getRequestUri());
        $form->setMethod('post');
        $form->setEnctype('multipart/form-data');
        $form->addField($fileField);
        $form->addField($submitField);

        $formHtml = $form->create($request->request->all(), static function ($field) use ($request): string {
            $markup = Helper::renderField($field, $request->request->all());

            if ($field instanceof File) {
                $markup .= '<noscript>{"allowedTypes":["text/csv","text/plain"],"maxSize":130000000,"multiple":false}</noscript>';
            }

            return $markup;
        });

        return $this->renderTwig('@xvideos/csv_upload.html.twig', [
            'form_html' => $formHtml,
            'message' => $message,
        ]);
    }

    public function listingCache(Request $request, string $route_name, array $options): Response
    {
        $database = \getAppContainer()->get('database');
        $rulesStore = new ListingCacheRules($database);
        $rules = $rulesStore->all();
        $message = '';
        $input = $request->request->all();

        if ($request->isMethod(Request::METHOD_POST)) {
            $action = $input['action'] ?? null;

            if ($action === 'add_rule') {
                $result = $this->parseListingRule($input, $rules);
                if (is_string($result)) {
                    $message = $result;
                } else {
                    $rules[] = $result;
                    $rulesStore->save($rules);
                    $message = 'The listing cache rule was saved.';
                }
            } elseif ($action === 'delete_rule') {
                $index = filter_var($input['rule_index'] ?? null, FILTER_VALIDATE_INT);
                if ($index === false || !array_key_exists($index, $rules)) {
                    $message = 'The selected rule could not be found.';
                } else {
                    array_splice($rules, $index, 1);
                    $rulesStore->save($rules);
                    $message = 'The listing cache rule was deleted.';
                }
            } else {
                $message = 'Unknown action.';
            }
        }

        $typeField = new Select();
        $typeField->setName('type');
        $typeField->setLabel('Type');
        $typeField->setHtmlId('type');
        $typeField->setList(array_combine(ListingCacheRules::TYPES, ListingCacheRules::TYPES));

        $nameField = new Text();
        $nameField->setName('name');
        $nameField->setLabel('Taxonomy name (optional)');
        $nameField->setHtmlId('name');
        $nameField->setPlaceholder('Leave empty for a taxonomy list');

        $pageFromField = new Number();
        $pageFromField->setName('page_from');
        $pageFromField->setLabel('Page from');
        $pageFromField->setHtmlId('page_from');
        $pageFromField->setAttribute('min', 1);

        $pageToField = new Number();
        $pageToField->setName('page_to');
        $pageToField->setLabel('Page to');
        $pageToField->setHtmlId('page_to');
        $pageToField->setAttribute('min', 1);

        $perPageField = new Number();
        $perPageField->setName('per_page');
        $perPageField->setLabel('Items per page');
        $perPageField->setHtmlId('per_page');
        $perPageField->setAttribute('min', 1);
        $perPageField->setAttribute('max', 100);

        $actionField = new Hidden();
        $actionField->setName('action');
        $actionField->setValue('add_rule');

        $submitField = new Submit();
        $submitField->setName('submit_add');
        $submitField->setValue('Add rule');

        $form = new Form();
        $form->setAction($request->getRequestUri());
        $form->setMethod('post');
        $form->addField($actionField);
        $form->addField($typeField);
        $form->addField($nameField);
        $form->addField($pageFromField);
        $form->addField($pageToField);
        $form->addField($perPageField);
        $form->addField($submitField);

        $formHtml = $form->create($input, static function ($field) use ($input): string {
            return Helper::renderField($field, $input);
        });

        return $this->renderTwig('@xvideos/listing_cache.html.twig', [
            'form_html' => $formHtml,
            'rules' => $rules,
            'message' => $message,
        ]);
    }

    /**
     * @return array{type: string, name: string, page_from: int, page_to: int, per_page: int}|string
     */
    private function parseListingRule(array $input, array $rules): array|string
    {
        $type = $input['type'] ?? null;
        if (!is_string($type) || !in_array($type, ListingCacheRules::TYPES, true)) {
            return 'Choose a valid listing type.';
        }

        $name = $input['name'] ?? '';
        if (!is_string($name)) {
            return 'The taxonomy name must be text.';
        }
        $name = trim($name);
        if ($type === 'videos') {
            $name = '';
        } elseif (mb_strlen($name) > 255) {
            return 'The taxonomy name cannot be longer than 255 characters.';
        }

        $pageFrom = filter_var($input['page_from'] ?? null, FILTER_VALIDATE_INT);
        $pageTo = filter_var($input['page_to'] ?? null, FILTER_VALIDATE_INT);
        $perPage = filter_var($input['per_page'] ?? null, FILTER_VALIDATE_INT);

        if ($pageFrom === false || $pageFrom < 1) {
            return 'Page from must be a positive integer.';
        }
        if ($pageTo === false || $pageTo < $pageFrom) {
            return 'Page to must be an integer that is not smaller than page from.';
        }
        if ($perPage === false || $perPage < 1 || $perPage > 100) {
            return 'Items per page must be an integer between 1 and 100.';
        }

        $rule = [
            'type' => $type,
            'name' => $name,
            'page_from' => $pageFrom,
            'page_to' => $pageTo,
            'per_page' => $perPage,
        ];

        foreach ($rules as $existing) {
            if ($existing['type'] === $rule['type']
                && mb_strtolower($existing['name']) === mb_strtolower($rule['name'])
                && $existing['page_from'] === $rule['page_from']
                && $existing['page_to'] === $rule['page_to']
                && $existing['per_page'] === $rule['per_page']
            ) {
                return 'This listing cache rule already exists.';
            }
        }

        return $rule;
    }

    private function getAvailableDestination(FileSystemService $fileSystem, string $fileName): string
    {
        $name = pathinfo($fileName, PATHINFO_FILENAME);
        $extension = pathinfo($fileName, PATHINFO_EXTENSION);
        $destination = 'public://splitter/large/' . $fileName;
        $suffix = 1;

        while ($fileSystem->exists($destination)) {
            $destination = 'public://splitter/large/' . $name . '-' . $suffix . '.' . $extension;
            $suffix++;
        }

        return $destination;
    }
}
