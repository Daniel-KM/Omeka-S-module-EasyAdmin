<?php declare(strict_types=1);

namespace EasyAdmin\File\Thumbnailer;

use Omeka\File\TempFile;
use Omeka\File\Thumbnailer\ThumbnailerInterface;

/**
 * Pass the option "keep_metadata" of the selected types to the thumbnailer.
 *
 * The thumbnailer manages it with the option "quality" of the thumbnail type.
 */
class Configured implements ThumbnailerInterface
{
    protected ThumbnailerInterface $thumbnailer;

    /**
     * @var array Config of the thumbnail types keeping the metadata.
     */
    protected array $metadataTypes;

    public function __construct(ThumbnailerInterface $thumbnailer, array $metadataTypes)
    {
        $this->thumbnailer = $thumbnailer;
        $this->metadataTypes = $metadataTypes;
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
        return $this->thumbnailer->create($strategy, $constraint, $options + ['keep_metadata' => $this->isMetadataType($strategy, $constraint, $options)]);
    }

    /**
     * Check if the type matching the arguments keeps the metadata.
     *
     * The core passes the config of the type, not its name.
     */
    protected function isMetadataType($strategy, $constraint, array $options): bool
    {
        foreach ($this->metadataTypes as $type) {
            if (($type['strategy'] ?? 'default') === $strategy
                && (int) $type['constraint'] === (int) $constraint
                && ($type['options'] ?? []) == $options
            ) {
                return true;
            }
        }
        return false;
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
