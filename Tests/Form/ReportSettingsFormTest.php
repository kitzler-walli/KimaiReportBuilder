<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Tests\Form;

use App\Tests\KernelTestTrait;
use KimaiPlugin\ReportBuilderBundle\Entity\SavedReport;
use KimaiPlugin\ReportBuilderBundle\Form\ReportSettingsForm;
use KimaiPlugin\ReportBuilderBundle\Form\SavedReportForm;
use KimaiPlugin\ReportBuilderBundle\Model\ReportSettings;
use KimaiPlugin\ReportBuilderBundle\Tests\Scenario;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

#[CoversClass(ReportSettingsForm::class)]
#[CoversClass(SavedReportForm::class)]
class ReportSettingsFormTest extends KernelTestCase
{
    use KernelTestTrait;

    private Scenario $data;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $this->data = Scenario::create($this->getEntityManager());
        // the selections of customers, projects, ... depend on the user who is logged in
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($this->data->susan, 'secured_area', $this->data->susan->getRoles())
        );
    }

    /**
     * @return FormInterface<ReportSettings>
     */
    private function form(?ReportSettings $settings = null): FormInterface
    {
        return self::getContainer()->get('form.factory')->create(ReportSettingsForm::class, $settings ?? new ReportSettings(), ['csrf_protection' => false]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function submit(array $data, ?ReportSettings $settings = null): ReportSettings
    {
        $settings ??= new ReportSettings();
        $form = $this->form($settings);
        $form->submit($data);

        self::assertTrue($form->isSynchronized());
        self::assertTrue($form->isValid(), (string) $form->getErrors(true, true));

        return $settings;
    }

    /**
     * @return string[]
     */
    private function choices(FormInterface $form, string $field): array
    {
        $choices = [];
        foreach ($form->get($field)->createView()->vars['choices'] as $choice) {
            $choices[] = (string) $choice->value;
        }

        return $choices;
    }

    public function testFields(): void
    {
        $form = $this->form();

        self::assertSame([
            'dateRange', 'begin', 'end', 'customers', 'projects', 'activities', 'users', 'teams', 'tags', 'billable', 'exported',
            ReportSettingsForm::customFieldName('extra_charge'), ReportSettingsForm::customFieldName('ticket'),
            'group1', 'group2', 'group3', 'group4', 'sortBy', 'sortOrder',
            'showEntries', 'showDescriptions', 'showRevenue', 'showCost', 'showProfit', 'rounding', 'chart',
        ], array_keys($form->all()));
    }

    public function testChoices(): void
    {
        $form = $this->form();

        self::assertSame(ReportSettings::RANGES, $this->choices($form, 'dateRange'));
        foreach (['group1', 'group2', 'group3', 'group4'] as $field) {
            self::assertSame(ReportSettings::GROUPS, $this->choices($form, $field));
            self::assertFalse($form->get($field)->isRequired());
        }
        self::assertSame(['all', 'yes', 'no'], $this->choices($form, 'billable'));
        self::assertSame(['all', 'yes', 'no'], $this->choices($form, 'exported'));
        self::assertSame(array_map('strval', ReportSettings::ROUNDINGS), $this->choices($form, 'rounding'));
        self::assertSame(['bar', 'pie', 'none'], $this->choices($form, 'chart'));
        self::assertSame(['name', 'duration', 'revenue'], $this->choices($form, 'sortBy'));
        self::assertSame(['asc', 'desc'], $this->choices($form, 'sortOrder'));

        // tags are offered by name
        $tags = [];
        foreach ($form->get('tags')->createView()->vars['choices'] as $choice) {
            $tags[] = $choice->label;
        }
        self::assertSame(['internal', 'urgent'], $tags);
    }

    public function testCustomFieldFilters(): void
    {
        $extra = ReportSettingsForm::customFieldName('extra_charge');
        $ticket = ReportSettingsForm::customFieldName('ticket');
        self::assertMatchesRegularExpression('/^cf_[a-f0-9]{12}$/', $extra);
        self::assertNotSame($extra, $ticket);
        self::assertSame(ReportSettingsForm::customFieldName('Ünïcödé field / with "everything"'), ReportSettingsForm::customFieldName('Ünïcödé field / with "everything"'));

        // one field per visible custom field, labelled like the custom field
        $form = $this->form();
        self::assertSame('Extra charge', $form->get($extra)->getConfig()->getOption('label'));
        self::assertSame(['all', 'yes', 'no'], $this->choices($form, $extra));
        self::assertSame('all', $form->get($extra)->getData());
        self::assertSame('Ticket', $form->get($ticket)->getConfig()->getOption('label'));
        self::assertNull($form->get($ticket)->getData());
        self::assertFalse($form->has(ReportSettingsForm::customFieldName('secret')));

        // the form shows the filters of the report
        $settings = new ReportSettings();
        $settings->customFields = ['extra_charge' => 'no', 'ticket' => 'ABC', 'deleted_field' => 'x'];
        $form = $this->form($settings);
        self::assertSame('no', $form->get($extra)->getData());
        self::assertSame('ABC', $form->get($ticket)->getData());

        $base = ['dateRange' => 'this_month', 'billable' => 'all', 'exported' => 'all', 'rounding' => '0', 'sortBy' => 'name', 'sortOrder' => 'asc', 'chart' => 'bar', 'group1' => 'customer'];

        $settings = $this->submit($base + [$extra => 'yes', $ticket => '  ABC-1 ']);
        self::assertSame(['extra_charge' => 'yes', 'ticket' => 'ABC-1'], $settings->customFields);

        // "all" and an empty text are no filter; a filter for a field that is gone is dropped when the report is saved
        $old = new ReportSettings();
        $old->customFields = ['extra_charge' => 'yes', 'deleted_field' => 'x'];
        $settings = $this->submit($base + [$extra => 'all', $ticket => ''], $old);
        self::assertSame([], $settings->customFields);

        $form = $this->form();
        $form->submit($base + [$extra => 'maybe']);
        self::assertFalse($form->isValid());
    }

    public function testFormShowsTheGroupsOfTheReport(): void
    {
        $settings = new ReportSettings();
        $settings->groups = ['user', 'month', 'tag'];

        $form = $this->form($settings);

        self::assertSame('user', $form->get('group1')->getData());
        self::assertSame('month', $form->get('group2')->getData());
        self::assertSame('tag', $form->get('group3')->getData());
        self::assertNull($form->get('group4')->getData());
    }

    public function testFormWithoutGroups(): void
    {
        $settings = new ReportSettings();
        $settings->groups = [];

        $form = $this->form($settings);

        foreach (['group1', 'group2', 'group3', 'group4'] as $field) {
            self::assertNull($form->get($field)->getData());
        }
    }

    public function testDatesAreTextFieldsForTheDatePicker(): void
    {
        $view = $this->form(new ReportSettings())->createView();

        foreach (['begin', 'end'] as $field) {
            // not "date": the browser drops every value in the format of the locale from a HTML5 date input
            self::assertSame('text', $view[$field]->vars['type'] ?? 'text');
            self::assertContains('date', $view[$field]->vars['block_prefixes']);
        }
    }

    public function testSubmit(): void
    {
        $settings = $this->submit([
            'dateRange' => 'custom',
            // in the format of the locale, as the date picker of Kimai writes it
            'begin' => '1/5/2026',
            'end' => '2/6/2026',
            'customers' => [$this->data->acme->getId(), $this->data->beta->getId()],
            'projects' => [$this->data->alpha->getId()],
            'activities' => [$this->data->meeting->getId()],
            'users' => [$this->data->john->getId()],
            'teams' => [$this->data->blue->getId()],
            'tags' => [$this->data->urgent->getId()],
            'billable' => 'yes',
            'exported' => 'no',
            'group1' => 'year',
            'group2' => 'month',
            'group3' => 'week',
            'group4' => 'day',
            'showEntries' => '1',
            'showRevenue' => '1',
            'showCost' => '1',
            'showProfit' => '1',
            'rounding' => '30',
            'sortBy' => 'duration',
            'sortOrder' => 'desc',
            'chart' => 'pie',
        ]);

        self::assertSame('custom', $settings->dateRange);
        self::assertSame('2026-01-05', $settings->begin?->format('Y-m-d'));
        self::assertSame('2026-02-06', $settings->end?->format('Y-m-d'));
        self::assertSame([$this->data->acme, $this->data->beta], array_values($settings->customers));
        self::assertSame([$this->data->alpha], array_values($settings->projects));
        self::assertSame([$this->data->meeting], array_values($settings->activities));
        self::assertSame([$this->data->john], array_values($settings->users));
        self::assertSame([$this->data->blue], array_values($settings->teams));
        self::assertSame([$this->data->urgent], array_values($settings->tags));
        self::assertSame('yes', $settings->billable);
        self::assertSame('no', $settings->exported);
        self::assertSame(['year', 'month', 'week', 'day'], $settings->groups);
        self::assertTrue($settings->showEntries);
        // a checkbox that is not sent is switched off
        self::assertFalse($settings->showDescriptions);
        self::assertTrue($settings->showRevenue);
        self::assertTrue($settings->showCost);
        self::assertTrue($settings->showProfit);
        self::assertSame(30, $settings->rounding);
        self::assertSame('duration', $settings->sortBy);
        self::assertSame('desc', $settings->sortOrder);
        self::assertSame('pie', $settings->chart);
    }

    /**
     * @return iterable<string, array{0: array<string, string>, 1: string[]}>
     */
    public static function getGroupInput(): iterable
    {
        yield 'in order' => [['group1' => 'customer', 'group2' => 'project'], ['customer', 'project']];
        yield 'gap at the beginning' => [['group2' => 'user', 'group4' => 'day'], ['user', 'day']];
        yield 'same level twice' => [['group1' => 'user', 'group2' => 'user', 'group3' => 'tag'], ['user', 'tag']];
        yield 'only the last field' => [['group4' => 'billable'], ['billable']];
        yield 'all four' => [['group1' => 'tag', 'group2' => 'exported', 'group3' => 'activity', 'group4' => 'week'], ['tag', 'exported', 'activity', 'week']];
    }

    /**
     * @param array<string, string> $groups
     * @param string[] $expected
     */
    #[DataProvider('getGroupInput')]
    public function testGroupFieldsBecomeTheListOfGroups(array $groups, array $expected): void
    {
        $settings = $this->submit(array_merge(['dateRange' => 'this_month', 'billable' => 'all', 'exported' => 'all', 'rounding' => '0', 'sortBy' => 'name', 'sortOrder' => 'asc', 'chart' => 'bar'], $groups));

        self::assertSame($expected, $settings->groups);
    }

    public function testSubmitWithoutGroupsNeedsEntries(): void
    {
        $base = ['dateRange' => 'this_month', 'billable' => 'all', 'exported' => 'all', 'rounding' => '0', 'sortBy' => 'name', 'sortOrder' => 'asc', 'chart' => 'bar'];

        $form = $this->form();
        $form->submit($base);
        self::assertFalse($form->isValid());
        self::assertStringContainsString('Choose at least one grouping level', (string) $form->getErrors(true, true));

        $settings = $this->submit($base + ['showEntries' => '1']);
        self::assertSame([], $settings->groups);
        self::assertTrue($settings->showEntries);
    }

    /**
     * @return iterable<string, array{0: string, 1: mixed}>
     */
    public static function getInvalidValues(): iterable
    {
        yield 'unknown period' => ['dateRange', 'all_time'];
        yield 'unknown group' => ['group1', 'password'];
        yield 'unknown filter' => ['billable', 'maybe'];
        yield 'unknown rounding' => ['rounding', '7'];
        yield 'unknown chart' => ['chart', 'line'];
        yield 'unknown sorting' => ['sortBy', 'cost'];
        yield 'unknown order' => ['sortOrder', 'random'];
        yield 'unknown customer' => ['customers', [999999]];
        yield 'unknown project' => ['projects', [999999]];
        yield 'unknown user' => ['users', [999999]];
        yield 'unknown team' => ['teams', [999999]];
        yield 'unknown tag' => ['tags', [999999]];
        yield 'no date' => ['begin', 'yesterday'];
    }

    #[DataProvider('getInvalidValues')]
    public function testInvalidValuesAreRejected(string $field, mixed $value): void
    {
        $form = $this->form();
        $form->submit(array_merge(
            ['dateRange' => 'this_month', 'billable' => 'all', 'exported' => 'all', 'rounding' => '0', 'sortBy' => 'name', 'sortOrder' => 'asc', 'chart' => 'bar', 'group1' => 'customer'],
            [$field => $value]
        ));

        self::assertFalse($form->isValid());
    }

    public function testSavedReportForm(): void
    {
        $report = new SavedReport();
        $report->setOwner($this->data->susan);
        $report->setSettingsModel(new ReportSettings());

        $form = self::getContainer()->get('form.factory')->create(SavedReportForm::class, $report, ['csrf_protection' => false]);
        self::assertSame(['name', 'description', 'visibility', 'teams', 'settingsModel'], array_keys($form->all()));
        self::assertSame(['private', 'teams', 'all'], $this->choices($form, 'visibility'));
        self::assertInstanceOf(ReportSettingsForm::class, $form->get('settingsModel')->getConfig()->getType()->getInnerType());

        $form->submit([
            'name' => 'My report',
            'description' => 'Some words',
            'visibility' => 'teams',
            'teams' => [$this->data->blue->getId()],
            'settingsModel' => ['dateRange' => 'last_week', 'billable' => 'all', 'exported' => 'all', 'rounding' => '0', 'sortBy' => 'name', 'sortOrder' => 'asc', 'chart' => 'none', 'group1' => 'day'],
        ]);

        self::assertTrue($form->isValid(), (string) $form->getErrors(true, true));
        self::assertSame('My report', $report->getName());
        self::assertSame('Some words', $report->getDescription());
        self::assertSame('teams', $report->getVisibility());
        self::assertSame([$this->data->blue], array_values($report->getTeams()->toArray()));
        self::assertSame('last_week', $report->getSettingsModel()?->dateRange);
        self::assertSame(['day'], $report->getSettingsModel()?->groups);
        self::assertSame('none', $report->getSettingsModel()?->chart);
        // the owner can not be changed through the form
        self::assertSame($this->data->susan, $report->getOwner());
    }

    public function testSavedReportFormIsProtectedAgainstForgedRequests(): void
    {
        $form = self::getContainer()->get('form.factory')->create(SavedReportForm::class, new SavedReport());
        $config = $form->getConfig();

        self::assertTrue($config->getOption('csrf_protection'));
        self::assertSame('_token', $config->getOption('csrf_field_name'));
        self::assertSame('report_builder_edit', $config->getOption('csrf_token_id'));
        self::assertSame('saved_report_form', $form->getName());
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function getInvalidReports(): iterable
    {
        yield 'no name' => [['name' => ''], 'name'];
        yield 'long name' => [['name' => str_repeat('x', 101)], 'name'];
        yield 'unknown visibility' => [['visibility' => 'public'], 'visibility'];
        yield 'unknown team' => [['teams' => [999999]], 'teams'];
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('getInvalidReports')]
    public function testSavedReportFormValidation(array $input, string $field): void
    {
        $report = new SavedReport();
        $report->setOwner($this->data->susan);
        $report->setSettingsModel(new ReportSettings());
        $form = self::getContainer()->get('form.factory')->create(SavedReportForm::class, $report, ['csrf_protection' => false]);

        $form->submit(array_merge([
            'name' => 'My report',
            'visibility' => 'private',
            'settingsModel' => ['dateRange' => 'last_week', 'billable' => 'all', 'exported' => 'all', 'rounding' => '0', 'sortBy' => 'name', 'sortOrder' => 'asc', 'chart' => 'none', 'group1' => 'day'],
        ], $input));

        self::assertFalse($form->isValid());
        self::assertGreaterThan(0, \count($form->get($field)->getErrors(true)));
    }

    public function testNameWithExactlyHundredCharactersIsValid(): void
    {
        $report = new SavedReport();
        $report->setOwner($this->data->susan);
        $report->setSettingsModel(new ReportSettings());
        $form = self::getContainer()->get('form.factory')->create(SavedReportForm::class, $report, ['csrf_protection' => false]);

        $form->submit([
            'name' => str_repeat('ä', 100),
            'visibility' => 'private',
            'settingsModel' => ['dateRange' => 'last_week', 'billable' => 'all', 'exported' => 'all', 'rounding' => '0', 'sortBy' => 'name', 'sortOrder' => 'asc', 'chart' => 'none', 'group1' => 'day'],
        ]);

        self::assertTrue($form->isValid(), (string) $form->getErrors(true, true));
    }
}
