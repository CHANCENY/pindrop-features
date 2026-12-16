<?php

namespace Simp\Pindrop\Modules\xvideos\src\Controller;

use Simp\Multiform\lib\field\File;
use Simp\Multiform\lib\field\Submit;
use Simp\Multiform\lib\form\Form;
use Simp\Multiform\lib\Helper;
use Simp\Pindrop\Controller\ControllerBase;
use Simp\Pindrop\Entity\File\File as ManagedFile;
use Simp\Pindrop\FileSystem\FileSystemService;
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
