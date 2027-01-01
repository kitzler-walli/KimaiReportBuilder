<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\DependencyInjection;

use App\Plugin\AbstractPluginExtension;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;

final class ReportBuilderExtension extends AbstractPluginExtension implements PrependExtensionInterface
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        $loader = new YamlFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config'));
        $loader->load('services.yaml');
    }

    public function prepend(ContainerBuilder $container): void
    {
        // view   = open the reports that are shared with you (or your own)
        // create = create, edit and delete your own reports
        // manage = see, edit and delete the reports of all users
        $container->prependExtensionConfig('kimai', [
            'permissions' => [
                'roles' => [
                    'ROLE_USER' => ['view_custom_report', 'create_custom_report'],
                    'ROLE_TEAMLEAD' => ['view_custom_report', 'create_custom_report'],
                    'ROLE_ADMIN' => ['view_custom_report', 'create_custom_report'],
                    'ROLE_SUPER_ADMIN' => ['view_custom_report', 'create_custom_report', 'manage_custom_report'],
                ],
            ],
        ]);
    }
}
