<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Tests\Controller;

use App\Entity\Role;
use App\Entity\RolePermission;
use App\Entity\Team;
use App\Entity\User;
use App\Tests\Controller\AbstractControllerBaseTestCase;
use App\User\PermissionService;
use KimaiPlugin\ReportBuilderBundle\Controller\ReportController;
use KimaiPlugin\ReportBuilderBundle\Entity\SavedReport;
use KimaiPlugin\ReportBuilderBundle\Form\ReportSettingsForm;
use KimaiPlugin\ReportBuilderBundle\Tests\Scenario;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\HttpKernelBrowser;

/**
 * Clicks through the pages of the plugin as the different roles of Kimai.
 * The time entries and their sums are described in Scenario.
 */
#[CoversClass(ReportController::class)]
class ReportControllerTest extends AbstractControllerBaseTestCase
{
    private const FORM = 'form[name=saved_report_form]';

    private Scenario $data;

    /**
     * @return array{0: HttpKernelBrowser, 1: Scenario}
     */
    private function login(string $role = User::ROLE_SUPER_ADMIN): HttpKernelBrowser
    {
        $client = $this->getClientForAuthenticatedUser($role);
        $this->data = Scenario::create($this->getEntityManager());

        return $client;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function report(User $owner, string $name = 'Overview', array $settings = [], string $visibility = SavedReport::VISIBILITY_PRIVATE, ?Team $team = null, ?string $description = null): int
    {
        $report = new SavedReport();
        $report->setOwner($owner);
        $report->setName($name);
        $report->setDescription($description);
        $report->setVisibility($visibility);
        if ($team !== null) {
            $report->addTeam($team);
        }
        $report->setSettings(array_merge([
            'dateRange' => 'custom',
            'begin' => '2026-01-01',
            'end' => '2026-02-28',
            'groups' => ['customer', 'project'],
        ], $settings));

        $em = $this->getEntityManager();
        $em->persist($report);
        $em->flush();

        return (int) $report->getId();
    }

    private function find(int $id): ?SavedReport
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->getRepository(SavedReport::class)->find($id);
    }

