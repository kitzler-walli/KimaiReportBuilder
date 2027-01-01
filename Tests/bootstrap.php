<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

$root = dirname(__DIR__, 4);

require $root . '/tests/bootstrap.php';

// the container and the compiled templates of the test kernel: always start with a fresh copy of the plugin
(new \Symfony\Component\Filesystem\Filesystem())->remove($root . '/var/cache/test_report_builder');

exec(sprintf(
    'cd %s && APP_ENV=test php bin/console doctrine:migrations:migrate --allow-no-migration --no-interaction --env=test --configuration=%s 2>&1',
    escapeshellarg($root),
    escapeshellarg('var/plugins/ReportBuilderBundle/Migrations/doctrine_migrations.yaml')
), $output, $exitCode);

if ($exitCode !== 0) {
    echo implode(PHP_EOL, $output) . PHP_EOL;
    throw new \Exception('Failed to install the report builder tables in the test database.');
}
