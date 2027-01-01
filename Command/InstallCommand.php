<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Command;

use App\Command\AbstractBundleInstallerCommand;

final class InstallCommand extends AbstractBundleInstallerCommand
{
    protected function getBundleCommandNamePart(): string
    {
        return 'report-builder';
    }

    protected function getMigrationConfigFilename(): string
    {
        return __DIR__ . '/../Migrations/doctrine_migrations.yaml';
    }
}