    private function findByName(string $name): ?SavedReport
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->getRepository(SavedReport::class)->findOneBy(['name' => $name]);
    }

    private function reportCount(): int
    {
        return $this->getEntityManager()->getRepository(SavedReport::class)->count([]);
    }

    /**
     * Takes a permission away from a role, as an administrator would do it on the roles screen.
     */
    private function revoke(string $roleName, string $permission): void
    {
        $em = $this->getEntityManager();
        $role = $em->getRepository(Role::class)->findOneBy(['name' => $roleName]);
        if ($role === null) {
            $role = (new Role())->setName($roleName);
            $em->persist($role);
            $em->flush();
        }

        $service = self::getContainer()->get(PermissionService::class);
        self::assertInstanceOf(PermissionService::class, $service);
        $service->saveRolePermission((new RolePermission())->setRole($role)->setPermission($permission)->setAllowed(false));
    }

    private function content(HttpKernelBrowser $client): string
    {
        return (string) $client->getResponse()->getContent();
    }

    /**
     * The rows of the report table: label => cells.
     *
     * @return array<string, string[]>
     */
    private function table(HttpKernelBrowser $client, string $selector = 'table.report-builder-table tbody tr'): array
    {
        $rows = [];
        foreach ($client->getCrawler()->filter($selector) as $row) {
            $cells = [];
            foreach ($row->childNodes as $cell) {
                if ($cell instanceof \DOMElement) {
                    $cells[] = trim((string) preg_replace('/\s+/', ' ', $cell->textContent));
                }
            }
            $rows[(string) array_shift($cells)] = $cells;
        }

        return $rows;
    }

    /**
     * @return string[]
     */
    private function total(HttpKernelBrowser $client): array
    {
        return array_values($this->table($client, 'table.report-builder-table tfoot tr'))[0];
    }

    /**
     * @return array<int, array<int, string>>
     */
    private function csv(HttpKernelBrowser $client): array
    {
        self::assertInstanceOf(BinaryFileResponse::class, $client->getResponse());
        $content = (string) $client->getInternalResponse()->getContent();
        self::assertStringStartsWith("\xEF\xBB\xBF", $content);

        $rows = [];
        $handle = fopen('php://memory', 'r+');
        self::assertIsResource($handle);
        fwrite($handle, substr($content, 3));
        rewind($handle);
        while (($row = fgetcsv($handle, null, ';', '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    // ------------------------------------------------------------------ access

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function getUrls(): iterable
    {
        yield 'index' => ['/reporting/builder', 'GET'];
        yield 'create' => ['/reporting/builder/create', 'GET'];
        yield 'create post' => ['/reporting/builder/create', 'POST'];
        yield 'view' => ['/reporting/builder/1', 'GET'];
        yield 'edit' => ['/reporting/builder/1/edit', 'GET'];
        yield 'edit post' => ['/reporting/builder/1/edit', 'POST'];
        yield 'csv' => ['/reporting/builder/1/export/csv', 'GET'];
        yield 'xlsx' => ['/reporting/builder/1/export/xlsx', 'GET'];
        yield 'pdf' => ['/reporting/builder/1/export/pdf', 'GET'];
        yield 'duplicate' => ['/reporting/builder/1/duplicate', 'POST'];
        yield 'delete' => ['/reporting/builder/1/delete', 'POST'];
    }

    #[DataProvider('getUrls')]
    public function testIsSecure(string $url, string $method): void
    {
        $this->assertUrlIsSecured($url, $method);
    }

    #[DataProvider('getUrls')]
    public function testNothingWorksWithoutThePermissionToViewReports(string $url, string $method): void
    {
        $client = $this->login(User::ROLE_USER);
        $this->report($this->data->john);
        $id = $this->report($this->data->john, 'Mine');
        $this->revoke('ROLE_USER', 'view_custom_report');

        $this->request($client, str_replace('/1', '/' . $id, $url), $method);

        $this->assertAccessDenied($client);
        self::assertNotNull($this->find($id));
    }

    public function testNothingWorksWithoutAccessToReporting(): void
    {
        $client = $this->login(User::ROLE_USER);
        $this->revoke('ROLE_USER', 'view_reporting');

        $this->request($client, '/reporting/builder');

        $this->assertAccessDenied($client);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function getRoles(): iterable
    {
        yield 'user' => [User::ROLE_USER];
        yield 'teamlead' => [User::ROLE_TEAMLEAD];
        yield 'admin' => [User::ROLE_ADMIN];
        yield 'super admin' => [User::ROLE_SUPER_ADMIN];
    }

    #[DataProvider('getRoles')]
    public function testEveryRoleCanUseTheReports(string $role): void
    {
        $client = $this->login($role);

        $this->assertAccessIsGranted($client, '/reporting/builder');
        self::assertCount(1, $client->getCrawler()->filter('a[href$="/reporting/builder/create"]'));
        $this->assertAccessIsGranted($client, '/reporting/builder/create');
        self::assertCount(1, $client->getCrawler()->filter(self::FORM));
    }

    public function testWrongMethodsAreRejected(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan);

        foreach (['/duplicate', '/delete'] as $action) {
            $this->request($client, '/reporting/builder/' . $id . $action);
            self::assertSame(405, $client->getResponse()->getStatusCode(), $action);
        }
        $this->request($client, '/reporting/builder/' . $id, 'POST');
        self::assertSame(405, $client->getResponse()->getStatusCode());
        $this->request($client, '/reporting/builder', 'POST');
        self::assertSame(405, $client->getResponse()->getStatusCode());
        self::assertNotNull($this->find($id));
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function getUnknownReports(): iterable
    {
        yield 'view' => ['/reporting/builder/99999', 'GET'];
        yield 'edit' => ['/reporting/builder/99999/edit', 'GET'];
        yield 'export' => ['/reporting/builder/99999/export/csv', 'GET'];
        yield 'duplicate' => ['/reporting/builder/99999/duplicate', 'POST'];
        yield 'delete' => ['/reporting/builder/99999/delete', 'POST'];
        yield 'no number' => ['/reporting/builder/abc', 'GET'];
        yield 'unknown export format' => ['/reporting/builder/1/export/json', 'GET'];
    }

    #[DataProvider('getUnknownReports')]
    public function testUnknownReport(string $url, string $method): void
    {
        $client = $this->login();

        $this->request($client, $url, $method);

        self::assertSame(404, $client->getResponse()->getStatusCode());
    }

    // ------------------------------------------------------------------ integration into Kimai

    public function testReportIsListedOnTheReportingPage(): void
    {
        $client = $this->login(User::ROLE_USER);

        $this->assertAccessIsGranted($client, '/reporting/');

        $link = $client->getCrawler()->filter('a[href$="/reporting/builder"]');
        self::assertGreaterThanOrEqual(1, $link->count());
        self::assertStringContainsString('Custom reports', $this->content($client));
    }

    public function testReportIsNotListedWithoutPermission(): void
    {
        $client = $this->login(User::ROLE_USER);
        $this->revoke('ROLE_USER', 'view_custom_report');

        $this->assertAccessIsGranted($client, '/reporting/');

        self::assertCount(0, $client->getCrawler()->filter('a[href$="/reporting/builder"]'));
    }

    public function testPermissionsCanBeManagedOnTheRolesScreen(): void
    {
        $client = $this->login();

        $this->assertAccessIsGranted($client, '/admin/permissions');

        $content = $this->content($client);
        self::assertStringContainsString('Custom reports', $content);
        foreach (['view_custom_report', 'create_custom_report', 'manage_custom_report'] as $permission) {
            self::assertStringContainsString($permission, $content);
        }
    }

    // ------------------------------------------------------------------ list of reports

    public function testEmptyList(): void
    {
        $client = $this->login(User::ROLE_USER);

        $this->assertAccessIsGranted($client, '/reporting/builder');

        self::assertStringContainsString('There are no reports yet.', $this->content($client));
        self::assertCount(0, $client->getCrawler()->filter('table'));
    }

    public function testListShowsOwnAndSharedReports(): void
    {
        $client = $this->login(User::ROLE_USER);
        $other = new Team('Other team');
        $other->addTeamlead($this->data->anna);
        $this->getEntityManager()->persist($other);

        $this->report($this->data->john, 'My private report', ['dateRange' => 'last_month', 'groups' => ['user', 'day']], description: 'Just for me');
        $this->report($this->data->tony, 'Private report of tony');
        $this->report($this->data->tony, 'Report for all', visibility: SavedReport::VISIBILITY_ALL);
        $this->report($this->data->tony, 'Report for team blue', visibility: SavedReport::VISIBILITY_TEAMS, team: $this->data->blue);
        $this->report($this->data->anna, 'Report for other team', visibility: SavedReport::VISIBILITY_TEAMS, team: $other);
        $this->report($this->data->anna, 'Team report without team', visibility: SavedReport::VISIBILITY_TEAMS);

        $this->assertAccessIsGranted($client, '/reporting/builder');
        $rows = $this->table($client, 'table tbody tr');

        // sorted by name
        self::assertSame(['My private report Just for me', 'Report for all Shared by tony_teamlead', 'Report for team blue Shared by tony_teamlead'], array_keys($rows));
        self::assertSame('Last month', $rows['My private report Just for me'][0]);
        self::assertSame('User › Day', $rows['My private report Just for me'][1]);
        self::assertSame('Only me', $rows['My private report Just for me'][2]);
        self::assertStringContainsString('Blue', $rows['Report for team blue Shared by tony_teamlead'][2]);
        self::assertStringContainsString('1/1/2026', $rows['Report for all Shared by tony_teamlead'][0]);
        self::assertStringContainsString('2/28/2026', $rows['Report for all Shared by tony_teamlead'][0]);

        // own reports can be edited and deleted, every report can be copied
        $crawler = $client->getCrawler();
        self::assertCount(1, $crawler->filter('table a[href$="/edit"]'));
        self::assertCount(1, $crawler->filter('table form[action$="/delete"]'));
        self::assertCount(3, $crawler->filter('table form[action$="/duplicate"]'));
    }

    public function testSuperAdminSeesAllReports(): void
    {
        $client = $this->login();
        $this->report($this->data->john, 'Private report of john');
        $this->report($this->data->tony, 'Private report of tony');

        $this->assertAccessIsGranted($client, '/reporting/builder');

        self::assertCount(2, $client->getCrawler()->filter('table tbody tr'));
        self::assertCount(2, $client->getCrawler()->filter('table a[href$="/edit"]'));
        self::assertCount(2, $client->getCrawler()->filter('table form[action$="/delete"]'));
    }

    public function testAdminDoesNotSeePrivateReportsOfOthers(): void
    {
        $client = $this->login(User::ROLE_ADMIN);
        $id = $this->report($this->data->john, 'Private report of john');

        $this->assertAccessIsGranted($client, '/reporting/builder');
        self::assertCount(0, $client->getCrawler()->filter('table tbody tr'));

        $this->request($client, '/reporting/builder/' . $id);
        $this->assertAccessDenied($client);
    }

    public function testListWithoutPermissionToCreate(): void
    {
        $client = $this->login(User::ROLE_USER);
        $this->report($this->data->john, 'My report');
        $this->report($this->data->tony, 'Report for all', visibility: SavedReport::VISIBILITY_ALL);
        $this->revoke('ROLE_USER', 'create_custom_report');

        $this->assertAccessIsGranted($client, '/reporting/builder');
        $crawler = $client->getCrawler();

        self::assertCount(2, $crawler->filter('table tbody tr'));
        self::assertCount(0, $crawler->filter('a[href$="/reporting/builder/create"]'));
        self::assertCount(0, $crawler->filter('table a[href$="/edit"]'));
        self::assertCount(0, $crawler->filter('table form'));
    }

    // ------------------------------------------------------------------ create

    public function testCreateFormHasDefaults(): void
    {
        $client = $this->login();

        $this->assertAccessIsGranted($client, '/reporting/builder/create');
        $values = $client->getCrawler()->filter(self::FORM)->form()->getValues();

        self::assertSame('', $values['saved_report_form[name]']);
        self::assertSame('private', $values['saved_report_form[visibility]']);
        self::assertSame('this_month', $values['saved_report_form[settingsModel][dateRange]']);
        self::assertSame('customer', $values['saved_report_form[settingsModel][group1]']);
        self::assertSame('project', $values['saved_report_form[settingsModel][group2]']);
        self::assertSame('', $values['saved_report_form[settingsModel][group3]']);
        self::assertSame('', $values['saved_report_form[settingsModel][group4]']);
        self::assertSame('all', $values['saved_report_form[settingsModel][billable]']);
        self::assertSame('all', $values['saved_report_form[settingsModel][exported]']);
        self::assertSame('0', $values['saved_report_form[settingsModel][rounding]']);
        self::assertSame('name', $values['saved_report_form[settingsModel][sortBy]']);
        self::assertSame('asc', $values['saved_report_form[settingsModel][sortOrder]']);
        self::assertSame('bar', $values['saved_report_form[settingsModel][chart]']);
        self::assertArrayNotHasKey('saved_report_form[settingsModel][showEntries]', $values);
        self::assertSame('1', $values['saved_report_form[settingsModel][showDescriptions]']);
        self::assertArrayNotHasKey('saved_report_form[settingsModel][showRevenue]', $values);
    }

    public function testCreate(): void
    {
        $client = $this->login();

        $this->assertAccessIsGranted($client, '/reporting/builder/create');
        $form = $client->getCrawler()->filter(self::FORM)->form();
        $form['saved_report_form[settingsModel][showEntries]']->tick();
        $form['saved_report_form[settingsModel][showDescriptions]']->untick();
        $form['saved_report_form[settingsModel][showRevenue]']->tick();
        $form['saved_report_form[settingsModel][showProfit]']->tick();
        $client->submit($form, [
            'saved_report_form[name]' => 'Acme in January',
            'saved_report_form[description]' => 'Everything for one customer',
            'saved_report_form[visibility]' => 'all',
            'saved_report_form[settingsModel][dateRange]' => 'custom',
            'saved_report_form[settingsModel][begin]' => '2026-01-01',
            'saved_report_form[settingsModel][end]' => '2026-01-31',
            'saved_report_form[settingsModel][customers]' => [$this->data->acme->getId()],
            'saved_report_form[settingsModel][projects]' => [$this->data->alpha->getId(), $this->data->apollo->getId()],
            'saved_report_form[settingsModel][activities]' => [$this->data->development->getId()],
            'saved_report_form[settingsModel][users]' => [$this->data->john->getId(), $this->data->tony->getId()],
            'saved_report_form[settingsModel][teams]' => [$this->data->blue->getId()],
            'saved_report_form[settingsModel][tags]' => [$this->data->urgent->getId(), $this->data->internal->getId()],
            'saved_report_form[settingsModel][' . ReportSettingsForm::customFieldName('extra_charge') . ']' => 'yes',
            'saved_report_form[settingsModel][' . ReportSettingsForm::customFieldName('ticket') . ']' => 'ABC',
            'saved_report_form[settingsModel][billable]' => 'yes',
            'saved_report_form[settingsModel][exported]' => 'no',
            'saved_report_form[settingsModel][group1]' => 'user',
            'saved_report_form[settingsModel][group2]' => '',
            'saved_report_form[settingsModel][group3]' => 'tag',
            'saved_report_form[settingsModel][group4]' => 'user',
            'saved_report_form[settingsModel][rounding]' => '15',
            'saved_report_form[settingsModel][sortBy]' => 'duration',
            'saved_report_form[settingsModel][sortOrder]' => 'desc',
            'saved_report_form[settingsModel][chart]' => 'pie',
        ]);

        $report = $this->findByName('Acme in January');
        self::assertNotNull($report);
        $this->assertIsRedirect($client, '/reporting/builder/' . $report->getId());

        self::assertSame($this->data->susan->getId(), $report->getOwner()?->getId());
        self::assertSame('Everything for one customer', $report->getDescription());
        self::assertSame('all', $report->getVisibility());
        self::assertCount(0, $report->getTeams());
        self::assertEquals([
            'dateRange' => 'custom',
            'begin' => '2026-01-01',
            'end' => '2026-01-31',
            'customers' => [$this->data->acme->getId()],
            'projects' => [$this->data->alpha->getId(), $this->data->apollo->getId()],
            'activities' => [$this->data->development->getId()],
            'users' => [$this->data->john->getId(), $this->data->tony->getId()],
            'teams' => [$this->data->blue->getId()],
            'tags' => [$this->data->urgent->getId(), $this->data->internal->getId()],
            'customFields' => ['extra_charge' => 'yes', 'ticket' => 'ABC'],
            'billable' => 'yes',
            'exported' => 'no',
            // the gap and the repeated level are removed
            'groups' => ['user', 'tag'],
            'sortBy' => 'duration',
            'sortOrder' => 'desc',
            'showEntries' => true,
            'showDescriptions' => false,
            'showRevenue' => true,
            'showCost' => false,
            'showProfit' => true,
            'rounding' => 15,
            'chart' => 'pie',
        ], $report->getSettings());

        // the new report is shown right away: only entry 1 matches all filters
        $client->followRedirect();
        $this->assertSuccessResponse($client);
        $this->assertHasFlashSuccess($client);
        self::assertSame('1:30', $this->total($client)[0]);
    }

    public function testCreateWithMinimalInput(): void
    {
        $client = $this->login(User::ROLE_USER);

        $this->assertAccessIsGranted($client, '/reporting/builder/create');
        $client->submit($client->getCrawler()->filter(self::FORM)->form(), ['saved_report_form[name]' => 'Minimal']);

        $report = $this->findByName('Minimal');
        self::assertNotNull($report);
        $this->assertIsRedirect($client, '/reporting/builder/' . $report->getId());
        self::assertSame($this->data->john->getId(), $report->getOwner()?->getId());
        self::assertSame('private', $report->getVisibility());
        self::assertNull($report->getDescription());
        self::assertSame('this_month', $report->getSettings()['dateRange']);
        self::assertNull($report->getSettings()['begin']);
        self::assertSame(['customer', 'project'], $report->getSettings()['groups']);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function getInvalidInput(): iterable
    {
        yield 'no name' => [['saved_report_form[name]' => ''], 'This value should not be blank'];
        yield 'name too long' => [['saved_report_form[name]' => str_repeat('a', 101)], 'This value is too long'];
        yield 'no grouping and no entries' => [
            ['saved_report_form[name]' => 'X', 'saved_report_form[settingsModel][group1]' => '', 'saved_report_form[settingsModel][group2]' => ''],
            'Choose at least one grouping level or list the individual time entries.',
        ];
        yield 'own period without dates' => [
            ['saved_report_form[name]' => 'X', 'saved_report_form[settingsModel][dateRange]' => 'custom'],
            'This value should not be blank',
        ];
        yield 'own period without end' => [
            ['saved_report_form[name]' => 'X', 'saved_report_form[settingsModel][dateRange]' => 'custom', 'saved_report_form[settingsModel][begin]' => '2026-01-01'],
            'This value should not be blank',
        ];
        yield 'end before begin' => [
            ['saved_report_form[name]' => 'X', 'saved_report_form[settingsModel][dateRange]' => 'custom', 'saved_report_form[settingsModel][begin]' => '2026-02-01', 'saved_report_form[settingsModel][end]' => '2026-01-01'],
            'The end date must not be earlier than the start date.',
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('getInvalidInput')]
    public function testCreateWithInvalidInput(array $input, string $message): void
    {
        $client = $this->login();

        $this->assertAccessIsGranted($client, '/reporting/builder/create');
        $client->submit($client->getCrawler()->filter(self::FORM)->form(), $input);

        // the form is shown again with the error, nothing was saved
        self::assertFalse($client->getResponse()->isRedirect());
        self::assertCount(1, $client->getCrawler()->filter(self::FORM));
        self::assertStringContainsString($message, $this->content($client));
        self::assertSame(0, $this->reportCount());
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function getManipulatedInput(): iterable
    {
        yield 'period' => ['dateRange', 'all_time'];
        yield 'grouping' => ['group1', 'password'];
        yield 'billable' => ['billable', 'maybe'];
        yield 'rounding' => ['rounding', '7'];
        yield 'chart' => ['chart', 'line'];
    }

    #[DataProvider('getManipulatedInput')]
    public function testCreateRejectsValuesThatAreNotOffered(string $field, string $value): void
    {
        $client = $this->login();

        $this->assertAccessIsGranted($client, '/reporting/builder/create');
        $form = $client->getCrawler()->filter(self::FORM)->form();
        $form->disableValidation();
        $client->submit($form, ['saved_report_form[name]' => 'X', 'saved_report_form[settingsModel][' . $field . ']' => $value]);

        self::assertFalse($client->getResponse()->isRedirect());
        self::assertSame(0, $this->reportCount());
    }

    public function testCreateNeedsASecurityToken(): void
    {
        $client = $this->login();

        $this->assertAccessIsGranted($client, '/reporting/builder/create');
        $client->submit($client->getCrawler()->filter(self::FORM)->form(), [
            'saved_report_form[name]' => 'X',
            'saved_report_form[_token]' => 'invalid',
        ]);

        self::assertFalse($client->getResponse()->isRedirect());
        self::assertSame(0, $this->reportCount());
    }

    public function testCreateIsNotPossibleWithoutPermission(): void
    {
        $client = $this->login(User::ROLE_USER);
        $this->revoke('ROLE_USER', 'create_custom_report');

        $this->request($client, '/reporting/builder/create');
        $this->assertAccessDenied($client);

        $this->request($client, '/reporting/builder/create', 'POST', ['saved_report_form' => ['name' => 'X']]);
        $this->assertAccessDenied($client);
        self::assertSame(0, $this->reportCount());
    }

    public function testSharingWithTeams(): void
    {
        $client = $this->login();

        $this->assertAccessIsGranted($client, '/reporting/builder/create');
        $client->submit($client->getCrawler()->filter(self::FORM)->form(), [
            'saved_report_form[name]' => 'For the team',
            'saved_report_form[visibility]' => 'teams',
            'saved_report_form[teams]' => [$this->data->blue->getId()],
        ]);

        $report = $this->findByName('For the team');
        self::assertNotNull($report);
        self::assertSame('teams', $report->getVisibility());
        self::assertCount(1, $report->getTeams());
        self::assertSame('Blue', $report->getTeams()->first()->getName());

        // making the report private again also removes the teams
        $this->assertAccessIsGranted($client, '/reporting/builder/' . $report->getId() . '/edit');
        $form = $client->getCrawler()->filter(self::FORM)->form();
        self::assertSame([(string) $this->data->blue->getId()], $form->getValues()['saved_report_form[teams]']);
        $client->submit($form, ['saved_report_form[visibility]' => 'private']);

        $report = $this->findByName('For the team');
        self::assertNotNull($report);
        self::assertSame('private', $report->getVisibility());
        self::assertCount(0, $report->getTeams());
    }

    // ------------------------------------------------------------------ edit

    public function testEdit(): void
    {
        $client = $this->login(User::ROLE_USER);
        $id = $this->report($this->data->john, 'Before', [
            'groups' => ['user', 'month', 'day'],
            'customers' => [$this->data->acme->getId()],
            'tags' => [$this->data->urgent->getId()],
            'showEntries' => true,
            'rounding' => 30,
            'chart' => 'none',
        ], description: 'Old text');

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id . '/edit');
        $form = $client->getCrawler()->filter(self::FORM)->form();
        $values = $form->getValues();

        // the form shows what was saved
        self::assertSame('Before', $values['saved_report_form[name]']);
        self::assertSame('Old text', $values['saved_report_form[description]']);
        self::assertSame('custom', $values['saved_report_form[settingsModel][dateRange]']);
        self::assertSame('2026-01-01', $values['saved_report_form[settingsModel][begin]']);
        self::assertSame('2026-02-28', $values['saved_report_form[settingsModel][end]']);
        self::assertSame([(string) $this->data->acme->getId()], $values['saved_report_form[settingsModel][customers]']);
        self::assertSame([(string) $this->data->urgent->getId()], $values['saved_report_form[settingsModel][tags]']);
        self::assertSame('user', $values['saved_report_form[settingsModel][group1]']);
        self::assertSame('month', $values['saved_report_form[settingsModel][group2]']);
        self::assertSame('day', $values['saved_report_form[settingsModel][group3]']);
        self::assertSame('', $values['saved_report_form[settingsModel][group4]']);
        self::assertSame('1', $values['saved_report_form[settingsModel][showEntries]']);
        self::assertSame('30', $values['saved_report_form[settingsModel][rounding]']);
        self::assertSame('none', $values['saved_report_form[settingsModel][chart]']);

        $form['saved_report_form[settingsModel][showEntries]']->untick();
        $client->submit($form, [
            'saved_report_form[name]' => 'After',
            'saved_report_form[description]' => '',
            'saved_report_form[settingsModel][dateRange]' => 'last_month',
            'saved_report_form[settingsModel][customers]' => [],
            'saved_report_form[settingsModel][group1]' => 'project',
            'saved_report_form[settingsModel][group2]' => '',
            'saved_report_form[settingsModel][group3]' => '',
        ]);

        $this->assertIsRedirect($client, '/reporting/builder/' . $id);
        $report = $this->find($id);
        self::assertNotNull($report);
        self::assertSame('After', $report->getName());
        self::assertNull($report->getDescription());
        self::assertSame($this->data->john->getId(), $report->getOwner()?->getId());

        $settings = $report->getSettings();
        self::assertSame('last_month', $settings['dateRange']);
        // fixed dates are only kept for an own period
        self::assertNull($settings['begin']);
        self::assertNull($settings['end']);
        self::assertSame([], $settings['customers']);
        self::assertSame([$this->data->urgent->getId()], $settings['tags']);
        self::assertSame(['project'], $settings['groups']);
        self::assertFalse($settings['showEntries']);
        self::assertSame(30, $settings['rounding']);
        self::assertSame(1, $this->reportCount());
    }

    public function testCustomFieldFilterInReportAndForm(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'Extra', ['groups' => ['user'], 'customFields' => ['extra_charge' => 'yes', 'deleted_field' => 'x']]);

        // entries 1 (john, 90 minutes) and 4 (tony, 45 minutes)
        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id);
        self::assertSame(['John Doe' => ['1:30'], 'tony_teamlead' => ['0:45']], $this->table($client));

        $this->request($client, '/reporting/builder/' . $id . '/export/csv');
        self::assertSame([['User', 'Entries', 'Hours'], ['John Doe', '1', '1.50'], ['tony_teamlead', '1', '0.75']], $this->csv($client));

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id . '/edit');
        $form = $client->getCrawler()->filter(self::FORM)->form();
        $extra = 'saved_report_form[settingsModel][' . ReportSettingsForm::customFieldName('extra_charge') . ']';
        $ticket = 'saved_report_form[settingsModel][' . ReportSettingsForm::customFieldName('ticket') . ']';
        self::assertSame('yes', $form->getValues()[$extra]);
        self::assertSame('', $form->getValues()[$ticket]);
        // the fields are labelled like the custom fields
        self::assertStringContainsString('Extra charge', $this->content($client));
        self::assertStringContainsString('Ticket', $this->content($client));
        self::assertStringNotContainsString('Secret', $this->content($client));

        $client->submit($form, [$extra => 'no', $ticket => 'ABC']);
        $this->assertIsRedirect($client, '/reporting/builder/' . $id);
        self::assertSame(['extra_charge' => 'no', 'ticket' => 'ABC'], $this->find($id)?->getSettings()['customFields']);

        // "no" and a ticket with ABC: entry 5 of tony
        $client->followRedirect();
        self::assertSame(['tony_teamlead' => ['2:00']], $this->table($client));
    }

    public function testEditWithInvalidInputKeepsTheReport(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'Before');

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id . '/edit');
        $client->submit($client->getCrawler()->filter(self::FORM)->form(), ['saved_report_form[name]' => '']);

        self::assertFalse($client->getResponse()->isRedirect());
        self::assertSame('Before', $this->find($id)?->getName());
    }

    public function testReportsOfOthersCanNotBeEdited(): void
    {
        $client = $this->login(User::ROLE_TEAMLEAD);
        $private = $this->report($this->data->john, 'Private');
        $shared = $this->report($this->data->john, 'Shared', visibility: SavedReport::VISIBILITY_ALL);

        foreach ([$private, $shared] as $id) {
            $this->request($client, '/reporting/builder/' . $id . '/edit');
            $this->assertAccessDenied($client);

            $this->request($client, '/reporting/builder/' . $id . '/edit', 'POST', ['saved_report_form' => ['name' => 'Hacked']]);
            $this->assertAccessDenied($client);
        }

        self::assertSame('Private', $this->find($private)?->getName());
        self::assertSame('Shared', $this->find($shared)?->getName());
    }

    public function testSuperAdminEditsReportsOfOthers(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->john, 'Report of john');

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id . '/edit');
        $client->submit($client->getCrawler()->filter(self::FORM)->form(), ['saved_report_form[name]' => 'Renamed']);

        $this->assertIsRedirect($client, '/reporting/builder/' . $id);
        $report = $this->find($id);
        self::assertSame('Renamed', $report?->getName());
        // the report still belongs to its author
        self::assertSame($this->data->john->getId(), $report?->getOwner()?->getId());
    }

    public function testOwnReportCanNotBeEditedWithoutPermissionToCreate(): void
    {
        $client = $this->login(User::ROLE_USER);
        $id = $this->report($this->data->john, 'Mine');
        $this->revoke('ROLE_USER', 'create_custom_report');

        $this->request($client, '/reporting/builder/' . $id . '/edit');
        $this->assertAccessDenied($client);

        // it can still be opened
        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id);
        self::assertCount(0, $client->getCrawler()->filter('a[href$="/reporting/builder/' . $id . '/edit"]'));
    }

    // ------------------------------------------------------------------ view

    public function testView(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'Customers and projects', ['showRevenue' => true, 'showCost' => true, 'showProfit' => true], description: "First line\nSecond line");

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id);
        $content = $this->content($client);

        self::assertStringContainsString('Customers and projects', $content);
        self::assertStringContainsString("First line<br />\nSecond line", $content);
        self::assertSame([
            'Acme' => ['4:36', '€340.00', '€145.00', '€195.00'],
            'Alpha' => ['2:35', '€240.00', '€105.00', '€135.00'],
            'Apollo' => ['2:01', '€100.00', '€40.00', '€60.00'],
            'Beta' => ['2:30', '$250.00', '$105.00', '$145.00'],
            'Bravo' => ['2:30', '$250.00', '$105.00', '$145.00'],
        ], $this->table($client));
        // two currencies can not be added up: the total has no currency sign
        self::assertSame(['7:06', '590.00', '250.00', '340.00'], $this->total($client));
        self::assertStringContainsString('7 time entries', $content);
        self::assertStringContainsString('different currencies', $content);

        $header = $client->getCrawler()->filter('table.report-builder-table thead th');
        self::assertSame('Customer › Project', trim((string) preg_replace('/\s+/', ' ', $header->eq(0)->text())));
        self::assertCount(5, $header);

        // the color of the customer
        self::assertCount(1, $client->getCrawler()->filter('tr.rb-level-0 span.rb-dot[style*="#ff0000"]'));
        self::assertCount(2, $client->getCrawler()->filter('tr.rb-level-0'));
        self::assertCount(3, $client->getCrawler()->filter('tr.rb-level-1'));

        // no notices for a report that is complete
        self::assertCount(0, $client->getCrawler()->filter('.alert-info, .alert-warning'));
        self::assertCount(1, $client->getCrawler()->filter('a[href$="/reporting/builder/' . $id . '/edit"]'));
        self::assertCount(1, $client->getCrawler()->filter('canvas#report-builder-chart'));
    }

    public function testViewWithEntries(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'Entries', ['groups' => ['customer'], 'showEntries' => true, 'customers' => [$this->data->beta->getId()]]);

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id);
        $content = $this->content($client);

        self::assertCount(2, $client->getCrawler()->filter('tr.rb-entry'));
        foreach (['Workshop', 'Hotfix', 'Bravo', 'Meeting', 'Development', 'Anna Smith', 'tony_teamlead', '15:00', '17:00', '08:30', '09:00'] as $text) {
            self::assertStringContainsString($text, $content);
        }
        self::assertSame(['2:30'], $this->total($client));
    }

    public function testViewEntriesWithoutGrouping(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'Entries', ['groups' => [], 'showEntries' => true, 'showDescriptions' => false]);

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id);

        self::assertCount(7, $client->getCrawler()->filter('tr.rb-entry'));
        self::assertCount(0, $client->getCrawler()->filter('tr.rb-level-0'));
        self::assertStringNotContainsString('Workshop', $this->content($client));
        self::assertSame(['7:06'], $this->total($client));
        // there is no level a chart could show
        self::assertCount(0, $client->getCrawler()->filter('canvas'));
    }

    public function testViewEscapesNamesAndDescriptions(): void
    {
        $client = $this->login();
        $evil = '<script>alert(1)</script>';
        $customer = $this->data->customer($evil, 'EUR', null);
        $project = $this->data->project('<img src=x onerror=alert(2)>', $customer);
        $this->data->entry($this->data->susan, $project, $this->data->development, '2026-01-10 09:00', 30, 0, 0, true, false, [], '<b onmouseover=alert(3)>bold</b>');
        $this->data->flush();
        $id = $this->report($this->data->susan, $evil, ['showEntries' => true, 'chart' => 'bar'], description: $evil);

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id);
        $content = $this->content($client);

        self::assertStringNotContainsString($evil, $content);
        self::assertStringNotContainsString('<img src=x', $content);
        self::assertStringNotContainsString('<b onmouseover', $content);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $content);
        // the chart gets its labels from an escaped attribute, never as part of a script
        $chart = json_decode((string) $client->getCrawler()->filter('canvas#report-builder-chart')->attr('data-chart'), true);
        self::assertContains($evil, $chart['labels']);
        self::assertSame(0, preg_match('#<script[^>]*>[^<]*alert\(1\)#', $content));

        $this->assertAccessIsGranted($client, '/reporting/builder');
        self::assertStringNotContainsString($evil, $this->content($client));
    }

    public function testEmptyReport(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'Empty', ['begin' => '2025-06-01', 'end' => '2025-06-30']);

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id);

        self::assertStringContainsString('No time entries found for this period.', $this->content($client));
        self::assertCount(0, $client->getCrawler()->filter('table.report-builder-table'));
        self::assertCount(0, $client->getCrawler()->filter('canvas'));
    }

    public function testChartCanBeSwitchedOff(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'No chart', ['chart' => 'none']);

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id);

        self::assertCount(0, $client->getCrawler()->filter('canvas'));
        self::assertStringNotContainsString('new Chart(', $this->content($client));
        self::assertSame('7:06', $this->total($client)[0]);
    }

    public function testChartData(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'Pie', ['chart' => 'pie', 'groups' => ['customer']]);

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id);
        $content = $this->content($client);

        self::assertStringContainsString('new Chart(', $content);
        self::assertSame([
            'type' => 'pie',
            'labels' => ['Acme', 'Beta'],
            'hours' => [4.6, 2.5],
            'colors' => ['#ff0000', null],
            'groupType' => 'customer',
            'yes' => 'Yes',
            'no' => 'No',
            'title' => 'Hours',
        ], json_decode((string) $client->getCrawler()->filter('canvas#report-builder-chart')->attr('data-chart'), true));
    }

    public function testViewAsUserShowsOwnTimeWithoutMoney(): void
    {
        $client = $this->login(User::ROLE_USER);
        $id = $this->report($this->data->tony, 'For all', ['groups' => ['user'], 'showRevenue' => true, 'showCost' => true], SavedReport::VISIBILITY_ALL);

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id);
        $content = $this->content($client);

        self::assertSame(['John Doe' => ['2:50']], $this->table($client));
        self::assertSame(['2:50'], $this->total($client));
        self::assertStringContainsString('hidden for you', $content);
        self::assertStringNotContainsString('250.00', $content);
        self::assertStringNotContainsString('€', $content);
        // a report of somebody else can be opened, but not changed
        self::assertCount(0, $client->getCrawler()->filter('a[href$="/reporting/builder/' . $id . '/edit"]'));
    }

    public function testViewAsTeamleadShowsTheTeam(): void
    {
        $client = $this->login(User::ROLE_TEAMLEAD);
        $id = $this->report($this->data->tony, 'Team', ['groups' => ['user'], 'showRevenue' => true]);

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id);

        self::assertSame(['John Doe' => ['2:50', '€250.00'], 'tony_teamlead' => ['2:45', '290.00']], $this->table($client));
        self::assertCount(0, $client->getCrawler()->filter('.alert-info'));
    }

    public function testViewAsAdminShowsEverybody(): void
    {
        $client = $this->login(User::ROLE_ADMIN);
        $id = $this->report($this->data->anna, 'All', ['groups' => ['user']]);

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id);

        self::assertSame(['Anna Smith' => ['1:31'], 'John Doe' => ['2:50'], 'tony_teamlead' => ['2:45']], $this->table($client));
    }

    public function testNoticeIfUsersOfTheReportAreNotVisible(): void
    {
        $client = $this->login(User::ROLE_TEAMLEAD);
        $id = $this->report($this->data->tony, 'Anna and me', ['groups' => ['user'], 'users' => [$this->data->anna->getId(), $this->data->tony->getId()]]);

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id);

        self::assertSame(['tony_teamlead' => ['2:45']], $this->table($client));
        self::assertStringContainsString('You only see a part of this report', $this->content($client));
    }

    public function testNoticeIfTagsAreCountedTwice(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'Tags', ['groups' => ['tag']]);

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id);

        self::assertSame(['internal' => ['1:45'], 'urgent' => ['3:31'], '– no tag –' => ['2:50']], $this->table($client));
        self::assertSame(['7:06'], $this->total($client));
        self::assertStringContainsString('counted under each of their tags', $this->content($client));
    }

    public function testSortedByDurationDescending(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'Top users', ['groups' => ['user', 'project'], 'sortBy' => 'duration', 'sortOrder' => 'desc', 'chart' => 'bar']);

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id);

        // users and, below them, their projects: the most hours first
        self::assertSame(
            ['John Doe' => ['2:50'], 'Alpha' => ['0:45'], 'Apollo' => ['1:01'], 'tony_teamlead' => ['2:45'], 'Bravo' => ['0:30'], 'Anna Smith' => ['1:31']],
            array_map(static fn (array $cells) => $cells, $this->table($client))
        );
        self::assertSame(
            ['John Doe', 'Alpha', 'Apollo', 'tony_teamlead', 'Bravo', 'Alpha', 'Anna Smith', 'Apollo', 'Bravo'],
            $client->getCrawler()->filter('table.report-builder-table tbody td.rb-label')->each(static fn ($cell) => trim($cell->text()))
        );
        // the chart and the exports use the same order
        $chart = json_decode((string) $client->getCrawler()->filter('canvas#report-builder-chart')->attr('data-chart'), true);
        self::assertSame(['John Doe', 'tony_teamlead', 'Anna Smith'], $chart['labels']);

        $this->request($client, '/reporting/builder/' . $id . '/export/csv');
        self::assertSame(['John Doe', 'John Doe', 'tony_teamlead', 'tony_teamlead', 'Anna Smith', 'Anna Smith'], array_column(\array_slice($this->csv($client), 1), 0));

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id . '/edit');
        $values = $client->getCrawler()->filter(self::FORM)->form()->getValues();
        self::assertSame('duration', $values['saved_report_form[settingsModel][sortBy]']);
        self::assertSame('desc', $values['saved_report_form[settingsModel][sortOrder]']);
    }

    public function testYesNoGroupsAreTranslated(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'Billable', ['groups' => ['billable', 'exported']]);

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id);

        self::assertSame(['Billable: Yes', 'Exported: Yes', 'Exported: No', 'Billable: No'], array_keys($this->table($client)));
    }

    public function testRoundingIsMentioned(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'Rounded', ['rounding' => 15]);

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id);

        self::assertSame(['7:30'], $this->total($client));
        self::assertStringContainsString('15', $client->getCrawler()->filter('.card-footer')->text());
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: ?string, 3: bool}> visibility, role of the viewer, team of the report, allowed
     */
    public static function getShares(): iterable
    {
        yield 'private: user' => ['private', User::ROLE_USER, null, false];
        yield 'private: admin' => ['private', User::ROLE_ADMIN, null, false];
        yield 'private: super admin' => ['private', User::ROLE_SUPER_ADMIN, null, true];
        yield 'all: user' => ['all', User::ROLE_USER, null, true];
        yield 'all: admin' => ['all', User::ROLE_ADMIN, null, true];
        yield 'own team: user' => ['teams', User::ROLE_USER, 'blue', true];
        yield 'other team: user' => ['teams', User::ROLE_USER, 'other', false];
        yield 'other team: admin' => ['teams', User::ROLE_ADMIN, 'blue', false];
        yield 'other team: super admin' => ['teams', User::ROLE_SUPER_ADMIN, 'other', true];
        yield 'teams without team: user' => ['teams', User::ROLE_USER, null, false];
    }

    #[DataProvider('getShares')]
    public function testSharedReports(string $visibility, string $role, ?string $team, bool $allowed): void
    {
        $client = $this->login($role);
        $other = new Team('Other team');
        $other->addTeamlead($this->data->tony);
        $this->getEntityManager()->persist($other);
        $id = $this->report($this->data->tony, 'Shared', [], $visibility, match ($team) {
            'blue' => $this->data->blue,
            'other' => $other,
            default => null,
        });

        foreach (['', '/export/csv', '/export/xlsx', '/export/pdf'] as $page) {
            $this->request($client, '/reporting/builder/' . $id . $page);
            if ($allowed) {
                $this->assertSuccessResponse($client, $page);
            } else {
                $this->assertAccessDenied($client);
            }
        }
    }

    public function testGermanInterface(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'Bericht', ['groups' => ['month', 'billable'], 'showRevenue' => true]);

        $this->requestPure($client, '/de/reporting/builder/' . $id);
        $this->assertSuccessResponse($client);
        $rows = array_keys($this->table($client));

        self::assertSame('Januar 2026', $rows[0]);
        self::assertSame('Abrechenbar: Ja', $rows[1]);
        self::assertStringNotContainsString('report_builder.', $this->content($client), 'Every text is translated');

        $this->requestPure($client, '/de/reporting/builder');
        $this->assertSuccessResponse($client);
        self::assertStringNotContainsString('report_builder.', $this->content($client));
        self::assertStringNotContainsString('Custom reports', $this->content($client));

        $this->requestPure($client, '/de/reporting/builder/' . $id . '/edit');
        $this->assertSuccessResponse($client);
        self::assertStringNotContainsString('report_builder.', $this->content($client));
    }

    public function testNoUntranslatedTextInEnglish(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'Report', ['groups' => ['tag', 'billable'], 'showEntries' => true, 'showRevenue' => true, 'rounding' => 15]);

        foreach (['', '/' . $id, '/' . $id . '/edit', '/create'] as $page) {
            $this->assertAccessIsGranted($client, '/reporting/builder' . $page);
            self::assertStringNotContainsString('report_builder.', $this->content($client), $page);
        }
    }

    // ------------------------------------------------------------------ another period and stepping

    public function testAnotherPeriod(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan);

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id, 'GET', ['range' => 'custom', 'begin' => '2026-01-05', 'end' => '2026-01-05']);
        self::assertSame(['1:50'], $this->total($client));

        $crawler = $client->getCrawler();
        self::assertSame('custom', $crawler->filter('#rb-range option[selected]')->attr('value'));
        self::assertSame('2026-01-05', $crawler->filter('#rb-begin')->attr('value'));
        self::assertSame('2026-01-05', $crawler->filter('#rb-end')->attr('value'));

        // the exports are for the period that is shown
        foreach (['csv', 'xlsx', 'pdf'] as $format) {
            $href = (string) $crawler->filter('a[href*="/export/' . $format . '"]')->attr('href');
            self::assertStringContainsString('range=custom', $href);
            self::assertStringContainsString('begin=2026-01-05', $href);
            self::assertStringContainsString('end=2026-01-05', $href);
        }

        // the saved report did not change
        self::assertSame('2026-01-01', $this->find($id)?->getSettings()['begin']);
    }

    public function testAnotherRelativePeriod(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan);

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id, 'GET', ['range' => 'today']);
        $crawler = $client->getCrawler();

        self::assertSame('today', $crawler->filter('#rb-range option[selected]')->attr('value'));
        // one day: begin and end are the same date
        $dates = explode(' – ', trim($crawler->filter('#rb-current')->text()));
        self::assertCount(2, $dates);
        self::assertSame($dates[0], $dates[1]);
        self::assertNotSame('1/1/2026', $dates[0]);

        $export = (string) $crawler->filter('a[href*="/export/csv"]')->attr('href');
        self::assertStringContainsString('range=today', $export);
        self::assertStringNotContainsString('begin=', $export);
        self::assertStringContainsString('range=today', (string) $crawler->filter('#rb-previous')->attr('href'));
        self::assertStringContainsString('offset=-1', (string) $crawler->filter('#rb-previous')->attr('href'));

        // dates that are sent along with a relative period are ignored
        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id, 'GET', ['range' => 'today', 'begin' => '2026-01-01', 'end' => '2026-02-28']);
        self::assertStringContainsString('No time entries found', $this->content($client));
    }

    public function testPeriodSelectionOffersEveryPeriod(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'Report', ['dateRange' => 'last_quarter']);

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id);
        $options = $client->getCrawler()->filter('#rb-range option');

        self::assertCount(13, $options);
        self::assertSame('last_quarter', $client->getCrawler()->filter('#rb-range option[selected]')->attr('value'));
    }

    /**
     * @return iterable<string, array{0: array<string, string>}>
     */
    public static function getIgnoredPeriods(): iterable
    {
        yield 'unknown period' => [['range' => 'all_time']];
        yield 'own period without dates' => [['range' => 'custom']];
        yield 'own period without end' => [['range' => 'custom', 'begin' => '2026-01-05']];
        yield 'date that does not exist' => [['range' => 'custom', 'begin' => '2026-02-30', 'end' => '2026-03-01']];
        yield 'date in another format' => [['range' => 'custom', 'begin' => '05.01.2026', 'end' => '06.01.2026']];
        yield 'no date at all' => [['range' => 'custom', 'begin' => "2026-01-05' OR 1=1", 'end' => '2026-01-05']];
        yield 'dates without period' => [['begin' => '2026-01-05', 'end' => '2026-01-05']];
        yield 'step is no number' => [['offset' => 'abc']];
        yield 'step is no whole number' => [['offset' => '1.5']];
        yield 'step is too long' => [['offset' => '12345']];
        yield 'step with sign' => [['offset' => '+1']];
        yield 'empty step' => [['offset' => '']];
    }

    /**
     * @param array<string, string> $query
     */
    #[DataProvider('getIgnoredPeriods')]
    public function testInvalidPeriodsAreIgnored(array $query): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan);

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id, 'GET', $query);

        // the report is shown for its own period
        self::assertSame(['7:06'], $this->total($client));
        self::assertStringContainsString('disabled', (string) $client->getCrawler()->filter('#rb-current')->attr('class'));
    }

    public function testPeriodAsListIsRejected(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan);

        $this->requestPure($client, '/en/reporting/builder/' . $id . '?range[]=custom&offset[]=1&begin[]=2026-01-05');

        // Symfony rejects lists where a single value is expected
        self::assertSame(400, $client->getResponse()->getStatusCode());
    }

    public function testStepping(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'January', ['begin' => '2026-01-01', 'end' => '2026-01-31']);
        $url = '/en/reporting/builder/' . $id;

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id);
        $crawler = $client->getCrawler();
        self::assertSame(['5:35'], $this->total($client));
        self::assertSame($url . '?offset=-1', $crawler->filter('#rb-previous')->attr('href'));
        self::assertSame($url . '?offset=1', $crawler->filter('#rb-next')->attr('href'));
        self::assertSame($url, $crawler->filter('#rb-current')->attr('href'));
        self::assertStringContainsString('disabled', (string) $crawler->filter('#rb-current')->attr('class'));
        self::assertSame('1/1/2026 – 1/31/2026', trim($crawler->filter('#rb-current')->text()));
        self::assertStringNotContainsString('offset', (string) $crawler->filter('a[href*="/export/csv"]')->attr('href'));

        // one month forward
        $crawler = $client->click($crawler->filter('#rb-next')->link());
        $this->assertSuccessResponse($client);
        self::assertSame(['1:31'], $this->total($client));
        self::assertSame('2/1/2026 – 2/28/2026', trim($crawler->filter('#rb-current')->text()));
        self::assertSame($url . '?offset=0', $crawler->filter('#rb-previous')->attr('href'));
        self::assertSame($url . '?offset=2', $crawler->filter('#rb-next')->attr('href'));
        self::assertStringNotContainsString('disabled', (string) $crawler->filter('#rb-current')->attr('class'));
        self::assertStringContainsString('offset=1', (string) $crawler->filter('a[href*="/export/csv"]')->attr('href'));
        self::assertStringContainsString('offset=1', (string) $crawler->filter('a[href*="/export/pdf"]')->attr('href'));

        // and two months back
        $crawler = $client->click($crawler->filter('#rb-previous')->link());
        $crawler = $client->click($crawler->filter('#rb-previous')->link());
        $this->assertSuccessResponse($client);
        self::assertSame('12/1/2025 – 12/31/2025', trim($crawler->filter('#rb-current')->text()));
        self::assertStringContainsString('No time entries found', $this->content($client));

        // back to the period of the report
        $client->click($crawler->filter('#rb-current')->link());
        self::assertSame(['5:35'], $this->total($client));
    }

    public function testSteppingKeepsASelectedPeriod(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan);

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id, 'GET', ['range' => 'custom', 'begin' => '2026-01-05', 'end' => '2026-01-06', 'offset' => '-1']);
        $crawler = $client->getCrawler();

        // two days, so every step is two days
        self::assertSame('1/3/2026 – 1/4/2026', trim($crawler->filter('#rb-current')->text()));
        $previous = (string) $crawler->filter('#rb-previous')->attr('href');
        self::assertStringContainsString('range=custom', $previous);
        self::assertStringContainsString('begin=2026-01-05', $previous);
        self::assertStringContainsString('end=2026-01-06', $previous);
        self::assertStringContainsString('offset=-2', $previous);
        self::assertStringNotContainsString('offset', (string) $crawler->filter('#rb-current')->attr('href'));

        $client->click($crawler->filter('#rb-next')->link());
        self::assertSame(['2:50'], $this->total($client));
    }

    public function testStepsAreLimited(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'January', ['begin' => '2026-01-01', 'end' => '2026-01-31']);

        // 1200 months are 100 years
        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id, 'GET', ['offset' => '-9999']);
        self::assertSame('1/1/1926 – 1/31/1926', trim($client->getCrawler()->filter('#rb-current')->text()));

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id, 'GET', ['offset' => '9999']);
        self::assertSame('1/1/2126 – 1/31/2126', trim($client->getCrawler()->filter('#rb-current')->text()));
    }

    // ------------------------------------------------------------------ export

    public function testExportCsv(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'Customers / Projects: 2026!', ['showRevenue' => true]);

        $this->request($client, '/reporting/builder/' . $id . '/export/csv');
        $this->assertSuccessResponse($client);
        $response = $client->getResponse();

        self::assertStringStartsWith('text/csv', (string) $response->headers->get('Content-Type'));
        // special characters are removed from the file name
        self::assertSame('attachment; filename=Customers-Projects-2026_2026-01-01_2026-02-28.csv', $response->headers->get('Content-Disposition'));
        self::assertSame([
            ['Customer', 'Project', 'Entries', 'Hours', 'Revenue', 'Currency'],
            ['Acme', 'Alpha', '3', '2.58', '240.00', 'EUR'],
            ['Acme', 'Apollo', '2', '2.02', '100.00', 'EUR'],
            ['Beta', 'Bravo', '2', '2.50', '250.00', 'USD'],
        ], $this->csv($client));
    }

    public function testExportCsvWithEntries(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'Entries', ['groups' => ['user'], 'showEntries' => true, 'users' => [$this->data->tony->getId()]]);

        $this->request($client, '/reporting/builder/' . $id . '/export/csv');
        $this->assertSuccessResponse($client);

        self::assertSame([
            ['User', 'Date', 'From', 'To', 'Customer', 'Project', 'Activity', 'Tags', 'Description', 'Hours'],
            ['tony_teamlead', '2026-01-12', '13:00', '13:45', 'Acme', 'Alpha', 'Development', 'internal', 'Review', '0.75'],
            ['tony_teamlead', '2026-01-20', '15:00', '17:00', 'Beta', 'Bravo', 'Meeting', '', 'Workshop', '2.00'],
        ], $this->csv($client));
    }

    public function testExportCsvInGerman(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'Bericht', ['groups' => ['billable']]);

        $this->requestPure($client, '/de/reporting/builder/' . $id . '/export/csv');
        $this->assertSuccessResponse($client);

        self::assertSame([
            ['Abrechenbar', 'Einträge', 'Stunden'],
            ['Ja', '5', '5,75'],
            ['Nein', '2', '1,35'],
        ], $this->csv($client));
    }

    public function testExportXlsx(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'Overview', ['showRevenue' => true, 'showCost' => true, 'showProfit' => true]);

        $this->request($client, '/reporting/builder/' . $id . '/export/xlsx');
        $this->assertSuccessResponse($client);
        $this->assertExcelExportResponse($client, 'Overview_2026-01-01_2026-02-28');

        $file = (string) tempnam(sys_get_temp_dir(), 'report-builder-test');
        try {
            file_put_contents($file, $client->getInternalResponse()->getContent());
            $sheet = IOFactory::load($file, 0, ['Xlsx'])->getActiveSheet();
        } finally {
            unlink($file);
        }

        self::assertSame('Overview', $sheet->getTitle());
        self::assertSame([
            ['Customer', 'Project', 'Entries', 'Hours', 'Revenue', 'Costs', 'Profit', 'Currency'],
            ['Acme', 'Alpha', 3, 2.58, 240.0, 105.0, 135.0, 'EUR'],
            ['Acme', 'Apollo', 2, 2.02, 100.0, 40.0, 60.0, 'EUR'],
            ['Beta', 'Bravo', 2, 2.5, 250.0, 105.0, 145.0, 'USD'],
        ], $sheet->toArray(null, false, false));
    }

    public function testExportPdf(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'Overview', ['groups' => ['tag', 'billable'], 'showEntries' => true, 'showRevenue' => true, 'rounding' => 15], description: 'With everything');

        $this->request($client, '/reporting/builder/' . $id . '/export/pdf');
        $this->assertSuccessResponse($client);
        $response = $client->getResponse();

        self::assertSame('application/pdf', $response->headers->get('Content-Type'));
        self::assertSame('attachment; filename=Overview_2026-01-01_2026-02-28.pdf', $response->headers->get('Content-Disposition'));
        self::assertStringStartsWith('%PDF-', (string) $response->getContent());
        self::assertGreaterThan(5000, \strlen((string) $response->getContent()));
    }

    public function testExportOfEmptyReport(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'Empty', ['begin' => '2025-06-01', 'end' => '2025-06-30']);

        $this->request($client, '/reporting/builder/' . $id . '/export/csv');
        $this->assertSuccessResponse($client);
        self::assertSame([['Customer', 'Project', 'Entries', 'Hours']], $this->csv($client));

        $this->request($client, '/reporting/builder/' . $id . '/export/xlsx');
        $this->assertSuccessResponse($client);

        $this->request($client, '/reporting/builder/' . $id . '/export/pdf');
        $this->assertSuccessResponse($client);
        self::assertStringStartsWith('%PDF-', (string) $client->getResponse()->getContent());
    }

    public function testExportForAnotherPeriod(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'January', ['begin' => '2026-01-01', 'end' => '2026-01-31', 'groups' => ['customer']]);

        $this->request($client, '/reporting/builder/' . $id . '/export/csv', 'GET', ['offset' => '1']);
        $this->assertSuccessResponse($client);
        self::assertStringContainsString('January_2026-02-01_2026-02-28.csv', (string) $client->getResponse()->headers->get('Content-Disposition'));
        self::assertSame([['Customer', 'Entries', 'Hours'], ['Acme', '1', '1.02'], ['Beta', '1', '0.50']], $this->csv($client));

        $this->request($client, '/reporting/builder/' . $id . '/export/csv', 'GET', ['range' => 'custom', 'begin' => '2026-01-20', 'end' => '2026-01-20']);
        self::assertStringContainsString('January_2026-01-20_2026-01-20.csv', (string) $client->getResponse()->headers->get('Content-Disposition'));
        self::assertSame([['Customer', 'Entries', 'Hours'], ['Beta', '1', '2.00']], $this->csv($client));
    }

    public function testExportNameWithoutUsableCharacters(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, '../../日本語 ?!');

        $this->request($client, '/reporting/builder/' . $id . '/export/csv');
        $this->assertSuccessResponse($client);

        self::assertSame('attachment; filename=report_2026-01-01_2026-02-28.csv', $client->getResponse()->headers->get('Content-Disposition'));
    }

    public function testExportAsUserHasNoMoneyAndOnlyOwnTime(): void
    {
        $client = $this->login(User::ROLE_USER);
        $id = $this->report($this->data->tony, 'For all', ['groups' => ['user'], 'showRevenue' => true, 'showCost' => true, 'showProfit' => true], SavedReport::VISIBILITY_ALL);

        $this->request($client, '/reporting/builder/' . $id . '/export/csv');
        $this->assertSuccessResponse($client);
        self::assertSame([['User', 'Entries', 'Hours'], ['John Doe', '3', '2.83']], $this->csv($client));

        $this->request($client, '/reporting/builder/' . $id . '/export/xlsx');
        $this->assertSuccessResponse($client);
        $content = $this->getExcelExportContent($client);
        self::assertStringContainsString('John Doe', $content);
        self::assertStringNotContainsString('tony_teamlead', $content);
        self::assertStringNotContainsString('250', $content);
    }

    // ------------------------------------------------------------------ duplicate

    public function testDuplicateOwnReport(): void
    {
        $client = $this->login(User::ROLE_USER);
        $id = $this->report($this->data->john, 'Original', ['groups' => ['day'], 'rounding' => 15], SavedReport::VISIBILITY_TEAMS, $this->data->blue, 'Some text');

        $this->assertAccessIsGranted($client, '/reporting/builder');
        $client->submit($client->getCrawler()->filter('form[action$="/' . $id . '/duplicate"]')->form());

        $copy = $this->findByName('Original (2)');
        self::assertNotNull($copy);
        $this->assertIsRedirect($client, '/reporting/builder/' . $copy->getId() . '/edit');
        self::assertNotSame($id, $copy->getId());
        self::assertSame('Some text', $copy->getDescription());
        self::assertSame($this->find($id)?->getSettings(), $this->findByName('Original (2)')?->getSettings());
        // a copy is always private
        $copy = $this->findByName('Original (2)');
        self::assertSame('private', $copy?->getVisibility());
        self::assertCount(0, $copy->getTeams());
        self::assertSame(2, $this->reportCount());

        $client->followRedirect();
        $this->assertSuccessResponse($client);
    }

    public function testDuplicateSharedReportOfSomebodyElse(): void
    {
        $client = $this->login(User::ROLE_USER);
        $id = $this->report($this->data->tony, 'Shared', visibility: SavedReport::VISIBILITY_ALL);

        $this->assertAccessIsGranted($client, '/reporting/builder');
        $client->submit($client->getCrawler()->filter('form[action$="/' . $id . '/duplicate"]')->form());

        $copy = $this->findByName('Shared (2)');
        self::assertNotNull($copy);
        // the copy belongs to the user who made it, the original is untouched
        self::assertSame($this->data->john->getId(), $copy->getOwner()?->getId());
        self::assertSame('private', $copy->getVisibility());
        self::assertSame($this->data->tony->getId(), $this->find($id)?->getOwner()?->getId());

        // and the copy can be edited
        $this->assertAccessIsGranted($client, '/reporting/builder/' . $copy->getId() . '/edit');
    }

    public function testDuplicateKeepsTheNameWithinItsLimit(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, str_repeat('ä', 100));

        $this->assertAccessIsGranted($client, '/reporting/builder');
        $client->submit($client->getCrawler()->filter('form[action$="/' . $id . '/duplicate"]')->form());

        self::assertTrue($client->getResponse()->isRedirect());
        self::assertSame(2, $this->reportCount());
        foreach ($this->getEntityManager()->getRepository(SavedReport::class)->findAll() as $report) {
            self::assertSame(100, mb_strlen((string) $report->getName()));
        }
    }

    public function testDuplicateNeedsASecurityToken(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan);

        foreach ([['_token' => 'invalid'], []] as $parameters) {
            $this->request($client, '/reporting/builder/' . $id . '/duplicate', 'POST', $parameters);

            $this->assertIsRedirect($client, '/reporting/builder');
            self::assertSame(1, $this->reportCount());
        }
        $client->followRedirect();
        $this->assertHasFlashError($client);
    }

    public function testDuplicateIsNotPossibleForReportsThatAreNotVisible(): void
    {
        $client = $this->login(User::ROLE_USER);
        $id = $this->report($this->data->tony, 'Private');
        $token = $this->getCsrfToken($client, 'report_builder_action')->getValue();

        $this->request($client, '/reporting/builder/' . $id . '/duplicate', 'POST', ['_token' => $token]);

        $this->assertAccessDenied($client);
        self::assertSame(1, $this->reportCount());
    }

    public function testDuplicateIsNotPossibleWithoutPermissionToCreate(): void
    {
        $client = $this->login(User::ROLE_USER);
        $id = $this->report($this->data->john, 'Mine');
        $this->revoke('ROLE_USER', 'create_custom_report');

        $this->request($client, '/reporting/builder/' . $id . '/duplicate', 'POST', ['_token' => 'x']);

        $this->assertAccessDenied($client);
        self::assertSame(1, $this->reportCount());
    }

    // ------------------------------------------------------------------ delete

    public function testDelete(): void
    {
        $client = $this->login(User::ROLE_USER);
        $id = $this->report($this->data->john, 'Mine', visibility: SavedReport::VISIBILITY_TEAMS, team: $this->data->blue);
        $other = $this->report($this->data->john, 'Another one');

        $this->assertAccessIsGranted($client, '/reporting/builder');
        $client->submit($client->getCrawler()->filter('form[action$="/' . $id . '/delete"]')->form());

        $this->assertIsRedirect($client, '/reporting/builder');
        self::assertNull($this->find($id));
        self::assertNotNull($this->find($other));
        $client->followRedirect();
        $this->assertHasFlashDeleteSuccess($client);

        // the team and the time entries are still there
        self::assertNotNull($this->getEntityManager()->getRepository(Team::class)->findOneBy(['name' => 'Blue']));
        self::assertSame(8, (int) $this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM kimai2_timesheet'));
    }

    public function testDeleteNeedsASecurityToken(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan);

        foreach ([['_token' => 'invalid'], [], ['_token' => '']] as $parameters) {
            $this->request($client, '/reporting/builder/' . $id . '/delete', 'POST', $parameters);

            $this->assertIsRedirect($client, '/reporting/builder');
            self::assertNotNull($this->find($id));
        }
        $client->followRedirect();
        $this->assertHasFlashError($client);
    }

    public function testReportsOfOthersCanNotBeDeleted(): void
    {
        $client = $this->login(User::ROLE_TEAMLEAD);
        $private = $this->report($this->data->john, 'Private');
        $shared = $this->report($this->data->john, 'Shared', visibility: SavedReport::VISIBILITY_ALL);
        $token = $this->getCsrfToken($client, 'report_builder_action')->getValue();

        foreach ([$private, $shared] as $id) {
            $this->request($client, '/reporting/builder/' . $id . '/delete', 'POST', ['_token' => $token]);

            $this->assertAccessDenied($client);
            self::assertNotNull($this->find($id));
        }
    }

    public function testSuperAdminDeletesReportsOfOthers(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->john, 'Private report of john');

        $this->assertAccessIsGranted($client, '/reporting/builder');
        $client->submit($client->getCrawler()->filter('form[action$="/' . $id . '/delete"]')->form());

        $this->assertIsRedirect($client, '/reporting/builder');
        self::assertNull($this->find($id));
    }

    public function testOwnReportCanNotBeDeletedWithoutPermissionToCreate(): void
    {
        $client = $this->login(User::ROLE_USER);
        $id = $this->report($this->data->john, 'Mine');
        $this->revoke('ROLE_USER', 'create_custom_report');

        $this->request($client, '/reporting/builder/' . $id . '/delete', 'POST', ['_token' => 'x']);

        $this->assertAccessDenied($client);
        self::assertNotNull($this->find($id));
    }

    // ------------------------------------------------------------------ reports whose data changed

    public function testReportStillWorksAfterItsFiltersWereDeleted(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'Old', [
            'customers' => [99991],
            'projects' => [99992],
            'activities' => [99993],
            'users' => [99994],
            'teams' => [99995],
            'tags' => [99996],
        ]);

        // filters that do not exist any more are dropped
        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id);
        self::assertSame(['7:06'], $this->total($client));

        $this->assertAccessIsGranted($client, '/reporting/builder/' . $id . '/edit');
        $this->assertAccessIsGranted($client, '/reporting/builder');
    }

    public function testReportWithBrokenSettingsStillOpens(): void
    {
        $client = $this->login();
        $id = $this->report($this->data->susan, 'Broken');
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE kimai2_report_builder_reports SET settings = ? WHERE id = ?',
            ['{"dateRange": 5, "groups": "x", "rounding": "abc", "customers": "all", "begin": [], "chart": null, "unknown": true}', $id]
        );

        foreach (['', '/' . $id, '/' . $id . '/edit', '/' . $id . '/export/csv'] as $page) {
            $this->request($client, '/reporting/builder' . $page);
            $this->assertSuccessResponse($client, $page);
        }
    }
}
