<?php

namespace Simp\Pindrop\Modules\image_style\src\Plugin;

use Simp\Pindrop\FileSystem\ImageProcessor as Img;
use Simp\Pindrop\Modules\ffmpeg_worker\binaries\Binary;
use Simp\Pindrop\Plugin\PluginManager;

class ImageProcessor extends Img
{
    
    public function __construct(protected PluginManager $plugin_manager, ?string $ffmpeg_dir = null, int $timeout = 120)
    {
        $ffmpeg_dir = null;
        if ($plugin_manager->isPluginEnabled('ffmpeg_worker')) {
            $ffmpeg = new Binary();
            $ffmpeg_binary = $ffmpeg->getFFmpeg(); 
            $ffmpeg_dir = realpath(dirname($ffmpeg_binary));
        }

        return parent::__construct($ffmpeg_dir, $timeout);
    }
}