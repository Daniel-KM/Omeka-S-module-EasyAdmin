<?php declare(strict_types=1);

namespace EasyAdmin\Service\File\Thumbnailer;

use EasyAdmin\File\ManagedFileException;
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
        $logger = $services->get('Omeka\Logger');
        try {
            $watermark = $services->get('EasyAdmin\ThumbnailOverrides')->resolveWatermark(
                fn () => $this->watermark($services)
            );
        } catch (\Throwable $e) {
            // Provider exceptions can contain signed URLs. Do not silently
            // publish unmarked files or interrupt ingestion of the original.
            $logger->err(
                'Cannot load the watermark asset. Thumbnails were not created: {reason}', // @translate
                ['reason' => $e instanceof ManagedFileException ? $e->getMessage() : get_class($e)]
            );
            return $services->build(\Omeka\File\Thumbnailer\NoThumbnail::class);
        }

        return new \EasyAdmin\File\Thumbnailer\Configured(
            $thumbnailer,
            array_intersect_key($types, array_flip($metadataTypes)),
            $watermark,
            $types,
            $logger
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
        if (!$assetId) {
            return null;
        }
        /** @var \Omeka\Entity\Asset $asset */
        $asset = $services->get('Omeka\EntityManager')->find(\Omeka\Entity\Asset::class, $assetId);
        if (!$asset) {
            throw new ManagedFileException('Watermark asset not found.');
        }
        $config = $services->get('Config');
        $thumbnails = $services->get('EasyAdmin\ManagedThumbnails');
        $cli = $services->get('Omeka\Cli');
        $convertPath = '';
        if (!extension_loaded('imagick')) {
            $imagemagickDir = $config['thumbnails']['thumbnailer_options']['imagemagick_dir'] ?? null;
            $convertPath = $imagemagickDir ? $cli->validateCommand($imagemagickDir, 'convert') : $cli->getCommandPath('convert');
        }
        $opacity = (int) (($override['opacity'] ?? null) ?: $settings->get('easyadmin_thumbnail_watermark_opacity') ?: 25);
        $size = (int) (($override['size'] ?? null) ?: $settings->get('easyadmin_thumbnail_watermark_size') ?: 80);
        return new \EasyAdmin\Stdlib\ThumbnailWatermark(
            $thumbnails->watermarkPath($asset),
            $opacity,
            $size,
            $cli,
            (string) $convertPath,
            !$thumbnails->isLocal()
        );
    }
}
