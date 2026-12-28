<?php

declare(strict_types=1);

namespace Simp\Pindrop\Modules\image_style\src\Routes;

use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use Simp\Pindrop\Controller\ControllerBase;
use Simp\Pindrop\Message\Message;
use Simp\Pindrop\Modules\image_style\src\Plugin\ImageStyleManager;
use Simp\Pindrop\Modules\image_style\src\Plugin\Style;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class ImageStyleController extends ControllerBase
{
    private const string BASE = '/admin/image-styles';
    private const string CSRF_KEY = '_image_style_csrf';

    private static array $statusMessages = [
        'created' => 'The image style was created.',
        'updated' => 'The image style was saved.',
        'deleted' => 'The image style was deleted.',
    ];

    public function __construct(
        private ImageStyleManager $manager,
        private Style $style
    ) {
        parent::__construct();
    }

    public static function create(ContainerInterface $container): static
    {
        return new static(
            $container->get('image_style.manager'),
            $container->get('image_style.style')
        );
    }

    /* --------------------------------------------------------------- List */

    public function index(Request $request, string $route_name, array $options): Response
    {
        $styles = [];
        foreach ($this->manager->all() as $style) {
            $style['effect_count'] = count($style['effects']);
            $styles[] = $style;
        }

        $statusKey = (string) $request->query->get('status', '');
        $error = trim((string) $request->query->get('error', ''));

        return $this->renderTwig('@image_style/list.html.twig', [
            'page_title' => 'Image Styles',
            'styles' => $styles,
            'processor_available' => $this->style->isAvailable(),
            'status_message' => self::$statusMessages[$statusKey] ?? null,
            'error' => $error !== '' ? $error : null,
            'create_url' => self::BASE . '/create',
        ]);
    }

    /* ------------------------------------------------------------- Create */

    public function createStyle(Request $request, string $route_name, array $options): Response
    {
        $submitted = [
            'name' => '',
            'label' => '',
            'description' => '',
            'stream_wrapper' => 'public://',
            'base_path' => '',
            'effects' => [
                ['method' => 'thumbnail', 'args' => ['width' => '200', 'height' => '200']],
            ],
        ];
        $error = null;

        if ($request->isMethod('POST')) {
            $submitted = $this->submittedStyle($request);

            if (!$this->isValidCsrf($request)) {
                $error = 'Your form token is invalid or has expired. Reload the page and try again.';
            } else {
                try {
                    $this->manager->save($submitted['name'], $submitted);
                    Message::info('The image style was created.');

                    return new RedirectResponse(self::BASE . '?' . http_build_query(['status' => 'created']));
                } catch (InvalidArgumentException $e) {
                    $error = $e->getMessage();
                } catch (\Throwable $e) {
                    $error = 'Could not save the image style: ' . $e->getMessage();
                }
            }
        }

        return $this->renderTwig('@image_style/form.html.twig', [
            'page_title' => 'Create image style',
            'mode' => 'create',
            'name' => (string) $submitted['name'],
            'label' => (string) $submitted['label'],
            'description' => (string) ($submitted['description'] ?? ''),
            'stream_wrapper' => (string) ($submitted['stream_wrapper'] ?? 'public://'),
            'base_path' => (string) ($submitted['base_path'] ?? ''),
            'effects' => $submitted['effects'],
            'form_action' => self::BASE . '/create',
            'cancel_url' => self::BASE,
            'csrf_token' => $this->csrfToken($request),
            'error' => $error,
            'processor_available' => $this->style->isAvailable(),
            'operations_json' => $this->operationsJson(),
            'effects_json' => $this->jsonForScript($submitted['effects']),
        ]);
    }

    /* --------------------------------------------------------------- View */

    public function view(Request $request, string $route_name, array $options): Response
    {
        $name = (string) ($request->query->get('name') ?? $options['name'] ?? '');
        $style = $this->manager->load($name);

        if ($style === null) {
            return new RedirectResponse(self::BASE . '?' . http_build_query(['error' => "Image style '{$name}' was not found."]));
        }

        $operations = ImageStyleManager::operations();
        $rows = [];
        foreach ($style['effects'] as $index => $effect) {
            $definition = $operations[$effect['method']] ?? null;
            $args = [];
            foreach ($effect['args'] as $key => $value) {
                if (is_array($value)) {
                    $value = implode("\n", $value);
                }
                $label = $definition['params'][$key]['label'] ?? $key;
                $args[] = ['label' => $label, 'value' => (string) $value];
            }
            $rows[] = [
                'number' => $index + 1,
                'method' => $effect['method'],
                'label' => $definition['label'] ?? $effect['method'],
                'args' => $args,
            ];
        }

        $sourceExt = 'jpg';
        $finalExt = $this->style->finalExtension($style['effects'], $sourceExt);
        $wrapper = (string) ($style['stream_wrapper'] ?? 'public://');

        return $this->renderTwig('@image_style/view.html.twig', [
            'page_title' => 'Image style: ' . $style['label'],
            'style' => $style,
            'rows' => $rows,
            'derivative_pattern' => $wrapper . 'styles/' . $style['name'] . '/path/to/image.' . ($finalExt !== '' ? $finalExt : 'jpg'),
            'list_url' => self::BASE,
            'edit_url' => self::BASE . '/' . rawurlencode($style['name']) . '/edit',
            'delete_url' => self::BASE . '/' . rawurlencode($style['name']) . '/delete',
            'processor_available' => $this->style->isAvailable(),
        ]);
    }

    /* --------------------------------------------------------------- Edit */

    public function edit(Request $request, string $route_name, array $options): Response
    {
        $name = (string) ($request->query->get('name') ?? $options['name'] ?? '');
        $style = $this->manager->load($name);

        if ($style === null) {
            return new RedirectResponse(self::BASE . '?' . http_build_query(['error' => "Image style '{$name}' was not found."]));
        }

        $error = null;
        $submitted = $style;

        if ($request->isMethod('POST')) {
            $submitted = $this->submittedStyle($request);
            $submitted['name'] = $name;

            if (!$this->isValidCsrf($request)) {
                $error = 'Your form token is invalid or has expired. Reload the page and try again.';
            } else {
                try {
                    $this->manager->save($name, $submitted);
                    Message::info('The image style was saved.');

                    return new RedirectResponse(self::BASE . '?' . http_build_query(['status' => 'updated']));
                } catch (InvalidArgumentException $e) {
                    $error = $e->getMessage();
                } catch (\Throwable $e) {
                    $error = 'Could not save the image style: ' . $e->getMessage();
                }
            }
        }

        return $this->renderTwig('@image_style/form.html.twig', [
            'page_title' => 'Edit image style: ' . $style['label'],
            'mode' => 'edit',
            'name' => $name,
            'label' => (string) $submitted['label'],
            'description' => (string) ($submitted['description'] ?? ''),
            'stream_wrapper' => (string) ($submitted['stream_wrapper'] ?? 'public://'),
            'base_path' => (string) ($submitted['base_path'] ?? ''),
            'effects' => $submitted['effects'],
            'form_action' => self::BASE . '/' . rawurlencode($name) . '/edit',
            'cancel_url' => self::BASE,
            'csrf_token' => $this->csrfToken($request),
            'error' => $error,
            'processor_available' => $this->style->isAvailable(),
            'operations_json' => $this->operationsJson(),
            'effects_json' => $this->jsonForScript($submitted['effects']),
        ]);
    }

    /* ------------------------------------------------------------- Delete */

    public function delete(Request $request, string $route_name, array $options): Response
    {
        $name = (string) ($request->query->get('name') ?? $options['name'] ?? '');
        $style = $this->manager->load($name);

        if ($style === null) {
            return new RedirectResponse(self::BASE . '?' . http_build_query(['error' => "Image style '{$name}' was not found."]));
        }

        $error = null;

        if ($request->isMethod('POST')) {
            if (!$this->isValidCsrf($request)) {
                $error = 'Your form token is invalid or has expired. Reload the page and try again.';
            } else {
                if ($this->manager->delete($name)) {
                    Message::info('The image style was deleted.');

                    return new RedirectResponse(self::BASE . '?' . http_build_query(['status' => 'deleted']));
                }
                $error = 'The image style could not be deleted.';
            }
        }

        return $this->renderTwig('@image_style/delete.html.twig', [
            'page_title' => 'Delete image style: ' . $style['label'],
            'style' => $style,
            'form_action' => self::BASE . '/' . rawurlencode($name) . '/delete',
            'cancel_url' => self::BASE . '/' . rawurlencode($name),
            'csrf_token' => $this->csrfToken($request),
            'error' => $error,
        ]);
    }

    /* ------------------------------------------------------------ Helpers */

    private function submittedStyle(Request $request): array
    {
        $effects = [];
        $rawEffects = $request->request->all('effects');

        if (is_array($rawEffects)) {
            foreach ($rawEffects as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $method = trim((string) ($item['method'] ?? ''));
                if ($method === '') {
                    continue;
                }

                $args = [];
                $rawArgs = is_array($item['args'] ?? null) ? $item['args'] : [];
                foreach ($rawArgs as $key => $value) {
                    if (is_array($value)) {
                        $value = implode("\n", array_map(static fn($v) => trim((string) $v), $value));
                    }
                    $value = trim((string) $value);
                    if ($value === '') {
                        continue;
                    }
                    $args[$key] = $value;
                }

                $effects[] = ['method' => $method, 'args' => $args];
            }
        }

        return [
            'name' => trim((string) $request->request->get('name', '')),
            'label' => trim((string) $request->request->get('label', '')),
            'description' => trim((string) $request->request->get('description', '')),
            'stream_wrapper' => trim((string) $request->request->get('stream_wrapper', '')),
            'base_path' => trim((string) $request->request->get('base_path', '')),
            'effects' => $effects,
        ];
    }

    private function operationsJson(): string
    {
        $data = [];
        foreach (ImageStyleManager::operations() as $method => $definition) {
            $data[$method] = [
                'label' => $definition['label'],
                'group' => $definition['group'],
                'ext' => !empty($definition['ext']),
                'output' => !empty($definition['output']),
                'params' => array_map(static function (array $param): array {
                    $param['required'] = !empty($param['required']);
                    return $param;
                }, $definition['params']),
            ];
        }

        return $this->jsonForScript($data);
    }

    private function jsonForScript(mixed $value): string
    {
        return json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        ) ?: '{}';
    }

    private function csrfToken(Request $request): string
    {
        if ($request->hasSession()) {
            $session = $request->getSession();
            $token = $session->get(self::CSRF_KEY);
            if (!is_string($token) || $token === '') {
                $token = bin2hex(random_bytes(32));
                $session->set(self::CSRF_KEY, $token);
            }
            return $token;
        }

        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return '';
        }

        if (empty($_SESSION[self::CSRF_KEY]) || !is_string($_SESSION[self::CSRF_KEY])) {
            $_SESSION[self::CSRF_KEY] = bin2hex(random_bytes(32));
        }

        return $_SESSION[self::CSRF_KEY];
    }

    private function isValidCsrf(Request $request): bool
    {
        $expected = $this->csrfToken($request);
        $given = (string) $request->request->get('_token', '');

        return $expected !== '' && hash_equals($expected, $given);
    }
}
