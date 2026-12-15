<?php declare(strict_types=1);

namespace EasyAdmin\File\Thumbnailer;

use EasyAdmin\Stdlib\ThumbnailWatermark;
use Laminas\Log\LoggerInterface;
use Omeka\File\Exception\CannotCreateThumbnailException;
use Omeka\File\TempFile;
use Omeka\File\Thumbnailer\ThumbnailerInterface;

/**
 * Pass the option "keep_metadata" of the selected types to the thumbnailer and
 * overlay the watermark on the selected types.
 *
 * The thumbnailer manages it with the option "quality" of the thumbnail type.
 */
class Configured implements ThumbnailerInterface
{
    protected ?LoggerInterface $logger;

    protected TempFile $source;

    protected ThumbnailerInterface $thumbnailer;

    /**
     * @var array Config of the thumbnail types keeping the metadata.
     */
    protected array $metadataTypes;

    protected ?ThumbnailWatermark $watermark;

    /**
     * @var array Config of the thumbnail types with the watermark.
     */
    protected array $watermarkTypes;

    public function __construct(
        ThumbnailerInterface $thumbnailer,
        array $metadataTypes,
        ?ThumbnailWatermark $watermark = null,
        array $watermarkTypes = [],
        ?LoggerInterface $logger = null
    ) {
        $this->logger = $logger;
        $this->thumbnailer = $thumbnailer;
        $this->metadataTypes = $metadataTypes;
        $this->watermark = $watermark;
        $this->watermarkTypes = $watermarkTypes;
    }

    public function setSource(TempFile $source)
    {
        $this->source = $source;
        $this->thumbnailer->setSource($source);
    }

    public function setOptions(array $options)
    {
        $this->thumbnailer->setOptions($options);
    }

    public function create($strategy, $constraint, array $options = [])
    {
        $keepMetadata = $this->isType($this->metadataTypes, $strategy, $constraint, $options);
        $path = $this->thumbnailer->create($strategy, $constraint, $options + ['keep_metadata' => $keepMetadata]);
        $this->source->getEventManager()->trigger('easyadmin.thumbnail.created', $this->source, ['path' => $path]);
        if ($this->watermark && $this->isType($this->watermarkTypes, $strategy, $constraint, $options)) {
            try {
                $applied = $this->watermark->apply($path);
            } catch (\Throwable $e) {
                $applied = false;
            }
            if (!$applied) {
                // Core only knows the paths already returned by create().
                if ($path !== $this->source->getTempPath()) {
                    @unlink($path);
                }
                if ($this->logger) {
                    $this->logger->err('Cannot apply the watermark. Thumbnails were not created.'); // @translate
                }
                throw new CannotCreateThumbnailException('Cannot apply the watermark.'); // @translate
            }
        }
        return $path;
    }

    /**
     * Check if the type matching the arguments is one of the listed types.
     *
     * The core passes the config of the type, not its name.
     */
    protected function isType(array $types, $strategy, $constraint, array $options): bool
    {
        foreach ($types as $type) {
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
