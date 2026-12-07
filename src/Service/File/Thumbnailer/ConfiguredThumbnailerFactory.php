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
        $settings = $services->get('Omeka\Settings');
        $types = $config['thumbnails']['types'] ?? [];
        $metadataTypes = (array) ($settings->get('easyadmin_thumbnail_metadata_types') ?: []);
        // The watermark is applied to all the thumbnails.
        return new \EasyAdmin\File\Thumbnailer\Configured(
            $thumbnailer,
            array_intersect_key($types, array_flip($metadataTypes)),
            $this->watermark($services),
            $types
        );
    }

    protected function watermark(ContainerInterface $services): ?\EasyAdmin\Stdlib\ThumbnailWatermark
    {
        $settings = $services->get('Omeka\Settings');
        // The task to rebuild the thumbnails may override the main settings.
        $override = $services->get('EasyAdmin\ThumbnailOverrides')->getWatermark();
        if ($override === false) {
            return null;
        }
        $override = $override ?: [];
        $assetId = (int) ($override['asset'] ?? $settings->get('easyadmin_thumbnail_watermark_asset'));
        /** @var \Omeka\Entity\Asset $asset */
        $asset = $assetId ? $services->get('Omeka\EntityManager')->find(\Omeka\Entity\Asset::class, $assetId) : null;
        if (!$asset) {
            return null;
        }
        $config = $services->get('Config');
        $basePath = $config['file_store']['local']['base_path'] ?: (OMEKA_PATH . '/files');
        $cli = $services->get('Omeka\Cli');
        $convertPath = '';
        if (!extension_loaded('imagick')) {
            $imagemagickDir = $config['thumbnails']['thumbnailer_options']['imagemagick_dir'] ?? null;
            $convertPath = $imagemagickDir ? $cli->validateCommand($imagemagickDir, 'convert') : $cli->getCommandPath('convert');
        }
        return new \EasyAdmin\Stdlib\ThumbnailWatermark(
            $basePath . '/asset/' . $asset->getFilename(),
            (int) (($override['opacity'] ?? null) ?: $settings->get('easyadmin_thumbnail_watermark_opacity') ?: 25),
            (int) (($override['size'] ?? null) ?: $settings->get('easyadmin_thumbnail_watermark_size') ?: 80),
            $cli,
            (string) $convertPath
        );
    }
}
