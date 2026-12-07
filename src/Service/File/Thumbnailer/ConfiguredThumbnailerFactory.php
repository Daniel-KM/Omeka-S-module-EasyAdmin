<?php declare(strict_types=1);

namespace EasyAdmin\Service\File\Thumbnailer;

use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;

/**
 * Disable the thumbnailer (NoThumbnail) when the setting is on, else keep the
 * thumbnailer set by the core, the local config or another module (Vips…),
 * captured at merge config time. The core thumbnailers are replaced by the ones
 * of the module, that manage the quality by type and the metadata.
 */
class ConfiguredThumbnailerFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        if ($services->get('Omeka\Settings')->get('easyadmin_disable_thumbnails')) {
            return $services->build(\Omeka\File\Thumbnailer\NoThumbnail::class);
        }
        $config = $services->get('Config');
        $default = $config['easyadmin']['thumbnailer_default'] ?? \Omeka\File\Thumbnailer\ImageMagick::class;
        $tempFileFactory = $services->get('Omeka\File\TempFileFactory');
        switch ($default) {
            case \Omeka\File\Thumbnailer\ImageMagick::class:
                $thumbnailer = new \EasyAdmin\File\Thumbnailer\ImageMagick($services->get('Omeka\Cli'), $tempFileFactory);
                break;
            case \Omeka\File\Thumbnailer\Imagick::class:
                $thumbnailer = new \EasyAdmin\File\Thumbnailer\Imagick($tempFileFactory);
                break;
            case \Omeka\File\Thumbnailer\Gd::class:
                $thumbnailer = new \EasyAdmin\File\Thumbnailer\Gd($tempFileFactory);
                break;
            default:
                $thumbnailer = $services->build($default);
        }
        $metadataTypes = $services->get('Omeka\Settings')->get('easyadmin_thumbnail_metadata_types') ?: [];
        return new \EasyAdmin\File\Thumbnailer\Configured(
            $thumbnailer,
            array_intersect_key($config['thumbnails']['types'] ?? [], array_flip((array) $metadataTypes))
        );
    }
}
