<?php declare(strict_types=1);

namespace EasyAdmin\File\Thumbnailer;

use Omeka\File\Exception;
use Omeka\File\TempFile;
use Omeka\File\Thumbnailer\Gd as OmekaGd;

/**
 * Gd thumbnailer with a quality by type and kept metadata.
 *
 * Gd strips all metadata, so the exif, icc, xmp and iptc segments of a jpeg
 * source are copied into the thumbnail. Gd does not rotate the image, so the
 * exif orientation remains valid.
 *
 * @see \EasyAdmin\File\Thumbnailer\ImageMagick
 */
class Gd extends OmekaGd
{
    /**
     * Markers of the segments app1 (exif, xmp), app2 (icc) and app13 (iptc).
     */
    const METADATA_MARKERS = [0xE1, 0xE2, 0xED];

    public function setSource(TempFile $source)
    {
        // The core does not store the source.
        parent::setSource($source);
        $this->source = $source->getTempPath();
        $this->sourceFile = $source;
    }

    public function create($strategy, $constraint, array $options = [])
    {
        switch ($strategy) {
            case 'square':
                $tempImage = $this->createSquare($constraint, $options);
                break;
            case 'default':
            default:
                $tempImage = $this->createDefault($constraint, $options);
        }

        $quality = (int) ($options['quality'] ?? 0);
        $quality = $quality > 0 && $quality <= 100 ? $quality : -1;

        $tempFile = $this->tempFileFactory->build();
        $tempPath = $tempFile->getTempPath();
        $saveResult = imagejpeg($tempImage, $tempPath, $quality);
        unset($tempImage);

        if (false === $saveResult) {
            throw new Exception\CannotCreateThumbnailException;
        }

        if (!empty($options['keep_metadata']) && $this->sourceFile->getMediaType() === 'image/jpeg') {
            $this->copyMetadata($this->sourceFile->getTempPath(), $tempPath);
        } elseif ($this->icc) {
            $outputPel = new \lsolesen\pel\PelJpeg($tempPath);
            $outputPel->setIcc($this->icc);
            $outputPel->saveFile($tempPath);
        }

        return $tempPath;
    }

    /**
     * Copy the metadata segments of a jpeg after the jfif segment of another.
     */
    protected function copyMetadata(string $sourcePath, string $destinationPath): void
    {
        $source = (string) file_get_contents($sourcePath);
        $segments = '';
        foreach ($this->segments($source) as [$marker, $offset, $length]) {
            $segment = substr($source, $offset, $length);
            // Skip the app2 segments that are not icc, like mpf.
            if (in_array($marker, self::METADATA_MARKERS, true)
                && ($marker !== 0xE2 || substr($segment, 4, 12) === "ICC_PROFILE\x00")
            ) {
                $segments .= $segment;
            }
        }
        if ($segments === '') {
            return;
        }

        $destination = (string) file_get_contents($destinationPath);
        $position = 2;
        foreach ($this->segments($destination) as [$marker, $offset, $length]) {
            if ($marker !== 0xE0) {
                break;
            }
            $position = $offset + $length;
        }
        file_put_contents($destinationPath, substr_replace($destination, $segments, $position, 0));
    }

    /**
     * List the segments of a jpeg before the image data.
     *
     * @return array List of marker, offset and length.
     */
    protected function segments(string $content): array
    {
        $result = [];
        $offset = 2;
        $length = strlen($content);
        while ($offset + 4 <= $length && $content[$offset] === "\xFF") {
            $marker = ord($content[$offset + 1]);
            // Start of scan.
            if ($marker === 0xDA) {
                break;
            }
            $size = unpack('n', substr($content, $offset + 2, 2))[1] + 2;
            $result[] = [$marker, $offset, $size];
            $offset += $size;
        }
        return $result;
    }
}
