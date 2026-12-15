<?php declare(strict_types=1);

namespace EasyAdmin\Service\File;

use EasyAdmin\File\ManagedFileHttp;
use EasyAdmin\File\ManagedThumbnails;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;

class ManagedThumbnailsFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null): ManagedThumbnails
    {
        return new ManagedThumbnails(
            $services->get('Omeka\File\Store'),
            $services->get('Omeka\File\TempFileFactory'),
            $services->get('Omeka\File\ThumbnailManager')->getTypes(),
            new ManagedFileHttp($services->get('Config')['http_client']['curloptions'] ?? [])
        );
    }
}
