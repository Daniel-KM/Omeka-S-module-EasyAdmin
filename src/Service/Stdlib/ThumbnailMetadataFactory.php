<?php declare(strict_types=1);

namespace EasyAdmin\Service\Stdlib;

use EasyAdmin\Stdlib\ThumbnailMetadata;
use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;

class ThumbnailMetadataFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        $config = $services->get('Config');
        $terms = $services->get('Omeka\Settings')->get('easyadmin_thumbnail_metadata_properties') ?: [];
        return new ThumbnailMetadata(
            is_array($terms) ? $terms : [$terms],
            $config['file_store']['local']['base_path'] ?: (OMEKA_PATH . '/files'),
            array_values(array_intersect(
                array_keys($config['thumbnails']['types'] ?? []),
                (array) ($services->get('Omeka\Settings')->get('easyadmin_thumbnail_metadata_types') ?: [])
            ))
        );
    }
}
