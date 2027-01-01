<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Tests\Resources;

use App\Constants;
use App\Entity\User;
use App\Plugin\PluginInterface;
use App\Tests\KernelTestTrait;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\ORM\Tools\SchemaTool;
use KimaiPlugin\ReportBuilderBundle\Entity\SavedReport;
use KimaiPlugin\ReportBuilderBundle\Model\ReportSettings;
use KimaiPlugin\ReportBuilderBundle\ReportBuilderBundle;
use KimaiPlugin\ReportBuilderBundle\Service\ReportBuilder;
use KimaiPlugin\ReportBuilderBundle\Tests\Scenario;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The plugin as a whole: how it registers in Kimai, its routes, its templates and its database tables.
 */
#[CoversClass(ReportBuilderBundle::class)]
class PluginTest extends KernelTestCase
{
    use KernelTestTrait;

    private static function directory(): string
    {
        return \dirname(__DIR__, 2);
    }

    public function testBundleIsAKimaiPlugin(): void
    {
        $bundle = new ReportBuilderBundle();

        self::assertInstanceOf(PluginInterface::class, $bundle);
        self::assertSame('ReportBuilderBundle', $bundle->getName());
        self::assertSame(self::directory(), $bundle->getPath());
    }

    public function testComposerFile(): void
    {
        $composer = json_decode((string) file_get_contents(self::directory() . '/composer.json'), true, 16, JSON_THROW_ON_ERROR);

        self::assertSame('kimai-plugin', $composer['type']);
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $composer['version']);
        self::assertSame('MIT', $composer['license']);
        self::assertNotEmpty($composer['description']);
        self::assertNotEmpty($composer['extra']['kimai']['name']);
        self::assertSame(['KimaiPlugin\\ReportBuilderBundle\\' => ''], $composer['autoload']['psr-4']);
        self::assertFileExists(self::directory() . '/LICENSE');
        self::assertFileExists(self::directory() . '/README.md');

