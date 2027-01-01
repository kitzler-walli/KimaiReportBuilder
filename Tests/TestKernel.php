<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Tests;

use App\Kernel;
use KimaiPlugin\ReportBuilderBundle\ReportBuilderBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Kimai does not load plugins in its test environment, so the tests boot this kernel:
 * Kimai as it is, plus the report builder.
 */
final class TestKernel extends Kernel
{
    public function registerBundles(): iterable
    {
        yield from parent::registerBundles();
        yield new ReportBuilderBundle();
    }

    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);

        // custom fields for time entries, see CustomFieldSubscriber
        $container->register(CustomFieldSubscriber::class, CustomFieldSubscriber::class)->addTag('kernel.event_subscriber');
    }

    public function getProjectDir(): string
    {
        // the plugin has an own composer.json, which Symfony would take for the project root
        return \dirname(__DIR__, 4);
    }

    public function getCacheDir(): string
    {
        // an own container, separated from the one of the Kimai core tests
        return $this->getProjectDir() . '/var/cache/' . $this->environment . '_report_builder';
    }
}
