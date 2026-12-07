<?php declare(strict_types=1);

namespace EasyAdmin\File\Thumbnailer;

use Omeka\File\TempFile;
use Omeka\File\Thumbnailer\ThumbnailerInterface;

/**
 * Pass the setting "keep metadata" to the thumbnailer set in the config.
 *
 * The thumbnailer manages it with the option "quality" of the thumbnail type.
 */
class Configured implements ThumbnailerInterface
{
    protected ThumbnailerInterface $thumbnailer;

    protected bool $keepMetadata;

    public function __construct(ThumbnailerInterface $thumbnailer, bool $keepMetadata)
    {
        $this->thumbnailer = $thumbnailer;
        $this->keepMetadata = $keepMetadata;
    }

    public function setSource(TempFile $source)
    {
        $this->thumbnailer->setSource($source);
    }

    public function setOptions(array $options)
    {
        $this->thumbnailer->setOptions($options);
    }

    public function create($strategy, $constraint, array $options = [])
    {
        return $this->thumbnailer->create($strategy, $constraint, $options + ['keep_metadata' => $this->keepMetadata]);
    }

    public function getThumbnailer(): ThumbnailerInterface
    {
        return $this->thumbnailer;
    }

    public function __call(string $name, array $arguments)
    {
        return $this->thumbnailer->$name(...$arguments);
    }
}
