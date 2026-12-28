<?php

declare(strict_types=1);

namespace Simp\Pindrop\Modules\image_style\src\Plugin;

use RuntimeException;
use Simp\Pindrop\FileSystem\FileSystemService;
use Simp\Pindrop\FileSystem\ImageProcessor;

/**
 * Runs image style effects with ImageProcessor.
 *
 * Derivatives live inside the same stream scheme as the source file:
 *   public://uploads/a.jpg  ->  public://styles/{style}/uploads/a.jpg
 */
class Style
{
    public const string STYLES_DIRECTORY = 'styles';

    public function __construct(
        private ImageStyleManager $manager,
        private ImageProcessor $processor,
        private FileSystemService $filesystem
    ) {
    }

    /* -------------------------------------------------------- Derivatives */

    /**
     * Path of one derivative. Null when the source URI has no stream scheme.
     */
    public function derivativeUri(string $styleName, string $sourceUri, ?string $extension = null, ?string $streamWrapper = null): ?string
    {
        $parts = $this->splitUri($sourceUri);
        if ($parts === null) {
            return null;
        }

        [$scheme, $relative] = $parts;
        if (is_string($streamWrapper) && $streamWrapper !== '') {
            if (preg_match('#^([a-z0-9+.\-]+)://#i', $streamWrapper, $match)) {
                $scheme = strtolower($match[1]);
            }
        }
        $extension ??= pathinfo($relative, PATHINFO_EXTENSION);
        $base = $this->relativeWithoutExtension($relative);

        return $scheme . '://' . self::STYLES_DIRECTORY . '/' . $styleName . '/' . $base
            . ($extension !== '' ? '.' . $extension : '');
    }

    /**
     * Every derivative file that exists for a source URI.
     *
     * @return array<int, array{style:string, uri:string}>
     */
    public function derivativeFiles(string $sourceUri): array
    {
        $parts = $this->splitUri($sourceUri);
        if ($parts === null) {
            return [];
        }

        [$scheme, $relative] = $parts;
        $base = pathinfo($relative, PATHINFO_FILENAME);
        $dir = dirname($relative);
        $dir = $dir === '.' ? '' : $dir;

        $stylesRoot = $scheme . '://' . self::STYLES_DIRECTORY;
        $stylesRootLocal = $this->localPath($stylesRoot);

        if (!is_dir($stylesRootLocal)) {
            return [];
        }

        $found = [];
        foreach (scandir($stylesRootLocal) ?: [] as $styleName) {
            if ($styleName === '.' || $styleName === '..') {
                continue;
            }
            if (!is_dir($stylesRootLocal . DIRECTORY_SEPARATOR . $styleName)) {
                continue;
            }

            $targetDir = $stylesRoot . '/' . $styleName . ($dir !== '' ? '/' . $dir : '');
            $targetDirLocal = $this->localPath($targetDir);
            if (!is_dir($targetDirLocal)) {
                continue;
            }

            foreach (scandir($targetDirLocal) ?: [] as $file) {
                if ($file === $base || str_starts_with($file, $base . '.')) {
                    if (is_file($targetDirLocal . DIRECTORY_SEPARATOR . $file)) {
                        $found[] = [
                            'style' => $styleName,
                            'uri' => $targetDir . '/' . $file,
                        ];
                    }
                }
            }
        }

        return $found;
    }

    public function styledUri(string $styleName, string $sourceUri): ?string
    {
        $style = $this->manager->load($styleName);
        if ($style === null) {
            return null;
        }

        $extension = $this->finalExtension($style['effects'], pathinfo($sourceUri, PATHINFO_EXTENSION));
        $streamWrapper = $style['stream_wrapper'] ?? null;

        return $this->derivativeUri(
            $styleName,
            $sourceUri,
            $extension !== '' ? $extension : null,
            is_string($streamWrapper) ? $streamWrapper : null
        );
    }

    public function derivativeExists(string $styleName, string $sourceUri): bool
    {
        $style = $this->manager->load($styleName);
        if ($style === null) {
            return false;
        }

        $extension = $this->finalExtension($style['effects'], pathinfo($sourceUri, PATHINFO_EXTENSION));
        $streamWrapper = $style['stream_wrapper'] ?? null;
        $uri = $this->derivativeUri($styleName, $sourceUri, $extension, is_string($streamWrapper) ? $streamWrapper : null);

        return $uri !== null && is_file($this->localPath($uri));
    }

    /* ------------------------------------------------------------ Actions */

    public function isAvailable(): bool
    {
        return $this->processor->isAvailable();
    }

    public function processor(): ImageProcessor
    {
        return $this->processor;
    }

