<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Tests\Command;

use KimaiPlugin\ReportBuilderBundle\Command\InstallCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

#[CoversClass(InstallCommand::class)]
class InstallCommandTest extends TestCase
{
    public function testCommand(): void
    {
        $sut = new InstallCommand();

        self::assertSame('kimai:bundle:report-builder:install', $sut->getName());
        self::assertStringContainsString('ReportBuilderBundle', $sut->getDescription());
        self::assertTrue($sut->getDefinition()->hasOption('database'));
    }

    public function testMigrationConfiguration(): void
    {
        $sut = new InstallCommand();
        $method = new \ReflectionMethod($sut, 'getMigrationConfigFilename');
        $file = $method->invoke($sut);

        self::assertIsString($file);
        self::assertFileExists($file);

        $config = Yaml::parseFile($file);
        self::assertSame('bundle_migration_report_builder', $config['table_storage']['table_name']);
        self::assertSame(['ReportBuilderBundle\Migrations' => 'var/plugins/ReportBuilderBundle/Migrations'], $config['migrations_paths']);

        // every migration is in the configured namespace
        $migrations = glob(\dirname($file) . '/Version*.php');
        self::assertNotEmpty($migrations);
        foreach ($migrations as $migration) {
            self::assertStringContainsString('namespace ReportBuilderBundle\Migrations;', (string) file_get_contents($migration));
        }
    }
}
