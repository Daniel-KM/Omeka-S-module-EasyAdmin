<?php declare(strict_types=1);

namespace EasyAdmin\Stdlib;

use Omeka\Stdlib\Cli;

/**
 * Overlay a watermark in the center of a thumbnail.
 *
 * The watermark is a transparent png, resized to fit a percentage of the image,
 * with a reduced opacity. The metadata and the quality of the thumbnail are
 * kept. Imagick is used when available, else the command "convert".
 */
class ThumbnailWatermark
{
    protected string $watermarkPath;

    protected int $opacity;

    protected int $size;

    protected ?Cli $cli;

    protected string $convertPath;

    protected bool $temporary;

    public function __construct(
        string $watermarkPath,
        int $opacity,
        int $size,
        ?Cli $cli = null,
        string $convertPath = '',
        bool $temporary = false
    ) {
        $this->temporary = $temporary;
        $this->watermarkPath = $watermarkPath;
        $this->opacity = max(1, min(100, $opacity));
        $this->size = max(1, min(100, $size));
        $this->cli = $cli;
        $this->convertPath = $convertPath;
    }

    public function release(): void
    {
        if ($this->temporary) {
            @unlink($this->watermarkPath);
            $this->temporary = false;
        }
    }

    public function __destruct()
    {
        // Ordinary ingestion owns the file for a single thumbnailer.
        $this->release();
    }

    public function apply(string $path): bool
    {
        if (!is_file($path) || !is_file($this->watermarkPath)) {
            return false;
        }
        if (extension_loaded('imagick')) {
            return $this->applyWithImagick($path);
        }
        return $this->cli && $this->convertPath && $this->applyWithConvert($path);
    }

    protected function applyWithImagick(string $path): bool
    {
        try {
            $image = new \Imagick($path);
            $quality = $image->getImageCompressionQuality();
            $width = $image->getImageWidth();
            $height = $image->getImageHeight();

            $watermark = new \Imagick($this->watermarkPath);
            $watermark->setImageAlphaChannel(\Imagick::ALPHACHANNEL_SET);
            $watermark->thumbnailImage(
                (int) round($width * $this->size / 100),
                (int) round($height * $this->size / 100),
                true
            );
            $watermark->evaluateImage(\Imagick::EVALUATE_MULTIPLY, $this->opacity / 100, \Imagick::CHANNEL_ALPHA);

            $image->compositeImage(
                $watermark,
                \Imagick::COMPOSITE_OVER,
                (int) (($width - $watermark->getImageWidth()) / 2),
                (int) (($height - $watermark->getImageHeight()) / 2)
            );
            if ($quality) {
                $image->setImageCompressionQuality($quality);
            }
            $result = $image->writeImage($path);
            $watermark->clear();
            $image->clear();
            return $result;
        } catch (\ImagickException $e) {
            return false;
        }
    }

    protected function applyWithConvert(string $path): bool
    {
        $size = getimagesize($path);
        if (!$size) {
            return false;
        }
        $box = sprintf('%dx%d', round($size[0] * $this->size / 100), round($size[1] * $this->size / 100));
        // Without option "-quality", the quality of the source jpeg is kept.
        $command = sprintf(
            '%s %s \( %s -alpha set -resize %s -channel A -evaluate multiply %s +channel \) -gravity center -compose over -composite %s',
            $this->convertPath,
            escapeshellarg($path),
            escapeshellarg($this->watermarkPath),
            escapeshellarg($box),
            $this->opacity / 100,
            escapeshellarg($path)
        );
        return $this->cli->execute($command) !== false;
    }
}