    /**
     * Create all missing derivatives for one source file.
     *
     * @param string[]|null $onlyStyles Limit to these style names.
     * @return array<int, array{style:string, uri:string, status:string, message:string}>
     */
    public function generateForUri(string $sourceUri, ?array $onlyStyles = null): array
    {
        $results = [];

        if (!$this->isAvailable()) {
            return $results;
        }

        $sourceLocal = $this->localPath($sourceUri);
        if (!is_file($sourceLocal)) {
            return $results;
        }

        try {
            if (!$this->processor->isImage($sourceLocal)) {
                return $results;
            }
        } catch (\Throwable) {
            return $results;
        }

        $styles = $this->manager->all();
        if ($onlyStyles !== null) {
            $styles = array_intersect_key($styles, array_flip($onlyStyles));
        }

        foreach ($styles as $name => $style) {
            $extension = $this->finalExtension($style['effects'], pathinfo($sourceUri, PATHINFO_EXTENSION));
            $streamWrapper = $style['stream_wrapper'] ?? null;
            $derivative = $this->derivativeUri($name, $sourceUri, $extension, is_string($streamWrapper) ? $streamWrapper : null);

            if ($derivative === null) {
                continue;
            }

            if (is_file($this->localPath($derivative))) {
                $results[] = ['style' => $name, 'uri' => $derivative, 'status' => 'skipped', 'message' => 'Already exists.'];
                continue;
            }

            try {
                $this->applyEffects($sourceLocal, $derivative, $style['effects']);
                $results[] = ['style' => $name, 'uri' => $derivative, 'status' => 'created', 'message' => ''];
            } catch (\Throwable $e) {
                $results[] = ['style' => $name, 'uri' => $derivative, 'status' => 'failed', 'message' => $e->getMessage()];
            }
        }

        return $results;
    }

    /**
     * Run one style on one source URI and return the derivative URI.
     *
     * @throws RuntimeException
     */
    public function run(string $styleName, string $sourceUri): string
    {
        $style = $this->manager->load($styleName);
        if ($style === null) {
            throw new RuntimeException("Image style '{$styleName}' does not exist.");
        }
        if (!$this->isAvailable()) {
            throw new RuntimeException('ffmpeg and ffprobe are not available.');
        }

        $sourceLocal = $this->localPath($sourceUri);
        if (!is_file($sourceLocal)) {
            throw new RuntimeException("Source file not found: {$sourceUri}");
        }
        if (!$this->processor->isImage($sourceLocal)) {
            throw new RuntimeException("The source is not an image: {$sourceUri}");
        }

        $extension = $this->finalExtension($style['effects'], pathinfo($sourceUri, PATHINFO_EXTENSION));
        $streamWrapper = $style['stream_wrapper'] ?? null;
        $derivative = $this->derivativeUri($styleName, $sourceUri, $extension, is_string($streamWrapper) ? $streamWrapper : null);
        if ($derivative === null) {
            throw new RuntimeException('Only stream URIs (for example public://) can have derivatives.');
        }

        $this->applyEffects($sourceLocal, $derivative, $style['effects']);

        return $derivative;
    }