        // the plugin is tested with this version of Kimai, so it must not ask for a newer one
        $required = $composer['extra']['kimai']['require'];
        self::assertIsInt($required);
        self::assertLessThanOrEqual(Constants::VERSION_ID, $required);
    }

    public function testPluginIsLoadedInKimai(): void
    {
        $kernel = self::bootKernel();

        self::assertArrayHasKey('ReportBuilderBundle', $kernel->getBundles());
        // the Twig namespace and the translations of the plugin
        self::assertTrue(self::getContainer()->get('twig')->getLoader()->exists('@ReportBuilder/index.html.twig'));
        self::assertSame('Custom reports', self::getContainer()->get('translator')->trans('report_builder.title', [], 'messages', 'en'));
        self::assertSame('Eigene Berichte', self::getContainer()->get('translator')->trans('report_builder.title', [], 'messages', 'de'));
        self::assertSame(
            'Choose at least one grouping level or list the individual time entries.',
            self::getContainer()->get('translator')->trans('report_builder.error.no_grouping', [], 'validators', 'en')
        );
    }

    public function testPermissionsAreRegistered(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(\App\Security\RolePermissionManager::class);

        foreach (['view_custom_report', 'create_custom_report', 'manage_custom_report'] as $permission) {
            self::assertTrue($manager->isRegisteredPermission($permission), $permission);
        }
        foreach ([User::ROLE_USER, User::ROLE_TEAMLEAD, User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN] as $role) {
            self::assertTrue($manager->hasPermission($role, 'view_custom_report'), $role);
            self::assertTrue($manager->hasPermission($role, 'create_custom_report'), $role);
            self::assertSame($role === User::ROLE_SUPER_ADMIN, $manager->hasPermission($role, 'manage_custom_report'), $role);
        }
        // the plugin does not change any permission of Kimai
        self::assertFalse($manager->hasPermission(User::ROLE_USER, 'view_other_timesheet'));
        self::assertFalse($manager->hasPermission(User::ROLE_USER, 'view_rate_own_timesheet'));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string[]}>
     */
    public static function getRoutes(): iterable
    {
        yield 'report_builder_index' => ['report_builder_index', '/{_locale}/reporting/builder', ['GET']];
        yield 'report_builder_create' => ['report_builder_create', '/{_locale}/reporting/builder/create', ['GET', 'POST']];
        yield 'report_builder_view' => ['report_builder_view', '/{_locale}/reporting/builder/{id}', ['GET']];
        yield 'report_builder_edit' => ['report_builder_edit', '/{_locale}/reporting/builder/{id}/edit', ['GET', 'POST']];
        yield 'report_builder_export' => ['report_builder_export', '/{_locale}/reporting/builder/{id}/export/{format}', ['GET']];
        yield 'report_builder_duplicate' => ['report_builder_duplicate', '/{_locale}/reporting/builder/{id}/duplicate', ['POST']];
        yield 'report_builder_delete' => ['report_builder_delete', '/{_locale}/reporting/builder/{id}/delete', ['POST']];
    }

    /**
     * @param string[] $methods
     */
    #[DataProvider('getRoutes')]
    public function testRoutes(string $name, string $path, array $methods): void
    {
        self::bootKernel();
        $route = self::getContainer()->get('router')->getRouteCollection()->get($name);

        self::assertNotNull($route, 'Missing route: ' . $name);
        self::assertSame($path, $route->getPath());
        self::assertSame($methods, $route->getMethods());
        if (str_contains($path, '{id}')) {
            self::assertSame('\d+', $route->getRequirement('id'));
        }
        if (str_contains($path, '{format}')) {
            self::assertSame('csv|xlsx|pdf', $route->getRequirement('format'));
        }
    }

    public function testPluginHasNoOtherRoutes(): void
    {
        self::bootKernel();
        $names = [];
        foreach (self::getContainer()->get('router')->getRouteCollection() as $name => $route) {
            if (str_contains((string) $route->getDefault('_controller'), 'ReportBuilderBundle')) {
                $names[] = $name;
            }
        }

        self::assertEqualsCanonicalizing(array_keys(iterator_to_array(self::getRoutes())), $names);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function getTemplates(): iterable
    {
        foreach ((array) glob(\dirname(__DIR__, 2) . '/Resources/views/*.twig') as $file) {
            yield basename((string) $file) => [basename((string) $file)];
        }
    }

    #[DataProvider('getTemplates')]
    public function testTemplatesCompile(string $template): void
    {
        self::bootKernel();

        self::assertNotNull(self::getContainer()->get('twig')->load('@ReportBuilder/' . $template));
    }

    public function testThereAreTemplates(): void
    {
        self::assertCount(7, iterator_to_array(self::getTemplates()));
    }

    /**
     * Only reads the structure of the database, which ends the transaction the other tests run in.
     */
    #[SkipDatabaseRollback]
    public function testDatabaseTablesMatchTheEntity(): void
    {
        self::bootKernel();
        $em = $this->getEntityManager();

        // what Doctrine would change to bring the database in line with the entities: nothing for the plugin
        // (the table in which Doctrine remembers the executed migrations has no entity)
        $statements = (new SchemaTool($em))->getUpdateSchemaSql($em->getMetadataFactory()->getAllMetadata());
        $own = array_values(array_filter(
            $statements,
            static fn (string $sql) => str_contains($sql, 'report_builder') && !str_contains($sql, 'bundle_migration_report_builder')
        ));

        self::assertSame([], $own, 'The migration and the entity SavedReport are out of sync');
    }

    public function testDatabaseTables(): void
    {
        self::bootKernel();
        $schema = $this->getEntityManager()->getConnection()->createSchemaManager();

        self::assertTrue($schema->tablesExist(['kimai2_report_builder_reports', 'kimai2_report_builder_reports_teams', 'bundle_migration_report_builder']));

        $columns = array_keys($schema->listTableColumns('kimai2_report_builder_reports'));
        self::assertSame(['id', 'user_id', 'name', 'description', 'visibility', 'settings', 'created_at', 'modified_at'], $columns);

        // reports and shares disappear together with their user and team
        foreach (['kimai2_report_builder_reports' => 1, 'kimai2_report_builder_reports_teams' => 2] as $table => $count) {
            $foreignKeys = $schema->listTableForeignKeys($table);
            self::assertCount($count, $foreignKeys);
            foreach ($foreignKeys as $foreignKey) {
                self::assertSame('CASCADE', $foreignKey->onDelete());
            }
        }

        self::assertSame(1, (int) $this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM bundle_migration_report_builder'));
    }

    public function testEntityMapping(): void
    {
        self::bootKernel();
        $metadata = $this->getEntityManager()->getClassMetadata(SavedReport::class);

        self::assertSame('kimai2_report_builder_reports', $metadata->getTableName());
        self::assertSame(['id', 'name', 'description', 'visibility', 'settings', 'createdAt', 'modifiedAt'], $metadata->getFieldNames());
        self::assertSame(['owner', 'teams'], $metadata->getAssociationNames());
        // not stored: the settings as object for the form
        self::assertFalse($metadata->hasField('settingsModel'));
    }

    /**
     * The HTML that is turned into the PDF.
     */
    private function pdfHtml(ReportSettings $settings, string $name, string $locale = 'en'): string
    {
        self::bootKernel();
        $data = Scenario::create($this->getEntityManager());
        $container = self::getContainer();
        $container->get('security.token_storage')->setToken(new UsernamePasswordToken($data->susan, 'secured_area', $data->susan->getRoles()));

        $request = Request::create('/' . $locale . '/reporting/builder/1/export/pdf');
        $request->setLocale($locale);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $container->get('request_stack')->push($request);

        $settings->dateRange = ReportSettings::RANGE_CUSTOM;
        $settings->begin = new \DateTimeImmutable('2026-01-01');
        $settings->end = new \DateTimeImmutable('2026-02-28');
        $result = $container->get(ReportBuilder::class)->build($settings, $data->susan, new \App\Timesheet\DateTimeFactory(new \DateTimeZone(Scenario::TIMEZONE)), $locale);

        $report = new SavedReport();
        $report->setOwner($data->susan);
        $report->setName($name);

        return $container->get('twig')->render('@ReportBuilder/export.pdf.twig', ['report' => $report, 'result' => $result]);
    }

    public function testPdfContent(): void
    {
        $settings = new ReportSettings();
        $settings->showRevenue = true;
        $settings->showCost = true;
        $settings->showProfit = true;
        $settings->rounding = 15;

        $html = $this->pdfHtml($settings, 'Customers <b>&</b> projects');
        $text = (string) preg_replace('/\s+/', ' ', strip_tags($html));

        self::assertStringContainsString('<h1>Customers &lt;b&gt;&amp;&lt;/b&gt; projects</h1>', $html);
        self::assertStringContainsString('Customer › Project', $text);
        foreach (['Acme', 'Alpha', 'Apollo', 'Beta', 'Bravo', 'Revenue', 'Costs', 'Profit', '€340.00', '$250.00', '5:00', '2:30', '7:30', '590.00'] as $expected) {
            self::assertStringContainsString($expected, $text, $expected);
        }
        // rounded to 15 minutes, which is mentioned
        self::assertStringContainsString('15', $text);
        self::assertStringNotContainsString('report_builder.', $html);
        self::assertStringNotContainsString('<script', $html);
    }

    public function testPdfContentWithEntriesAndTags(): void
    {
        $settings = new ReportSettings();
        $settings->groups = ['tag', 'billable'];
        $settings->showEntries = true;

        $html = $this->pdfHtml($settings, 'Tags');
        $text = (string) preg_replace('/\s+/', ' ', strip_tags($html));

        foreach (['internal', 'urgent', 'no tag', 'Billable: Yes', 'Billable: No', 'Login form', 'Refactoring', 'Workshop', 'John Doe', 'tony_teamlead', '08:00', '23:30', 'counted under each of their tags'] as $expected) {
            self::assertStringContainsString($expected, $text);
        }
        self::assertSame(8, substr_count($html, '<tr class="entry">'), 'Seven entries, one of them under two tags');
    }

    public function testPdfContentInGerman(): void
    {
        $settings = new ReportSettings();
        $settings->groups = ['month'];

        $html = $this->pdfHtml($settings, 'Monate', 'de');

        self::assertStringContainsString('<html lang="de">', $html);
        self::assertStringContainsString('Januar 2026', $html);
        self::assertStringContainsString('Februar 2026', $html);
        self::assertStringNotContainsString('report_builder.', $html);
    }

    public function testPdfContentOfEmptyReport(): void
    {
        // nothing is exported without being billable
        $settings = new ReportSettings();
        $settings->groups = ['activity'];
        $settings->billable = ReportSettings::FILTER_NO;
        $settings->exported = ReportSettings::FILTER_YES;

        $html = $this->pdfHtml($settings, 'Nothing');
        self::assertStringContainsString('No time entries found for this period.', $html);
        self::assertStringNotContainsString('<table>', $html);
    }
}
