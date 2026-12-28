<?php

namespace Simp\Pindrop\Modules\image_style\src\Slot;

use Simp\Pindrop\Modules\signals_slots\src\Slot\SlotInterface;
use Simp\Pindrop\Modules\image_style\src\Plugin\Style;

/**
 * Signals & Slots handler: create image style derivatives for one file.
 */
class GenerateDerivativesSlot implements SlotInterface
{
    /**
     * @param array{uri?:string} $payload
     */
    public function handle(array $payload): void
    {
        $uri = (string) ($payload['uri'] ?? '');
        if ($uri === '') {
            return;
        }

        $container = getAppContainer();
        if (!$container->has('image_style.style')) {
            return;
        }

        /** @var Style $style */
        $style = $container->get('image_style.style');
        $style->generateForUri($uri);
    }
}