    public function deleteDerivatives(string $sourceUri): int
    {
        $deleted = 0;

        foreach ($this->derivativeFiles($sourceUri) as $file) {
            $local = $this->localPath($file['uri']);
            if (is_file($local) && @unlink($local)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    public function moveDerivatives(string $oldUri, string $newUri): int
    {
        $moved = 0;

        foreach ($this->derivativeFiles($oldUri) as $file) {
            $parts = $this->splitUri($newUri);
            if ($parts === null) {
                break;
            }

            $oldParts = $this->splitUri($file['uri']);
            $relativeAfterStyle = $oldParts !== null
                ? substr($oldParts[1], strlen(self::STYLES_DIRECTORY . '/' . $file['style'] . '/'))
                : '';

            $extension = pathinfo($relativeAfterStyle, PATHINFO_EXTENSION);
            $styleDef = $this->manager->load($file['style']);
            $styleWrapper = is_array($styleDef) && is_string($styleDef['stream_wrapper'] ?? null) ? $styleDef['stream_wrapper'] : null;
            $target = $this->derivativeUri(
                $file['style'],
                $newUri,
                $extension !== '' ? $extension : null,
                $styleWrapper
            );
            if ($target === null) {
                continue;
            }

            $from = $this->localPath($file['uri']);
            $to = $this->localPath($target);
            if (!is_file($from)) {
                continue;
            }

            if (!is_dir(dirname($to))) {
                @mkdir(dirname($to), 0775, true);
            }

            if (@rename($from, $to)) {
                $moved++;
            }
        }

        return $moved;
    }

    /* ------------------------------------------------------------ Pipeline */

    /**
     * Apply a list of effects to one file and write the result to $derivativeUri.
     *
     * @throws RuntimeException
     */
    public function applyEffects(string $sourceLocal, string $derivativeUri, array $effects): void
    {
        $operations = ImageStyleManager::operations();

        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'image_style_' . bin2hex(random_bytes(6));
        if (!mkdir($tmpDir, 0700, true) && !is_dir($tmpDir)) {
            throw new RuntimeException('Could not create a temporary folder for image processing.');
        }

        try {
            $sourceExt = strtolower(pathinfo($sourceLocal, PATHINFO_EXTENSION)) ?: 'png';
            $current = $sourceLocal;
            $workExt = $sourceExt;
            $wrote = false;
            $step = 0;

            foreach (array_values($effects) as $effect) {
                $method = (string) ($effect['method'] ?? '');
                if (!isset($operations[$method])) {
                    throw new RuntimeException("Unknown operation '{$method}'.");
                }

                $definition = $operations[$method];
                $args = is_array($effect['args'] ?? null) ? $effect['args'] : [];

                $step++;
                $writes = !empty($definition['output']);
                $nextExt = $writes
                    ? (isset($args['extension']) ? (string) $args['extension'] : $workExt)
                    : $workExt;

                $output = $tmpDir . DIRECTORY_SEPARATOR . 'step_' . $step . '_' . bin2hex(random_bytes(4))
                    . ($nextExt !== '' ? '.' . $nextExt : '');

                $callArgs = [];
                foreach ($definition['signature'] as $item) {
                    if ($item === '@input') {
                        $callArgs[] = $current;
                    } elseif ($item === '@output') {
                        $callArgs[] = $output;
                    } elseif ($item === '@framesDir') {
                        $framesDir = $tmpDir . DIRECTORY_SEPARATOR . 'frames_' . $step;
                        if (!is_dir($framesDir)) {
                            mkdir($framesDir, 0700, true);
                        }
                        $callArgs[] = $framesDir;
                    } elseif (array_key_exists($item, $args)) {
                        $param = $definition['params'][$item] ?? [];
                        $callArgs[] = $this->resolveArg($param, $args[$item]);
                    } elseif (array_key_exists('default', $definition['params'][$item] ?? [])) {
                        $callArgs[] = $definition['params'][$item]['default'];
                    } else {
                        $callArgs[] = null;
                    }
                }

                $result = $this->processor->$method(...$callArgs);

                if ($writes) {
                    if (!is_string($result) || !is_file($result)) {
                        throw new RuntimeException("Operation '{$method}' did not write an output file.");
                    }
                    $current = $result;
                    $workExt = $nextExt;
                    $wrote = true;
                }
            }

            $content = file_get_contents($current);
            if ($content === false) {
                throw new RuntimeException('Could not read the processed file.');
            }

            $target = $this->localPath($derivativeUri);
            $parent = dirname($target);
            if (!is_dir($parent) && !mkdir($parent, 0775, true) && !is_dir($parent)) {
                throw new RuntimeException('Could not create the derivative folder.');
            }

            $tmpTarget = $parent . DIRECTORY_SEPARATOR . '.tmp_' . bin2hex(random_bytes(6));
            if (file_put_contents($tmpTarget, $content) === false) {
                throw new RuntimeException('Could not write the derivative file.');
            }

            if (!rename($tmpTarget, $target)) {
                @unlink($tmpTarget);
                throw new RuntimeException('Could not move the derivative file into place.');
            }
        } finally {
            $this->removeDirectory($tmpDir);
        }
    }

    /**
     * Extension of the file the last writing effect produces.
     */
    public function finalExtension(array $effects, string $default = ''): string
    {
        $operations = ImageStyleManager::operations();
        $extension = strtolower($default);

        foreach ($effects as $effect) {
            $method = (string) ($effect['method'] ?? '');
            if (!isset($operations[$method]) || empty($operations[$method]['output'])) {
                continue;
            }
            $args = is_array($effect['args'] ?? null) ? $effect['args'] : [];
            if (!empty($args['extension'])) {
                $extension = strtolower((string) $args['extension']);
            }
        }

        return $extension;
    }

    /* ------------------------------------------------------------- Helpers */

    private function resolveArg(array $param, mixed $value): mixed
    {
        $type = $param['type'] ?? 'string';

        if ($type === 'file') {
            return $this->localPath((string) $value);
        }

        if ($type === 'files') {
            $paths = [];
            foreach ((array) $value as $uri) {
                $paths[] = $this->localPath((string) $uri);
            }
            return $paths;
        }

        return $value;
    }

    /**
     * @return array{0:string,1:string}|null [scheme, relative path]
     */
    private function splitUri(string $uri): ?array
    {
        if (!preg_match('#^([a-z0-9+.\-]+)://(.*)$#i', $uri, $match)) {
            return null;
        }

        return [strtolower($match[1]), ltrim($match[2], '/')];
    }

    private function relativeWithoutExtension(string $relative): string
    {
        $extension = pathinfo($relative, PATHINFO_EXTENSION);

        return $extension !== ''
            ? substr($relative, 0, -(strlen($extension) + 1))
            : $relative;
    }

    /**
     * Local file system path for a stream URI or a plain path.
     */
    public function localPath(string $uri): string
    {
        if (!str_contains($uri, '://')) {
            return $uri;
        }

        $resolved = $this->filesystem->getFileSystem()->resolvedRealPath($uri);

        return is_string($resolved) && $resolved !== '' ? $resolved : $uri;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $item;
            is_dir($path) ? $this->removeDirectory($path) : @unlink($path);
        }

        @rmdir($directory);
    }
}
