<?php

declare(strict_types=1);

namespace Simp\Pindrop\Modules\image_style\src\Plugin;

use InvalidArgumentException;
use RuntimeException;
use Simp\Pindrop\Config\ConfigInterface;
use Simp\Pindrop\Config\ConfigManager;

/**
 * Reads, validates and writes image styles.
 *
 * Each style is one config file: {CONFIG}/image_style.{name}.yml
 *
 *   name: thumbnail
 *   label: Thumbnail
 *   description: Square thumbnail
 *   effects:
 *     - method: thumbnail
 *       args:
 *         width: 200
 *         height: 200
 */
class ImageStyleManager
{
    public const string PREFIX = 'image_style.';

    public const string NAME_PATTERN = '/^[a-z][a-z0-9_]{1,63}$/';

    /** File extensions an effect can write. */
    public const array EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'webp', 'bmp', 'gif', 'avif', 'tiff', 'ico', 'apng', 'mp4',
    ];

    private ConfigInterface $config;

    private static ?array $operations = null;

    public function __construct(?ConfigInterface $config = null)
    {
        $this->config = $config ?? new ConfigManager();
    }

    /* ------------------------------------------------------------- Config */

    public function configName(string $name): string
    {
        return self::PREFIX . $name;
    }

    public function isValidName(string $name): bool
    {
        return preg_match(self::NAME_PATTERN, $name) === 1;
    }

    /**
     * List every image style.
     *
     * @return array<string, array{name:string,label:string,description:string,effects:array}>
     */
    public function all(): array
    {
        $styles = [];

        foreach ($this->config->list() as $configName) {
            if (!str_starts_with($configName, self::PREFIX)) {
                continue;
            }

            $name = substr($configName, strlen(self::PREFIX));
            if (!$this->isValidName($name)) {
                continue;
            }

            $styles[$name] = $this->normalize($name, $this->config->all($configName));
        }

        ksort($styles);

        return $styles;
    }

    public function exists(string $name): bool
    {
        return $this->isValidName($name) && $this->config->exists($this->configName($name));
    }

    public function load(string $name): ?array
    {
        if (!$this->exists($name)) {
            return null;
        }

        return $this->normalize($name, $this->config->all($this->configName($name)));
    }

    /**
     * Validate and write one style. Throws InvalidArgumentException on bad data.
     */
    public function save(string $name, array $data): void
    {
        $style = $this->validate($name, $data);

        $written = $this->config->write($this->configName($name), [
            'name' => $style['name'],
            'label' => $style['label'],
            'description' => $style['description'],
            'stream_wrapper' => $style['stream_wrapper'],
            'base_path' => $style['base_path'],
            'effects' => $style['effects'],
        ]);

        if (!$written) {
            throw new RuntimeException('Could not write the config file for image style "' . $name . '".');
        }
    }

    public function delete(string $name): bool
    {
        if (!$this->exists($name)) {
            return false;
        }

        return $this->config->delete($this->configName($name));
    }

    /**
     * @return array{name:string,label:string,description:string,effects:array}
     */
    private function normalize(string $name, array $data): array
    {
        $effects = [];

        foreach (($data['effects'] ?? []) as $effect) {
            if (!is_array($effect) || empty($effect['method'])) {
                continue;
            }
            $effects[] = [
                'method' => (string) $effect['method'],
                'args' => is_array($effect['args'] ?? null) ? $effect['args'] : [],
            ];
        }

        return [
            'name' => $name,
            'label' => (string) ($data['label'] ?? $name),
            'description' => (string) ($data['description'] ?? ''),
            'stream_wrapper' => (string) ($data['stream_wrapper'] ?? 'public://'),
            'base_path' => (string) ($data['base_path'] ?? ''),
            'effects' => $effects,
        ];
    }

    /* ---------------------------------------------------------- Validation */

    /**
     * @return array{name:string,label:string,description:string,effects:array}
     * @throws InvalidArgumentException
     */
    public function validate(string $name, array $data): array
    {
        if (!$this->isValidName($name)) {
            throw new InvalidArgumentException(
                'The machine name must start with a letter and use only lowercase letters, digits and underscores (2 to 64 characters).'
            );
        }

        $label = trim((string) ($data['label'] ?? ''));
        if ($label === '') {
            throw new InvalidArgumentException('The label is required.');
        }
        if (mb_strlen($label) > 120) {
            throw new InvalidArgumentException('The label must be 120 characters or fewer.');
        }

        $description = trim((string) ($data['description'] ?? ''));
        if (mb_strlen($description) > 500) {
            throw new InvalidArgumentException('The description must be 500 characters or fewer.');
        }

        $rawEffects = $data['effects'] ?? [];
        if (!is_array($rawEffects) || $rawEffects === []) {
            throw new InvalidArgumentException('Add at least one effect.');
        }

        $operations = self::operations();
        $effects = [];

        foreach (array_values($rawEffects) as $index => $effect) {
            $number = $index + 1;

            if (!is_array($effect)) {
                throw new InvalidArgumentException("Effect {$number} is not valid.");
            }

            $method = trim((string) ($effect['method'] ?? ''));
            if ($method === '' || !isset($operations[$method])) {
                throw new InvalidArgumentException("Effect {$number}: unknown operation '{$method}'.");
            }

            $definition = $operations[$method];
            $rawArgs = is_array($effect['args'] ?? null) ? $effect['args'] : [];

            $args = [];
            foreach ($rawArgs as $key => $value) {
                if (!isset($definition['params'][$key])) {
                    if ($key === 'extension' && !empty($definition['ext'])) {
                        continue;
                    }
                    throw new InvalidArgumentException("Effect {$number} ({$method}): unknown argument '{$key}'.");
                }
                if (is_string($value)) {
                    $value = trim($value);
                }
                if ($value === '' || $value === null || $value === []) {
                    continue;
                }
                $args[$key] = $value;
            }

            // Universal "extension" argument for operations that write a file.
            if (array_key_exists('extension', $rawArgs) && !empty($definition['ext'])) {
                $extension = strtolower(ltrim(trim((string) $rawArgs['extension']), '.'));
                if ($extension !== '') {
                    if (!in_array($extension, self::EXTENSIONS, true)) {
                        throw new InvalidArgumentException(
                            "Effect {$number} ({$method}): unsupported extension '{$extension}'."
                        );
                    }
                    $args['extension'] = $extension;
                }
            }

            foreach ($definition['params'] as $paramName => $param) {
                $present = array_key_exists($paramName, $args);

                if (!$present) {
                    if (!empty($param['required'])) {
                        throw new InvalidArgumentException(
                            "Effect {$number} ({$method}): '{$param['label']}' is required."
                        );
                    }
                    continue;
                }

                $args[$paramName] = $this->coerce($param, $args[$paramName], $number, $method, $paramName);
            }

            if ($method === 'resize' && !isset($args['width']) && !isset($args['height'])) {
                throw new InvalidArgumentException(
                    "Effect {$number} (resize): give a width or a height."
                );
            }

            $effects[] = ['method' => $method, 'args' => $args];
        }

        $streamWrapper = trim((string) ($data['stream_wrapper'] ?? 'public://'));
        if ($streamWrapper === '') {
            $streamWrapper = 'public://';
        }
        $basePath = trim((string) ($data['base_path'] ?? ''));

        return [
            'name' => $name,
            'label' => $label,
            'description' => $description,
            'stream_wrapper' => $streamWrapper,
            'base_path' => $basePath,
            'effects' => $effects,
        ];
    }

    private function coerce(array $param, mixed $value, int $number, string $method, string $paramName): mixed
    {
        $where = "Effect {$number} ({$method}): '{$param['label']}'";
        $type = $param['type'] ?? 'string';

        if ($type === 'files') {
            if (is_string($value)) {
                $value = preg_split('/\r\n|\r|\n/', $value) ?: [];
            }
            if (!is_array($value)) {
                throw new InvalidArgumentException("{$where} must be a list of file URIs.");
            }
            $files = [];
            foreach ($value as $item) {
                $item = trim((string) $item);
                if ($item !== '') {
                    $files[] = $item;
                }
            }
            $min = (int) ($param['min_count'] ?? 1);
            if (count($files) < $min) {
                throw new InvalidArgumentException("{$where} needs at least {$min} file(s).");
            }
            return array_values($files);
        }

        if ($type === 'file') {
            $value = trim((string) $value);
            if ($value === '') {
                throw new InvalidArgumentException("{$where} is required.");
            }
            return $value;
        }

        if ($type === 'int') {
            if (!is_numeric($value) || (string) (int) $value !== (string) $value) {
                throw new InvalidArgumentException("{$where} must be a whole number.");
            }
            $value = (int) $value;
            if (isset($param['min']) && $value < $param['min']) {
                throw new InvalidArgumentException("{$where} must be at least {$param['min']}.");
            }
            if (isset($param['max']) && $value > $param['max']) {
                throw new InvalidArgumentException("{$where} must be at most {$param['max']}.");
            }
            return $value;
        }

        if ($type === 'float') {
            if (!is_numeric($value)) {
                throw new InvalidArgumentException("{$where} must be a number.");
            }
            $value = (float) $value;
            if (!is_finite($value)) {
                throw new InvalidArgumentException("{$where} must be a finite number.");
            }
            if (isset($param['min']) && $value < $param['min']) {
                throw new InvalidArgumentException("{$where} must be at least {$param['min']}.");
            }
            if (isset($param['max']) && $value > $param['max']) {
                throw new InvalidArgumentException("{$where} must be at most {$param['max']}.");
            }
            return $value;
        }

        if ($type === 'enum') {
            $value = (string) $value;
            if (!in_array($value, $param['options'] ?? [], true)) {
                throw new InvalidArgumentException(
                    "{$where} must be one of: " . implode(', ', $param['options'] ?? []) . '.'
                );
            }
            return $value;
        }

        if ($type === 'color') {
            $value = trim((string) $value);
            if (!preg_match('/^(#|0x)?[A-Za-z0-9]+(@(0|1|0?\.\d+))?$/', $value)) {
                throw new InvalidArgumentException("{$where} is not a valid colour.");
            }
            return $value;
        }

        // string
        $value = trim((string) $value);
        if (isset($param['max']) && mb_strlen($value) > $param['max']) {
            throw new InvalidArgumentException("{$where} must be {$param['max']} characters or fewer.");
        }
        if (!empty($param['pattern']) && !preg_match($param['pattern'], $value)) {
            throw new InvalidArgumentException("{$where} has an invalid value.");
        }
        return $value;
    }

    /* --------------------------------------------------------- Operations */

    /**
     * Every ImageProcessor operation, with its arguments, in call order.
     *
     * signature items:
     *   @input      the working image
     *   @output     the output file of this step
     *   @framesDir  a temporary folder (extractFrames)
     *   other       a parameter name from "params"
     *
     * @return array<string, array{label:string,group:string,ext:bool,output:bool,signature:array,params:array}>
     */
    public static function operations(): array
    {
        if (self::$operations !== null) {
            return self::$operations;
        }

        $positions = ['top-left', 'top-right', 'bottom-left', 'bottom-right', 'center'];

        return self::$operations = [
            /* Format */
            'convert' => [
                'label' => 'Convert format',
                'group' => 'Format',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output', 'quality'],
                'params' => [
                    'quality' => ['type' => 'int', 'min' => 1, 'max' => 100, 'label' => 'Quality (1-100)', 'hint' => 'Leave empty for the default.', 'default' => null],
                ],
            ],
            'compress' => [
                'label' => 'Compress',
                'group' => 'Format',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output', 'quality'],
                'params' => [
                    'quality' => ['type' => 'int', 'min' => 1, 'max' => 100, 'default' => 75, 'label' => 'Quality (1-100)'],
                ],
            ],
            'stripMetadata' => [
                'label' => 'Strip metadata',
                'group' => 'Format',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output'],
                'params' => [],
            ],

            /* Size */
            'resize' => [
                'label' => 'Resize (keep aspect ratio)',
                'group' => 'Size',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output', 'width', 'height'],
                'params' => [
                    'width' => ['type' => 'int', 'min' => 1, 'label' => 'Width', 'hint' => 'Give width or height, or both.'],
                    'height' => ['type' => 'int', 'min' => 1, 'label' => 'Height'],
                ],
            ],
            'fit' => [
                'label' => 'Fit inside box',
                'group' => 'Size',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output', 'maxW', 'maxH'],
                'params' => [
                    'maxW' => ['type' => 'int', 'min' => 1, 'required' => true, 'label' => 'Max width'],
                    'maxH' => ['type' => 'int', 'min' => 1, 'required' => true, 'label' => 'Max height'],
                ],
            ],
            'thumbnail' => [
                'label' => 'Thumbnail (fill crop)',
                'group' => 'Size',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output', 'width', 'height'],
                'params' => [
                    'width' => ['type' => 'int', 'min' => 1, 'required' => true, 'label' => 'Width'],
                    'height' => ['type' => 'int', 'min' => 1, 'required' => true, 'label' => 'Height'],
                ],
            ],
            'pad' => [
                'label' => 'Pad to canvas',
                'group' => 'Size',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output', 'width', 'height', 'color'],
                'params' => [
                    'width' => ['type' => 'int', 'min' => 1, 'required' => true, 'label' => 'Width'],
                    'height' => ['type' => 'int', 'min' => 1, 'required' => true, 'label' => 'Height'],
                    'color' => ['type' => 'color', 'default' => 'white', 'label' => 'Fill colour'],
                ],
            ],
            'border' => [
                'label' => 'Border',
                'group' => 'Size',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output', 'size', 'color'],
                'params' => [
                    'size' => ['type' => 'int', 'min' => 1, 'required' => true, 'label' => 'Size (px)'],
                    'color' => ['type' => 'color', 'default' => 'black', 'label' => 'Colour'],
                ],
            ],
            'crop' => [
                'label' => 'Crop',
                'group' => 'Size',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output', 'width', 'height', 'x', 'y'],
                'params' => [
                    'width' => ['type' => 'int', 'min' => 1, 'required' => true, 'label' => 'Width'],
                    'height' => ['type' => 'int', 'min' => 1, 'required' => true, 'label' => 'Height'],
                    'x' => ['type' => 'int', 'label' => 'X offset', 'hint' => 'Leave empty to centre.'],
                    'y' => ['type' => 'int', 'label' => 'Y offset', 'hint' => 'Leave empty to centre.'],
                ],
            ],

            /* Geometry */
            'rotate' => [
                'label' => 'Rotate',
                'group' => 'Geometry',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output', 'degrees', 'background'],
                'params' => [
                    'degrees' => ['type' => 'float', 'required' => true, 'label' => 'Degrees clockwise'],
                    'background' => ['type' => 'color', 'default' => 'black@0', 'label' => 'Background'],
                ],
            ],
            'flipHorizontal' => [
                'label' => 'Flip horizontal',
                'group' => 'Geometry',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output'],
                'params' => [],
            ],
            'flipVertical' => [
                'label' => 'Flip vertical',
                'group' => 'Geometry',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output'],
                'params' => [],
            ],

            /* Colour */
            'grayscale' => [
                'label' => 'Grayscale',
                'group' => 'Colour',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output'],
                'params' => [],
            ],
            'sepia' => [
                'label' => 'Sepia',
                'group' => 'Colour',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output'],
                'params' => [],
            ],
            'invert' => [
                'label' => 'Invert',
                'group' => 'Colour',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output'],
                'params' => [],
            ],
            'adjust' => [
                'label' => 'Adjust brightness and colour',
                'group' => 'Colour',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output', 'brightness', 'contrast', 'saturation', 'gamma'],
                'params' => [
                    'brightness' => ['type' => 'float', 'min' => -1, 'max' => 1, 'default' => 0, 'label' => 'Brightness (-1 to 1)'],
                    'contrast' => ['type' => 'float', 'min' => 0, 'max' => 2, 'default' => 1, 'label' => 'Contrast (0 to 2)'],
                    'saturation' => ['type' => 'float', 'min' => 0, 'max' => 3, 'default' => 1, 'label' => 'Saturation (0 to 3)'],
                    'gamma' => ['type' => 'float', 'min' => 0.1, 'max' => 10, 'default' => 1, 'label' => 'Gamma (0.1 to 10)'],
                ],
            ],
            'hue' => [
                'label' => 'Hue shift',
                'group' => 'Colour',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output', 'degrees'],
                'params' => [
                    'degrees' => ['type' => 'float', 'required' => true, 'label' => 'Degrees'],
                ],
            ],
            'autoLevels' => [
                'label' => 'Auto levels',
                'group' => 'Colour',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output'],
                'params' => [],
            ],
            'opacity' => [
                'label' => 'Opacity',
                'group' => 'Colour',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output', 'alpha'],
                'params' => [
                    'alpha' => ['type' => 'float', 'min' => 0, 'max' => 1, 'required' => true, 'label' => 'Alpha (0 = clear, 1 = solid)', 'hint' => 'Use PNG or WebP output.'],
                ],
            ],
            'removeColor' => [
                'label' => 'Remove colour',
                'group' => 'Colour',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output', 'color', 'similarity', 'blend'],
                'params' => [
                    'color' => ['type' => 'color', 'default' => '0x00FF00', 'label' => 'Colour to remove'],
                    'similarity' => ['type' => 'float', 'min' => 0.00001, 'max' => 1, 'default' => 0.1, 'label' => 'Similarity (0 to 1)'],
                    'blend' => ['type' => 'float', 'min' => 0, 'max' => 1, 'default' => 0.05, 'label' => 'Blend (0 to 1)'],
                ],
            ],

            /* Enhance */
            'blur' => [
                'label' => 'Blur',
                'group' => 'Enhance',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output', 'sigma'],
                'params' => [
                    'sigma' => ['type' => 'float', 'min' => 0, 'max' => 1024, 'default' => 5, 'label' => 'Strength (sigma)'],
                ],
            ],
            'sharpen' => [
                'label' => 'Sharpen',
                'group' => 'Enhance',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output', 'amount'],
                'params' => [
                    'amount' => ['type' => 'float', 'min' => -2, 'max' => 5, 'default' => 1.0, 'label' => 'Amount (-2 to 5)'],
                ],
            ],
            'denoise' => [
                'label' => 'Denoise',
                'group' => 'Enhance',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output', 'strength'],
                'params' => [
                    'strength' => ['type' => 'float', 'min' => 0, 'max' => 100, 'default' => 4, 'label' => 'Strength (0 to 100)'],
                ],
            ],
            'pixelate' => [
                'label' => 'Pixelate',
                'group' => 'Enhance',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output', 'block'],
                'params' => [
                    'block' => ['type' => 'int', 'min' => 2, 'default' => 10, 'label' => 'Block size (px)'],
                ],
            ],
            'vignette' => [
                'label' => 'Vignette',
                'group' => 'Enhance',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output'],
                'params' => [],
            ],
            'edges' => [
                'label' => 'Edges',
                'group' => 'Enhance',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output'],
                'params' => [],
            ],
            'applyFilter' => [
                'label' => 'Custom ffmpeg filter',
                'group' => 'Enhance',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output', 'filterGraph'],
                'params' => [
                    'filterGraph' => ['type' => 'string', 'required' => true, 'label' => 'Filter graph', 'hint' => 'Advanced. Use only trusted values.'],
                ],
            ],

            /* Overlay */
            'watermark' => [
                'label' => 'Watermark',
                'group' => 'Overlay',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', 'mark', '@output', 'position', 'margin', 'opacity'],
                'params' => [
                    'mark' => ['type' => 'file', 'required' => true, 'label' => 'Mark image URI', 'hint' => 'Example: public://uploads/logo.png'],
                    'position' => ['type' => 'enum', 'options' => $positions, 'default' => 'bottom-right', 'label' => 'Position'],
                    'margin' => ['type' => 'int', 'min' => 0, 'default' => 10, 'label' => 'Margin (px)'],
                    'opacity' => ['type' => 'float', 'min' => 0, 'max' => 1, 'default' => 1.0, 'label' => 'Opacity (0 to 1)'],
                ],
            ],
            'blend' => [
                'label' => 'Blend with image',
                'group' => 'Overlay',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', 'top', '@output', 'mode', 'opacity'],
                'params' => [
                    'top' => ['type' => 'file', 'required' => true, 'label' => 'Top image URI'],
                    'mode' => ['type' => 'enum', 'options' => ['average', 'multiply', 'screen', 'overlay', 'darken', 'lighten', 'difference', 'exclusion', 'addition', 'softlight', 'hardlight', 'burn', 'dodge', 'negation'], 'default' => 'average', 'label' => 'Blend mode'],
                    'opacity' => ['type' => 'float', 'min' => 0, 'max' => 1, 'default' => 1.0, 'label' => 'Opacity (0 to 1)'],
                ],
            ],
            'text' => [
                'label' => 'Draw text',
                'group' => 'Overlay',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output', 'text', 'fontFile', 'size', 'color', 'position', 'margin'],
                'params' => [
                    'text' => ['type' => 'string', 'required' => true, 'max' => 500, 'label' => 'Text'],
                    'fontFile' => ['type' => 'file', 'required' => true, 'label' => 'Font file', 'hint' => 'Path or URI of a .ttf/.otf file.'],
                    'size' => ['type' => 'int', 'min' => 1, 'default' => 32, 'label' => 'Font size'],
                    'color' => ['type' => 'color', 'default' => 'white', 'label' => 'Colour'],
                    'position' => ['type' => 'enum', 'options' => $positions, 'default' => 'bottom-left', 'label' => 'Position'],
                    'margin' => ['type' => 'int', 'min' => 0, 'default' => 10, 'label' => 'Margin (px)'],
                ],
            ],

            /* Multi-image */
            'stackHorizontal' => [
                'label' => 'Stack side by side',
                'group' => 'Multi-image',
                'ext' => true,
                'output' => true,
                'signature' => ['inputs', '@output', 'height'],
                'params' => [
                    'inputs' => ['type' => 'files', 'required' => true, 'min_count' => 2, 'label' => 'Image URIs', 'hint' => 'One URI per line, at least two.'],
                    'height' => ['type' => 'int', 'min' => 1, 'default' => 400, 'label' => 'Height'],
                ],
            ],
            'stackVertical' => [
                'label' => 'Stack top to bottom',
                'group' => 'Multi-image',
                'ext' => true,
                'output' => true,
                'signature' => ['inputs', '@output', 'width'],
                'params' => [
                    'inputs' => ['type' => 'files', 'required' => true, 'min_count' => 2, 'label' => 'Image URIs', 'hint' => 'One URI per line, at least two.'],
                    'width' => ['type' => 'int', 'min' => 1, 'default' => 400, 'label' => 'Width'],
                ],
            ],
            'grid' => [
                'label' => 'Grid collage',
                'group' => 'Multi-image',
                'ext' => true,
                'output' => true,
                'signature' => ['inputs', '@output', 'columns', 'cellW', 'cellH'],
                'params' => [
                    'inputs' => ['type' => 'files', 'required' => true, 'min_count' => 2, 'label' => 'Image URIs', 'hint' => 'One URI per line, at least two.'],
                    'columns' => ['type' => 'int', 'min' => 1, 'default' => 3, 'label' => 'Columns'],
                    'cellW' => ['type' => 'int', 'min' => 1, 'default' => 300, 'label' => 'Cell width'],
                    'cellH' => ['type' => 'int', 'min' => 1, 'default' => 300, 'label' => 'Cell height'],
                ],
            ],
            'animate' => [
                'label' => 'Animate images',
                'group' => 'Multi-image',
                'ext' => true,
                'output' => true,
                'signature' => ['inputs', '@output', 'secondsPerImage', 'width', 'height'],
                'params' => [
                    'inputs' => ['type' => 'files', 'required' => true, 'min_count' => 1, 'label' => 'Image URIs', 'hint' => 'One URI per line.'],
                    'secondsPerImage' => ['type' => 'float', 'min' => 0.01, 'default' => 1.0, 'label' => 'Seconds per image'],
                    'width' => ['type' => 'int', 'min' => 1, 'default' => 640, 'label' => 'Width'],
                    'height' => ['type' => 'int', 'min' => 1, 'default' => 480, 'label' => 'Height'],
                    'extension' => ['type' => 'enum', 'options' => ['gif', 'webp', 'apng', 'mp4'], 'label' => 'Output format'],
                ],
            ],

            /* Video */
            'extractFrame' => [
                'label' => 'Extract frame',
                'group' => 'Video',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output', 'second'],
                'params' => [
                    'second' => ['type' => 'float', 'min' => 0, 'default' => 0, 'label' => 'Position (seconds)'],
                ],
            ],
            'extractFrames' => [
                'label' => 'Extract frames (analysis)',
                'group' => 'Video',
                'ext' => false,
                'output' => false,
                'signature' => ['@input', '@framesDir', 'fps', 'format'],
                'params' => [
                    'fps' => ['type' => 'float', 'min' => 0.01, 'label' => 'Frames per second', 'hint' => 'Leave empty for every frame.'],
                    'format' => ['type' => 'enum', 'options' => ['png', 'jpg', 'bmp', 'tiff'], 'default' => 'png', 'label' => 'Frame format'],
                ],
            ],
            'spriteSheet' => [
                'label' => 'Sprite sheet',
                'group' => 'Video',
                'ext' => true,
                'output' => true,
                'signature' => ['@input', '@output', 'columns', 'rows', 'tileWidth', 'fps'],
                'params' => [
                    'columns' => ['type' => 'int', 'min' => 1, 'default' => 4, 'label' => 'Columns'],
                    'rows' => ['type' => 'int', 'min' => 1, 'default' => 4, 'label' => 'Rows'],
                    'tileWidth' => ['type' => 'int', 'min' => 1, 'default' => 160, 'label' => 'Tile width'],
                    'fps' => ['type' => 'float', 'min' => 0.01, 'default' => 1, 'label' => 'Frames per second'],
                ],
            ],

            /* Analysis (no output file; the result is recorded) */
            'probe' => [
                'label' => 'Probe (analysis)',
                'group' => 'Analysis',
                'ext' => false,
                'output' => false,
                'signature' => ['@input'],
                'params' => [],
            ],
            'info' => [
                'label' => 'Info (analysis)',
                'group' => 'Analysis',
                'ext' => false,
                'output' => false,
                'signature' => ['@input'],
                'params' => [],
            ],
            'isImage' => [
                'label' => 'Is image (analysis)',
                'group' => 'Analysis',
                'ext' => false,
                'output' => false,
                'signature' => ['@input'],
                'params' => [],
            ],
            'compare' => [
                'label' => 'Compare (analysis)',
                'group' => 'Analysis',
                'ext' => false,
                'output' => false,
                'signature' => ['@input', 'second'],
                'params' => [
                    'second' => ['type' => 'file', 'required' => true, 'label' => 'Second image URI'],
                ],
            ],
        ];
    }

    /**
     * Operation definitions grouped by group name, for the UI.
     *
     * @return array<string, array<string, array>>
     */
    public static function groupedOperations(): array
    {
        $groups = [];
        foreach (self::operations() as $method => $definition) {
            $groups[$definition['group']][$method] = $definition;
        }
        return $groups;
    }
}
