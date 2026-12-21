<?php

namespace Simp\Pindrop\Modules\xvideos\src\Service;

use RuntimeException;
use Simp\Pindrop\FileSystem\FileSystemService;
use ZipArchive;

class ZipDownloader
{
    public function __construct(protected FileSystemService $fileSystemService)
    {
    }

    /**
     * Downloads a ZIP file from a URL and extracts it into a target directory.
     *
     * @param string $url       The URL of the ZIP file.
     * @param string $extractTo The destination directory path.
     * @return bool             True on success.
     * @throws RuntimeException If downloading, directory creation, or extraction fails.
     */
    function downloadAndExtractZip(string $url, string $extractTo): bool
    {
        $extractTo = $this->fileSystemService->getFileSystem()->resolvedRealPath($extractTo);
       
        // 1. Ensure the target directory exists
        if (!is_dir($extractTo) && !mkdir($extractTo, 0755, true) && !is_dir($extractTo)) {
            throw new RuntimeException("Failed to create target directory: {$extractTo}");
        }

        // 2. Create a temporary file to hold the downloaded ZIP
        $tempFile = tempnam(sys_get_temp_dir(), 'zip_dl_');
        if ($tempFile === false) {
            throw new RuntimeException('Unable to create temporary file.');
        }

        $fp = fopen($tempFile, 'wb');
        if ($fp === false) {
            @unlink($tempFile);
            throw new RuntimeException("Unable to open temporary file for writing: {$tempFile}");
        }

        // 3. Download the file using cURL (streams directly to disk to save memory)
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => 300, // 5 minutes timeout for larger files
            CURLOPT_FAILONERROR => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT => 'PHP-Zip-Downloader/1.0',
        ]);

        $success = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        curl_close($ch);
        fclose($fp);

        if (!$success || $httpCode >= 400) {
            @unlink($tempFile);
            throw new RuntimeException("Download failed (HTTP {$httpCode}): {$curlError}");
        }

        // 4. Open and extract the ZIP archive
        $zip = new ZipArchive();
        $openResult = $zip->open($tempFile);

        if ($openResult !== true) {
            @unlink($tempFile);
            throw new RuntimeException("Failed to open ZIP archive. ZipArchive error code: {$openResult}");
        }

        // Prevent Zip Slip path traversal vulnerabilities
        $realExtractPath = realpath($extractTo);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entryName = $zip->getNameIndex($i);
            if (str_contains($entryName, '../') || str_contains($entryName, '..\\')) {
                $zip->close();
                @unlink($tempFile);
                throw new RuntimeException("Security error: Malicious path detected in ZIP ({$entryName})");
            }
        }

        if (!$zip->extractTo($realExtractPath)) {
            $zip->close();
            @unlink($tempFile);
            throw new RuntimeException("Failed to extract ZIP contents to: {$extractTo}");
        }

        // 5. Cleanup
        $zip->close();
        @unlink($tempFile);

        return true;
    }
}
