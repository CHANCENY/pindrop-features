<?php

namespace Simp\Pindrop\Modules\xvideos\src\Service;

/**
 * Splits a large CSV file into smaller CSV chunk files.
 */
class SpliterService
{
    /**
     * The path to the source CSV file.
     */
    protected string $large_csv_file;

    /**
     * The chunk files created by split().
     *
     * @var array
     */
    protected array $chunk_csv_files;

    /**
     * The maximum chunk size in bytes.
     */
    protected int|float $chunk_file_size = 5;

    /**
     * Constructs a CSV splitter.
     *
     * @param string|null $large_file
     *   Optional path to the source CSV file.
     */
    public function __construct(?string $large_file = null)
    {
        $this->chunk_csv_files = [];

        if ($large_file) {
            $this->large_csv_file = $large_file;
        }

        $this->chunk_file_size = (float) $this->chunk_file_size * 1024 * 1024;
    }

    /**
     * Sets the maximum size of each output chunk.
     *
     * @param int $mb_size
     *   The chunk size in megabytes.
     *
     * @return $this
     */
    public function setChunkSize(int $mb_size): SpliterService
    {
        $this->chunk_file_size = (float) $mb_size * 1024 * 1024;
        return $this;
    }

    /**
     * Sets the source CSV file.
     *
     * @param string $path
     *   The path to the source file.
     *
     * @return $this
     *
     * @throws \Exception
     *   Thrown when the file does not exist.
     */
    public function setLargeFileCSV(string $path): SpliterService
    {
        if (!file_exists($path))
            throw new \Exception("File path does not exist");
        $type = mime_content_type($path);

        if (
            strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'csv'
            && !in_array($type, ['text/csv', 'plain/csv', 'application/csv'], true)
        ) {
            throw new \InvalidArgumentException("File is not a CSV file: {$path}");
        }

        $this->large_csv_file = $path;
        return $this;
    }

    /**
     * Splits the source CSV file into chunks in the given output directory.
     *
     * @param string $outputDir
     *   The directory where chunk files will be created.
     *
     * @return $this
     *
     * @throws \Exception
     *   Thrown when the chunk size is invalid or a file operation fails.
     */
    public function split(string $outputDir): SpliterService
    {
        if ($this->chunk_file_size === null || !is_numeric($this->chunk_file_size) || !is_finite((float) $this->chunk_file_size) || (float) $this->chunk_file_size <= 0) {
            return $this;
        }

        if (!is_finite($this->chunk_file_size) || $this->chunk_file_size > PHP_INT_MAX) {
            throw new \Exception("Maximum size is too large.");
        }
        $maxBytes = (int) ceil($this->chunk_file_size);

        if (!is_readable($this->large_csv_file)) {
            throw new \Exception("Cannot read input file: {$this->large_csv_file}");
        }
        if (!is_dir($outputDir) || !is_writable($outputDir)) {
            throw new \Exception("Output directory does not exist or is not writable: {$outputDir}");
        }

        $source = fopen($this->large_csv_file, 'rb');
        $recordBuffer = fopen('php://temp', 'w+b');
        if ($source === false || $recordBuffer === false) {
            if (is_resource($source)) {
                fclose($source);
            }
            if (is_resource($recordBuffer)) {
                fclose($recordBuffer);
            }
            throw new \Exception("Could not open input or temporary record buffer.");
        }

        $inputBase = pathinfo($this->large_csv_file, PATHINFO_FILENAME);
        $outputDir = rtrim($outputDir, DIRECTORY_SEPARATOR) ?: DIRECTORY_SEPARATOR;
        $partNumber = 0;
        $rowCount = 0;
        $oversizedRows = 0;
        $output = null;
        $outputPath = null;
        $outputBytes = 0;

        while (($row = fgetcsv($source, 0, ';', '"', '\\')) !== false) {
            if (!ftruncate($recordBuffer, 0) || rewind($recordBuffer) === false) {
                throw new \Exception("Could not reset the temporary record buffer.");
            }

            $recordLength = fputcsv($recordBuffer, $row, ';', '"', '\\', "\n");
            if ($recordLength === false) {
                throw new \Exception("Could not serialize CSV record " . $rowCount + 1);
            }

            if ($output !== null && $outputBytes > 0 && $outputBytes + $recordLength > $maxBytes) {
                fclose($output);
                $output = null;
                $outputBytes = 0;
            }

            if ($output === null) {
                $partNumber++;
                $outputPath = $outputDir . DIRECTORY_SEPARATOR
                    . $inputBase . '-part-' . str_pad((string) $partNumber, 3, '0', STR_PAD_LEFT) . '.csv';
                $output = fopen($outputPath, 'xb');
                if ($output === false) {
                    throw new \Exception("Cannot create output file (it may already exist): {$outputPath}");
                }
                $this->chunk_csv_files[] = $outputPath;
            }

            if ($recordLength > $maxBytes) {
                $oversizedRows++;
            }

            if (rewind($recordBuffer) === false) {
                throw new \Exception("Could not rewind the temporary record buffer.");
            }
            $written = stream_copy_to_stream($recordBuffer, $output);
            if ($written === false || $written !== $recordLength) {
                throw new \Exception("Could not fully write CSV record " . $rowCount + 1);
            }

            $outputBytes += $written;
            $rowCount++;
        }

        if (!feof($source)) {
            throw new \Exception("Error while reading input file: {$this->large_csv_file}");
        }

        if (is_resource($output)) {
            fclose($output);
        }
        fclose($recordBuffer);
        fclose($source);
        return $this;
    }

    /**
     * Gets the chunk files generated by split().
     *
     * @return array
     *   The generated chunk files.
     */
    public function getChunkFiles(): array 
    {
        return $this->chunk_csv_files;
    }

}
