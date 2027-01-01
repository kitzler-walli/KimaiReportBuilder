<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Tests\DependencyInjection;

use KimaiPlugin\ReportBuilderBundle\Controller\ReportController;
use KimaiPlugin\ReportBuilderBundle\DependencyInjection\ReportBuilderExtension;
use KimaiPlugin\ReportBuilderBundle\Entity\SavedReport;
use KimaiPlugin\ReportBuilderBundle\Model\ReportSettings;
use KimaiPlugin\ReportBuilderBundle\Repository\SavedReportRepository;
use KimaiPlugin\ReportBuilderBundle\Service\DateRangeResolver;
use KimaiPlugin\ReportBuilderBundle\Service\ReportBuilder;
use KimaiPlugin\ReportBuilderBundle\Service\ReportExporter;
use KimaiPlugin\ReportBuilderBundle\Service\SettingsMapper;
use KimaiPlugin\ReportBuilderBundle\Voter\SavedReportVoter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[CoversClass(ReportBuilderExtension::class)]
class ReportBuilderExtensionTest extends TestCase
{
    public function testAlias(): void
    {
        self::assertSame('report_builder', (new ReportBuilderExtension())->getAlias());
    }

    public function testPrependRegistersPermissionsForAllRoles(): void
    {
        $container = new ContainerBuilder();
        (new ReportBuilderExtension())->prepend($container);

        $config = $container->getExtensionConfig('kimai');
        self::assertCount(1, $config);
        $roles = $config[0]['permissions']['roles'];

        self::assertSame(['ROLE_USER', 'ROLE_TEAMLEAD', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN'], array_keys($roles));
        foreach (['ROLE_USER', 'ROLE_TEAMLEAD', 'ROLE_ADMIN'] as $role) {
            self::assertSame(['view_custom_report', 'create_custom_report'], $roles[$role], $role);
        }
        // only the super admin manages the reports of other users
        self::assertSame(['view_custom_report', 'create_custom_report', 'manage_custom_report'], $roles['ROLE_SUPER_ADMIN']);
    }

    public function testLoadRegistersServices(): void
    {
        $container = new ContainerBuilder();
        (new ReportBuilderExtension())->load([], $container);

        foreach ([ReportController::class, SavedReportRepository::class, DateRangeResolver::class, ReportBuilder::class, ReportExporter::class, SettingsMapper::class, SavedReportVoter::class] as $service) {
            self::assertTrue($container->hasDefinition($service), 'Missing service: ' . $service);
        }

        // plain data objects and the tests are no services
        self::assertFalse($container->hasDefinition(SavedReport::class));
        self::assertFalse($container->hasDefinition(ReportSettings::class));
        self::assertFalse($container->hasDefinition(self::class));
        foreach (array_keys($container->getDefinitions()) as $id) {
            self::assertStringNotContainsString('\\Tests\\', $id);
            self::assertStringNotContainsString('\\Migrations\\', $id);
        }

        // the repository is created by Doctrine
        $repository = $container->getDefinition(SavedReportRepository::class);
        self::assertSame([SavedReport::class], $repository->getArguments());
        self::assertNotNull($repository->getFactory());
    }
}
