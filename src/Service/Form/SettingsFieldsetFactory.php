<?php declare(strict_types=1);

namespace EasyAdmin\Service\Form;

use EasyAdmin\Form\SettingsFieldset;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;

class SettingsFieldsetFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        $fieldset = new SettingsFieldset(null, $options ?? []);
        return $fieldset
            ->setThumbnailTypes($services->get('Config')['thumbnails']['types'] ?? []);
    }
}
