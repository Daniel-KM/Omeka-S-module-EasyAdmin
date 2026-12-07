<?php declare(strict_types=1);

namespace EasyAdmin\File\Thumbnailer;

use Omeka\File\Exception;
use Omeka\File\TempFileFactory;
use Omeka\File\Thumbnailer\ImageMagick as OmekaImageMagick;
use Omeka\Stdlib\Cli;

/**
 * ImageMagick thumbnailer with a quality by type and kept metadata.
 *
 * The option "quality" of a thumbnail type ("thumbnails/types/xxx/options")
 * sets the jpeg quality. When the metadata are kept, the image is resized
 * instead of being thumbnailed, that strips all profiles (exif, iptc, xmp).
 */
class ImageMagick extends OmekaImageMagick
{
    protected bool $keepMetadata;

    public function __construct(Cli $cli, TempFileFactory $tempFileFactory, bool $keepMetadata = true)
    {
        parent::__construct($cli, $tempFileFactory);
        $this->keepMetadata = $keepMetadata;
    }

    public function create($strategy, $constraint, array $options = [])
    {
        $mediaType = $this->sourceFile->getMediaType();
        $origPath = sprintf('%s[%s]', $this->source, $this->getOption('page', 0));
        if (strpos($mediaType, 'video/') === 0) {
            $origPath = 'mp4:' . $origPath;
        }

        $resize = $this->keepMetadata ? '-resize ' : '-thumbnail ';

        switch ($strategy) {
            case 'square':
                $gravity = $options['gravity'] ?? 'center';
                $args = [
                    '-background white',
                    '+repage',
                    '-alpha remove',
                    $resize . escapeshellarg(sprintf('%sx%s^', $constraint, $constraint)),
                    '-gravity ' . escapeshellarg($gravity),
                    '-crop ' . escapeshellarg(sprintf('%sx%s+0+0', $constraint, $constraint)),
                ];
                break;
            case 'default':
            default:
                $args = [
                    '-background white',
                    '+repage',
                    '-alpha remove',
                    $resize . escapeshellarg(sprintf('%sx%s>', $constraint, $constraint)),
                ];
        }

        $quality = (int) ($options['quality'] ?? 0);
        if ($quality > 0 && $quality <= 100) {
            $args[] = '-quality ' . $quality;
        }

        if ($this->getOption('autoOrient', true)) {
            array_unshift($args, '-auto-orient');
        }

        $tempFile = $this->tempFileFactory->build();
        $tempPath = sprintf('%s.%s', $tempFile->getTempPath(), 'jpg');
        $tempFile->delete();

        $commandArgs = [$this->convertPath];
        if ($mediaType == 'application/pdf') {
            $commandArgs[] = '-density 150';
            if ($this->getOption('pdfUseCropBox', true)) {
                $commandArgs[] = '-define pdf:use-cropbox=true';
            }
        }
        $commandArgs[] = escapeshellarg($origPath);
        $commandArgs = array_merge($commandArgs, $args);
        $commandArgs[] = escapeshellarg($tempPath);

        $output = $this->cli->execute(implode(' ', $commandArgs));
        if (false === $output) {
            throw new Exception\CannotCreateThumbnailException;
        }

        return $tempPath;
    }
}
