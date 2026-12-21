<?php

namespace Simp\Pindrop\Modules\xvideos\src\Service;

use RuntimeException;
use UnexpectedValueException;

class CsvToJson
{
    public function json(string $input, string $output, bool $compact = false): string
    {
        if (!is_readable($input)) {
            throw new RuntimeException("Cannot read input file: {$input}");
        }

        $source = fopen($input, 'rb');
        if ($source === false) {
            throw new RuntimeException("Cannot open input file: {$input}");
        }

        $destination = fopen($output, 'wb');
        if ($destination === false) {
            fclose($source);
            throw new RuntimeException("Cannot write output file: {$output}");
        }

        try {
            $this->write($destination, '[');
            $rowCount = 0;
            $recordNumber = 0;

            while (($row = fgetcsv($source, 0, ';', '"', '\\')) !== false) {
                $recordNumber++;

                if ($this->isBlankRow($row)) {
                    continue;
                }
                if (count($row) < 15) {
                    throw new UnexpectedValueException(sprintf(
                        'CSV record %d has %d columns; at least 15 are required.',
                        $recordNumber,
                        count($row)
                    ));
                }

                $pageUrl = $this->cleanText($row[0] ?? null);
                $exportValue = preg_match('/^\d+/', $this->cleanText($row[14] ?? null), $matches)
                    ? (int) $matches[0]
                    : null;

                $item = [
                    'id' => $this->cleanText($row[7] ?? null) ?: null,
                    'videoId' => $this->extractVideoId($pageUrl),
                    'url' => $pageUrl,
                    'title' => $this->cleanText($row[1] ?? null),
                    'durationSeconds' => $this->parseDuration($row[2] ?? null),
                    'thumbnailUrl' => $this->cleanText($row[3] ?? null) ?: null,
                    'embedHtml' => $this->cleanText($row[4] ?? null) ?: null,
                    'tags' => $this->splitList($row[5] ?? null),
                    'performers' => $this->splitList($row[6] ?? null),
                    'category' => $this->cleanText($row[8] ?? null) ?: null,
                    'quality' => $this->cleanText($row[9] ?? null) ?: null,
                    'channel' => $this->cleanText($row[10] ?? null) ?: null,
                    'date' => $this->cleanText($row[12] ?? null) ?: null,
                    'previewThumbnailUrl' => $this->cleanText($row[13] ?? null) ?: null,
                    'exportValue' => $exportValue,
                ];

                if ($rowCount > 0) {
                    $this->write($destination, $compact ? ',' : ",\n");
                }

                $json = json_encode(
                    $item,
                    JSON_UNESCAPED_SLASHES
                    | JSON_UNESCAPED_UNICODE
                    | JSON_INVALID_UTF8_SUBSTITUTE
                    | JSON_THROW_ON_ERROR
                    | ($compact ? 0 : JSON_PRETTY_PRINT)
                );

                if (!$compact) {
                    $json = '  ' . str_replace("\n", "\n  ", $json);
                }

                $this->write($destination, $json);
                $rowCount++;
            }

            if (!feof($source)) {
                throw new RuntimeException("Error while reading input file: {$input}");
            }

            if (!$compact && $rowCount > 0) {
                $this->write($destination, "\n");
            }
            $this->write($destination, ']');
        } finally {
            fclose($source);
            fclose($destination);
        }

        return $output;
    }

    private function cleanText(?string $value): string
    {
        return preg_replace('/^[\xEF\xBB\xBF]/', '', trim($value ?? '')) ?? '';
    }

    private function splitList(?string $value): array
    {
        $value = $this->cleanText($value);
        if ($value === '') {
            return [];
        }

        $items = array_map('trim', explode(',', $value));
        $items = array_values(array_filter($items, static fn(string $item): bool => $item !== ''));

        return array_values(array_unique($items));
    }

    private function parseDuration(?string $value): ?int
    {
        if (preg_match('/^(\d+)\s*sec/i', $this->cleanText($value), $matches)) {
            return (int) $matches[1];
        }

        return null;
    }

    private function extractVideoId(string $pageUrl): ?string
    {
        if (preg_match('/video\.([^.\/]+)/', $pageUrl, $matches)) {
            return $matches[1];
        }

        return null;
    }

    private function isBlankRow(array $row): bool
    {
        return count($row) === 1 && trim((string) ($row[0] ?? '')) === '';
    }

    private function write($stream, string $content): void
    {
        $offset = 0;
        $length = strlen($content);

        while ($offset < $length) {
            $written = fwrite($stream, substr($content, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Could not write JSON output.');
            }

            $offset += $written;
        }
    }
}
