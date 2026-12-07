<?php declare(strict_types=1);

namespace EasyAdmin\File\Thumbnailer;

use Imagick as ImagickPhp;
use ImagickException;
use Omeka\File\Exception;
use Omeka\File\Thumbnailer\Imagick as OmekaImagick;

/**
 * Imagick thumbnailer with a quality by type and kept metadata.
 *
 * @see \EasyAdmin\File\Thumbnailer\ImageMagick
 */
class Imagick extends OmekaImagick
{
    public function create($strategy, $constraint, array $options = [])
    {
        $mediaType = $this->sourceFile->getMediaType();
        $origPath = sprintf('%s[%s]', $this->source, $this->getOption('page', 0));
        if (strpos($mediaType, 'video/') === 0) {
            $origPath = 'mp4:' . $origPath;
        }

        try {
            $imagick = new ImagickPhp;
            if ($mediaType == 'application/pdf') {
                $imagick->setResolution(150, 150);
                if ($this->getOption('pdfUseCropBox', true)) {
                    $imagick->setOption('pdf:use-cropbox', 'true');
                }
            }
            $imagick->readImage($origPath);
        } catch (ImagickException $e) {
            throw new Exception\CannotCreateThumbnailException;
        }

        if ($this->getOption('autoOrient', true)) {
            $this->autoOrient($imagick);
            // The kept exif must not rotate the image again.
            $imagick->setImageOrientation(ImagickPhp::ORIENTATION_TOPLEFT);
        }

        $origWidth = $imagick->getImageWidth();
        $origHeight = $imagick->getImageHeight();

        $imagick->setBackgroundColor('white');
        $imagick->setImageBackgroundColor('white');
        $imagick->setImagePage($origWidth, $origHeight, 0, 0);

        if (defined('Imagick::ALPHACHANNEL_REMOVE')) {
            $imagick->setImageAlphaChannel(ImagickPhp::ALPHACHANNEL_REMOVE);
        } else {
            $imagick = $imagick->mergeImageLayers(ImagickPhp::LAYERMETHOD_FLATTEN);
        }

        $keepMetadata = !empty($options['keep_metadata']);

        switch ($strategy) {
            case 'square':
                $gravity = $options['gravity'] ?? 'center';
                if ($origWidth < $origHeight) {
                    $tempWidth = $constraint;
                    $tempHeight = $origHeight * ($constraint / $origWidth);
                    $origX = 0;
                    $origY = $this->getOffsetY($tempHeight, $constraint, $gravity);
                } else {
                    $tempHeight = $constraint;
                    $tempWidth = $origWidth * ($constraint / $origHeight);
                    $origY = 0;
                    $origX = $this->getOffsetX($tempWidth, $constraint, $gravity);
                }
                $this->resize($imagick, (int) round($tempWidth), (int) round($tempHeight), false, $keepMetadata);
                $imagick->cropImage($constraint, $constraint, $origX, $origY);
                $imagick->setImagePage($constraint, $constraint, 0, 0);
                break;
            case 'default':
            default:
                if ($origWidth < $constraint && $origHeight < $constraint) {
                    $this->resize($imagick, $origWidth, $origHeight, true, $keepMetadata);
                } else {
                    $this->resize($imagick, (int) $constraint, (int) $constraint, true, $keepMetadata);
                }
        }

        $quality = (int) ($options['quality'] ?? 0);
        if ($quality > 0 && $quality <= 100) {
            $imagick->setImageCompressionQuality($quality);
        }

        $tempFile = $this->tempFileFactory->build();
        $tempPath = sprintf('%s.%s', $tempFile->getTempPath(), 'jpg');
        $tempFile->delete();

        $imagick->writeImage($tempPath);
        $imagick->clear();

        return $tempPath;
    }

    /**
     * Resize the image, keeping the profiles when needed.
     */
    protected function resize(ImagickPhp $imagick, int $width, int $height, bool $bestFit, bool $keepMetadata): void
    {
        if ($keepMetadata) {
            $imagick->resizeImage($width, $height, ImagickPhp::FILTER_LANCZOS, 1, $bestFit);
        } else {
            $imagick->thumbnailImage($width, $height, $bestFit);
        }
    }
}
