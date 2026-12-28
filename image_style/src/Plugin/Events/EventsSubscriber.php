<?php

namespace Simp\Pindrop\Modules\image_style\src\Plugin\Events;

use Override;
use Simp\Pindrop\Events\EventEmitter;
use Simp\Pindrop\Events\EventsSubscriberInterface;
use Simp\Pindrop\Events\SystemEvents\Events;
use Simp\Pindrop\Modules\image_style\src\Plugin\Style;

class EventsSubscriber implements EventsSubscriberInterface
{
    public const string SIGNAL_DERIVE = 'image_style.derive';

    public const array IMAGE_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tiff', 'tif', 'avif', 'heic', 'apng',
    ];

    #[Override]
    public function getSubscribedEvents(): array
    {
        return [
            Events::STREAM_WRAPPER => [$this, 'registerStreamWrappers'],
            Events::FILE_CREATED => [$this, 'onFileCreated'],
            Events::FILE_DELETED => [$this, 'onFileDeleted'],
            Events::FILE_COPY => [$this, 'onFileCopy'],
            Events::FILE_MOVED => [$this, 'onFileMoved'],
            Events::FILE_PUBLIC_URI => [$this, 'onFilePublicUri'],
        ];
    }

    public function registerStreamWrappers(EventEmitter $event): void
    {
        // Always keep the private wrapper available.
        $event->raw['wrappers'][] = [
            'protocol' => 'private://',
            'base_path' => 'sites/default/private',
        ];

        // Collect stream wrappers declared by image styles (unique by protocol).
        $container = null;
        try {
            $container = \getAppContainer();
        } catch (\Throwable) {
            $container = null;
        }

        $wrappers = [];
        if ($container !== null && $container->has('image_style.manager')) {
            try {
                foreach ($container->get('image_style.manager')->all() as $style) {
                    $protocol = trim((string) ($style['stream_wrapper'] ?? ''));
                    $basePath = trim((string) ($style['base_path'] ?? ''));
                    if ($protocol === '' || $basePath === '') {
                        continue;
                    }
                    $wrappers[$protocol] = $basePath;
                }
            } catch (\Throwable $e) {
                error_log('[image_style] Could not read styles for stream wrappers: ' . $e->getMessage());
            }
        }

        // Register each unique wrapper, skipping ones already present.
        $existingProtocols = [];
        foreach (($event->raw['wrappers'] ?? []) as $wrapper) {
            if (is_array($wrapper) && !empty($wrapper['protocol'])) {
                $existingProtocols[(string) $wrapper['protocol']] = true;
            }
        }

        foreach ($wrappers as $protocol => $basePath) {
            if (isset($existingProtocols[$protocol])) {
                continue;
            }
            $event->raw['wrappers'][] = [
                'protocol' => $protocol,
                'base_path' => $basePath,
            ];
            $existingProtocols[$protocol] = true;
        }
    }

    /* -------------------------------------------------------- File events */

    public function onFileCreated(EventEmitter $event): void
    {
        $uri = (string) ($event->raw['uri'] ?? '');

        if ($uri === '' || self::isDerivativeUri($uri) || !self::isImageUri($uri)) {
            return;
        }

        $this->queueDerivatives($uri);
    }

    public function onFileDeleted(EventEmitter $event): void
    {
        $uri = (string) ($event->raw['uri'] ?? '');

        if ($uri === '' || self::isDerivativeUri($uri) || !self::isImageUri($uri)) {
            return;
        }

        $this->withStyle(function (Style $style) use ($uri): void {
            $style->deleteDerivatives($uri);
        });
    }

    public function onFileCopy(EventEmitter $event): void
    {
        $destination = (string) ($event->raw['dest'] ?? '');

        if ($destination === '' || self::isDerivativeUri($destination) || !self::isImageUri($destination)) {
            return;
        }

        $this->queueDerivatives($destination);
    }

    public function onFileMoved(EventEmitter $event): void
    {
        $oldUri = (string) ($event->raw['old_uri'] ?? '');
        $newUri = (string) ($event->raw['new_uri'] ?? '');

        if ($oldUri === '' || $newUri === '' || self::isDerivativeUri($oldUri) || !self::isImageUri($oldUri)) {
            return;
        }

        $this->withStyle(function (Style $style) use ($oldUri, $newUri): void {
            $moved = $style->moveDerivatives($oldUri, $newUri);

            // No derivative existed yet: create them for the new path.
            if ($moved === 0) {
                $style->generateForUri($newUri);
            }
        });
    }

    /**
     * Replace a source image URI with its derivative URI when a style is
     * requested in the event arguments and the derivative already exists.
     */
    public function onFilePublicUri(EventEmitter $event): void
    {
        $uri = (string) ($event->raw['uri'] ?? '');

        if ($uri === '' || self::isDerivativeUri($uri) || !self::isImageUri($uri)) {
            return;
        }

        $styleName = $event->raw['style']
            ?? $event->raw['image_style']
            ?? $event->raw['style_name']
            ?? null;

        if (!is_string($styleName) || $styleName === '') {
            return;
        }

        try {
            $container = \getAppContainer();
            if (!$container->has('plugin.manager') || !$container->get('plugin.manager')->isPluginEnabled('image_style')) {
                return;
            }
        } catch (\Throwable) {
            return;
        }

        $this->withStyle(function (Style $style) use ($uri, $styleName, $event): void {
            if (!$style->derivativeExists($styleName, $uri)) {
                return;
            }

            $derivative = $style->styledUri($styleName, $uri);
            if ($derivative !== null) {
                $event->raw['uri'] = $derivative;
            }
        });
    }

    /* ------------------------------------------------------------ Helpers */

    /**
     * Push the work to Signals & Slots (async queue). When that service is
     * missing, generate right away so the feature still works.
     */
    private function queueDerivatives(string $uri): void
    {
        try {
            $container = getAppContainer();

            if ($container->has('signals_slots.bus')) {
                $container->get('signals_slots.bus')->emit(self::SIGNAL_DERIVE, ['uri' => $uri]);
                return;
            }

            if ($container->has('image_style.style')) {
                $container->get('image_style.style')->generateForUri($uri);
            }
        } catch (\Throwable $e) {
            error_log('[image_style] Could not queue image derivatives: ' . $e->getMessage());
        }
    }

    private function withStyle(callable $callback): void
    {
        try {
            $container = getAppContainer();
            if (!$container->has('image_style.style')) {
                return;
            }
            $callback($container->get('image_style.style'));
        } catch (\Throwable $e) {
            error_log('[image_style] File event handler failed: ' . $e->getMessage());
        }
    }

    /** Derivative files live under "{scheme}://styles/". */
    public static function isDerivativeUri(string $uri): bool
    {
        return preg_match('#^[a-z0-9+.\-]+://styles/#i', $uri) === 1;
    }

    public static function isImageUri(string $uri): bool
    {
        return in_array(strtolower(pathinfo(parse_url($uri, PHP_URL_PATH) ?? $uri, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true);
    }
}
