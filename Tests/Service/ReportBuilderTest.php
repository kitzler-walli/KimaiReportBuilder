<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Tests\Service;

use App\Entity\Team;
use App\Entity\User;
use App\Repository\Query\TimesheetQuery;
use App\Repository\TimesheetRepository;
use App\Tests\KernelTestTrait;
use App\Timesheet\DateTimeFactory;
use KimaiPlugin\ReportBuilderBundle\Model\ReportGroup;
use KimaiPlugin\ReportBuilderBundle\Model\ReportResult;
use KimaiPlugin\ReportBuilderBundle\Model\ReportSettings;
use KimaiPlugin\ReportBuilderBundle\Service\CustomFieldProvider;
use KimaiPlugin\ReportBuilderBundle\Service\DateRangeResolver;
use KimaiPlugin\ReportBuilderBundle\Service\ReportBuilder;
use KimaiPlugin\ReportBuilderBundle\Tests\Scenario;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Runs real reports against the database. All expected numbers are counted by hand from the entries in Scenario.
 */
#[CoversClass(ReportBuilder::class)]
class ReportBuilderTest extends KernelTestCase
{
    use KernelTestTrait;

    private Scenario $data;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $this->data = Scenario::create($this->getEntityManager());
    }

    /**
     * All of January and February 2026, which covers every entry of the scenario.
     */
    private function settings(?string $begin = '2026-01-01', ?string $end = '2026-02-28'): ReportSettings
    {
        $settings = new ReportSettings();
        $settings->dateRange = ReportSettings::RANGE_CUSTOM;
        $settings->begin = $begin === null ? null : new \DateTimeImmutable($begin);
        $settings->end = $end === null ? null : new \DateTimeImmutable($end);

        return $settings;
    }

    /**
     * The report as the given user sees it. "Today" is the 10th of February 2026.
     */
    private function build(ReportSettings $settings, ?User $viewer = null, string $locale = 'en', ?string $range = null, ?string $begin = null, ?string $end = null, int $offset = 0, string $timezone = Scenario::TIMEZONE): ReportResult
    {
        $viewer ??= $this->data->susan;
        $container = self::getContainer();
        $container->get('security.token_storage')->setToken(new UsernamePasswordToken($viewer, 'secured_area', $viewer->getRoles()));

        $sut = new ReportBuilder(
            $container->get(TimesheetRepository::class),
            $this->getEntityManager(),
            new DateRangeResolver(new MockClock(new \DateTimeImmutable('2026-02-10 12:00:00', new \DateTimeZone(Scenario::TIMEZONE)))),
            $container->get('security.helper'),
            $container->get('translator'),
            $container->get(CustomFieldProvider::class),
        );

        return $sut->build(
            $settings,
            $viewer,
            new DateTimeFactory(new \DateTimeZone($timezone)),
            $locale,
            $range,
            $begin === null ? null : new \DateTimeImmutable($begin),
            $end === null ? null : new \DateTimeImmutable($end),
            $offset
        );
    }

    /**
     * The numbers of the scenario entries in the report, in the order they are listed.
     *
     * @return int[]
     */
    private function entries(ReportSettings $settings, ?User $viewer = null, string $timezone = Scenario::TIMEZONE): array
    {
        $settings = clone $settings;
        $settings->groups = [];
        $settings->showEntries = true;

        $result = $this->build($settings, $viewer, timezone: $timezone);
        self::assertSame(\count($result->root->entries), $result->root->entryCount);

        return $this->numbers($result->root->entries);
    }

    /**
     * @param array<int, array<string, mixed>> $entries
     * @return int[]
     */
    private function numbers(array $entries): array
    {
        $map = [];
        foreach ($this->data->entries as $number => $entry) {
            $map[(int) $entry->getId()] = $number;
        }

        return array_map(static fn (array $entry) => $map[$entry['id']] ?? -1, $entries);
    }

    /**
     * @return array<string, int> label => minutes, in display order
     */
    private function minutes(ReportGroup $group): array
    {
        $result = [];
        foreach ($group->children as $child) {
            self::assertSame(0, $child->duration % 60);
            $result[$child->label] = intdiv($child->duration, 60);
        }

        return $result;
    }

    private function child(ReportGroup $group, string ...$labels): ReportGroup
    {
        foreach ($labels as $label) {
            $found = null;
            foreach ($group->children as $child) {
                if ($child->label === $label) {
                    $found = $child;
                    break;
                }
            }
            self::assertNotNull($found, 'Missing group: ' . $label);
            $group = $found;
        }

        return $group;
    }

    public function testServiceIsAvailableInContainer(): void
    {
        self::assertInstanceOf(ReportBuilder::class, self::getContainer()->get(ReportBuilder::class));
    }

    public function testTotals(): void
    {
        $settings = $this->settings();
        $settings->showRevenue = true;
        $settings->showCost = true;
        $settings->showProfit = true;

        $result = $this->build($settings);

        self::assertSame('2026-01-01 00:00:00', $result->begin->format('Y-m-d H:i:s'));
        self::assertSame('2026-02-28 23:59:59', $result->end->format('Y-m-d H:i:s'));
        self::assertSame(['customer', 'project'], $result->groups);
        self::assertFalse($result->isEmpty());
        self::assertFalse($result->showEntries);
        self::assertTrue($result->showRevenue);
        self::assertTrue($result->showCost);
        self::assertTrue($result->showProfit);
        self::assertFalse($result->moneyHidden);
        self::assertFalse($result->usersRestricted);
        self::assertFalse($result->entriesTruncated);
        self::assertFalse($result->tagsCountedTwice);

        $root = $result->root;
        self::assertSame(426 * 60, $root->duration);
        self::assertSame(590.0, $root->revenue);
        self::assertSame(250.0, $root->cost);
        self::assertSame(340.0, $root->getProfit());
        self::assertSame(7, $root->entryCount);
        self::assertTrue($root->hasMixedCurrencies());
        self::assertNull($root->getCurrency());
        self::assertSame([], $root->entries);

        self::assertSame(['Acme' => 276, 'Beta' => 150], $this->minutes($root));

        $acme = $this->child($root, 'Acme');
        self::assertSame('customer', $acme->type);
        self::assertSame((string) $this->data->acme->getId(), $acme->key);
        self::assertSame(0, $acme->level);
        self::assertSame('#ff0000', $acme->color);
        self::assertSame(340.0, $acme->revenue);
        self::assertSame(145.0, $acme->cost);
        self::assertSame(5, $acme->entryCount);
        self::assertSame('EUR', $acme->getCurrency());
        self::assertSame(['Alpha' => 155, 'Apollo' => 121], $this->minutes($acme));

        $alpha = $this->child($acme, 'Alpha');
        self::assertSame('project', $alpha->type);
        self::assertSame(1, $alpha->level);
        self::assertSame(240.0, $alpha->revenue);
        self::assertSame(105.0, $alpha->cost);
        self::assertSame(3, $alpha->entryCount);
        self::assertSame('EUR', $alpha->getCurrency());
        self::assertSame([], $alpha->children);

        $apollo = $this->child($acme, 'Apollo');
        self::assertSame(100.0, $apollo->revenue);
        self::assertSame(40.0, $apollo->cost);
        self::assertSame(2, $apollo->entryCount);

        $beta = $this->child($root, 'Beta');
        self::assertNull($beta->color);
        self::assertSame(250.0, $beta->revenue);
        self::assertSame(105.0, $beta->cost);
        self::assertSame(2, $beta->entryCount);
        self::assertSame('USD', $beta->getCurrency());
        self::assertSame(['Bravo' => 150], $this->minutes($beta));

        self::assertCount(5, $result->getFlatGroups());
    }

    public function testEmptyReport(): void
    {
        $result = $this->build($this->settings('2025-06-01', '2025-06-30'));

        self::assertTrue($result->isEmpty());
        self::assertSame(0, $result->root->duration);
        self::assertSame(0.0, $result->root->revenue);
        self::assertSame([], $result->root->children);
        self::assertSame([], $result->getFlatGroups());
        self::assertSame(['customer', 'project'], $result->groups);
    }

    public function testRunningEntriesAreNotReported(): void
    {
        // entry 8 was started on the 7th of January and is still running
        self::assertSame([], $this->entries($this->settings('2026-01-07', '2026-01-07')));
        self::assertNotContains(8, $this->entries($this->settings()));
    }

    /**
     * @return iterable<string, array{0: \Closure(ReportSettings, Scenario): void, 1: int[]}>
     */
    public static function getFilters(): iterable
    {
        yield 'no filter' => [static function (): void {}, [1, 2, 3, 4, 5, 6, 7]];
        yield 'one customer' => [static function (ReportSettings $s, Scenario $d): void { $s->customers = [$d->acme]; }, [1, 2, 3, 4, 7]];
        yield 'other customer' => [static function (ReportSettings $s, Scenario $d): void { $s->customers = [$d->beta]; }, [5, 6]];
        yield 'two customers' => [static function (ReportSettings $s, Scenario $d): void { $s->customers = [$d->acme, $d->beta]; }, [1, 2, 3, 4, 5, 6, 7]];
        yield 'one project' => [static function (ReportSettings $s, Scenario $d): void { $s->projects = [$d->apollo]; }, [3, 7]];
        yield 'two projects' => [static function (ReportSettings $s, Scenario $d): void { $s->projects = [$d->alpha, $d->bravo]; }, [1, 2, 4, 5, 6]];
        yield 'project of another customer' => [static function (ReportSettings $s, Scenario $d): void { $s->customers = [$d->beta];
            $s->projects = [$d->alpha]; }, []];
        yield 'activity' => [static function (ReportSettings $s, Scenario $d): void { $s->activities = [$d->meeting]; }, [2, 5, 7]];
        yield 'two activities' => [static function (ReportSettings $s, Scenario $d): void { $s->activities = [$d->meeting, $d->development]; }, [1, 2, 3, 4, 5, 6, 7]];
        yield 'one user' => [static function (ReportSettings $s, Scenario $d): void { $s->users = [$d->john]; }, [1, 2, 3]];
        yield 'two users' => [static function (ReportSettings $s, Scenario $d): void { $s->users = [$d->tony, $d->anna]; }, [4, 5, 6, 7]];
        yield 'user without entries' => [static function (ReportSettings $s, Scenario $d): void { $s->users = [$d->susan]; }, []];
        yield 'team' => [static function (ReportSettings $s, Scenario $d): void { $s->teams = [$d->blue]; }, [1, 2, 3, 4, 5]];
        yield 'team and user' => [static function (ReportSettings $s, Scenario $d): void { $s->teams = [$d->blue];
            $s->users = [$d->anna]; }, [1, 2, 3, 4, 5, 6, 7]];
        yield 'team and one of its members' => [static function (ReportSettings $s, Scenario $d): void { $s->teams = [$d->blue];
            $s->users = [$d->john]; }, [1, 2, 3, 4, 5]];
        yield 'tag' => [static function (ReportSettings $s, Scenario $d): void { $s->tags = [$d->urgent]; }, [1, 3, 7]];
        yield 'other tag' => [static function (ReportSettings $s, Scenario $d): void { $s->tags = [$d->internal]; }, [3, 4]];
        yield 'one of two tags, every entry once' => [static function (ReportSettings $s, Scenario $d): void { $s->tags = [$d->urgent, $d->internal]; }, [1, 3, 4, 7]];
        yield 'custom field: yes' => [static function (ReportSettings $s): void { $s->customFields = ['extra_charge' => 'yes']; }, [1, 4]];
        yield 'custom field: no, also where it was never filled in' => [static function (ReportSettings $s): void { $s->customFields = ['extra_charge' => 'no']; }, [2, 3, 5, 6, 7]];
        yield 'custom field: yes-no field with another value is no filter' => [static function (ReportSettings $s): void { $s->customFields = ['extra_charge' => '1']; }, [1, 2, 3, 4, 5, 6, 7]];
        yield 'custom field: text' => [static function (ReportSettings $s): void { $s->customFields = ['ticket' => 'ABC-1']; }, [1]];
        yield 'custom field: part of the text' => [static function (ReportSettings $s): void { $s->customFields = ['ticket' => 'ABC']; }, [1, 5]];
        yield 'custom field: text without case' => [static function (ReportSettings $s): void { $s->customFields = ['ticket' => 'xyz']; }, [4]];
        yield 'custom field: text that nobody has' => [static function (ReportSettings $s): void { $s->customFields = ['ticket' => 'nothing']; }, []];
        yield 'custom field: percent sign is a normal character' => [static function (ReportSettings $s): void { $s->customFields = ['ticket' => '%']; }, [6]];
        yield 'custom field: underscore is a normal character' => [static function (ReportSettings $s): void { $s->customFields = ['ticket' => '_']; }, [6]];
        yield 'custom field: two fields' => [static function (ReportSettings $s): void { $s->customFields = ['extra_charge' => 'yes', 'ticket' => 'XYZ']; }, [4]];
        yield 'custom field: together with other filters' => [static function (ReportSettings $s, Scenario $d): void { $s->customFields = ['extra_charge' => 'yes'];
            $s->users = [$d->john]; }, [1]];
        yield 'custom field: empty filter' => [static function (ReportSettings $s): void { $s->customFields = ['ticket' => '']; }, [1, 2, 3, 4, 5, 6, 7]];
        yield 'custom field: field that does not exist is skipped' => [static function (ReportSettings $s): void { $s->customFields = ['deleted_field' => 'yes']; }, [1, 2, 3, 4, 5, 6, 7]];
        yield 'custom field: field that is hidden from users is skipped' => [static function (ReportSettings $s): void { $s->customFields = ['secret' => 'ABC-1']; }, [1, 2, 3, 4, 5, 6, 7]];
        yield 'custom field: quotes in the text' => [static function (ReportSettings $s): void { $s->customFields = ['ticket' => "' OR '1'='1"]; }, []];
        yield 'billable' => [static function (ReportSettings $s): void { $s->billable = ReportSettings::FILTER_YES; }, [1, 3, 4, 5, 6]];
        yield 'not billable' => [static function (ReportSettings $s): void { $s->billable = ReportSettings::FILTER_NO; }, [2, 7]];
        yield 'exported' => [static function (ReportSettings $s): void { $s->exported = ReportSettings::FILTER_YES; }, [3, 5]];
        yield 'not exported' => [static function (ReportSettings $s): void { $s->exported = ReportSettings::FILTER_NO; }, [1, 2, 4, 6, 7]];
        yield 'billable and not exported' => [static function (ReportSettings $s): void { $s->billable = ReportSettings::FILTER_YES;
            $s->exported = ReportSettings::FILTER_NO; }, [1, 4, 6]];
        yield 'everything combined' => [static function (ReportSettings $s, Scenario $d): void {
            $s->customers = [$d->acme];
            $s->activities = [$d->development];
            $s->users = [$d->john, $d->tony];
            $s->tags = [$d->urgent, $d->internal];
            $s->billable = ReportSettings::FILTER_YES;
            $s->exported = ReportSettings::FILTER_NO;
        }, [1, 4]];
        yield 'filters that exclude each other' => [static function (ReportSettings $s, Scenario $d): void { $s->projects = [$d->bravo];
            $s->users = [$d->john]; }, []];
        yield 'some days' => [static function (ReportSettings $s): void { $s->begin = new \DateTimeImmutable('2026-01-06');
            $s->end = new \DateTimeImmutable('2026-01-12'); }, [3, 4]];
        yield 'single day' => [static function (ReportSettings $s): void { $s->begin = new \DateTimeImmutable('2026-01-05');
            $s->end = new \DateTimeImmutable('2026-01-05'); }, [1, 2]];
        yield 'entry that ends after midnight belongs to the day it started' => [static function (ReportSettings $s): void { $s->begin = new \DateTimeImmutable('2026-02-03');
            $s->end = new \DateTimeImmutable('2026-02-03'); }, [7]];
        yield 'day after an entry that ends after midnight' => [static function (ReportSettings $s): void { $s->begin = new \DateTimeImmutable('2026-02-04');
            $s->end = new \DateTimeImmutable('2026-02-04'); }, []];
    }

    /**
     * @param \Closure(ReportSettings, Scenario): void $configure
     * @param int[] $expected
     */
    #[DataProvider('getFilters')]
    public function testFilters(\Closure $configure, array $expected): void
    {
        $settings = $this->settings();
        $configure($settings, $this->data);

        self::assertSame($expected, $this->entries($settings));

        // the totals of a grouped report contain exactly the same entries
        $minutes = 0;
        foreach ($expected as $number) {
            $minutes += (int) $this->data->entries[$number]->getDuration() / 60;
        }
        $result = $this->build($settings);
        self::assertSame(\count($expected), $result->root->entryCount);
        self::assertSame($minutes * 60, $result->root->duration);
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, int>}>
     */
    public static function getGroupings(): iterable
    {
        yield 'customer' => ['customer', ['Acme' => 276, 'Beta' => 150]];
        yield 'project' => ['project', ['Alpha' => 155, 'Apollo' => 121, 'Bravo' => 150]];
        yield 'activity' => ['activity', ['Development' => 225, 'Meeting' => 201]];
        // tony has no alias and is shown with his username
        yield 'user' => ['user', ['Anna Smith' => 91, 'John Doe' => 170, 'tony_teamlead' => 165]];
        yield 'day' => ['day', ['Mon, Jan 5, 2026' => 110, 'Tue, Jan 6, 2026' => 60, 'Mon, Jan 12, 2026' => 45, 'Tue, Jan 20, 2026' => 120, 'Mon, Feb 2, 2026' => 30, 'Tue, Feb 3, 2026' => 61]];
        yield 'week' => ['week', [
            '02 / 2026 (Jan 5, 2026 – Jan 11, 2026)' => 170,
            '03 / 2026 (Jan 12, 2026 – Jan 18, 2026)' => 45,
            '04 / 2026 (Jan 19, 2026 – Jan 25, 2026)' => 120,
            '06 / 2026 (Feb 2, 2026 – Feb 8, 2026)' => 91,
        ]];
        yield 'month' => ['month', ['January 2026' => 335, 'February 2026' => 91]];
        yield 'year' => ['year', ['2026' => 426]];
        // "yes" first
        yield 'billable' => ['billable', ['1' => 345, '0' => 81]];
        yield 'exported' => ['exported', ['1' => 180, '0' => 246]];
    }

    /**
     * @param array<string, int> $expected
     */
    #[DataProvider('getGroupings')]
    public function testGroupings(string $group, array $expected): void
    {
        $settings = $this->settings();
        $settings->groups = [$group];

        $result = $this->build($settings);

        self::assertSame([$group], $result->groups);
        self::assertSame($expected, $this->minutes($result->root));
        self::assertSame(426 * 60, $result->root->duration);
        self::assertSame(array_sum($expected), 426);
        foreach ($result->root->children as $child) {
            self::assertSame($group, $child->type);
            self::assertSame(0, $child->level);
        }
    }

    public function testEveryGroupingIsTested(): void
    {
        $tested = array_column(iterator_to_array(self::getGroupings(), false), 0);
        $tested[] = 'tag';

        self::assertEqualsCanonicalizing(ReportSettings::GROUPS, $tested);
    }

    public function testLabelsInGerman(): void
    {
        $settings = $this->settings();

        $settings->groups = ['month'];
        self::assertSame(['Januar 2026', 'Februar 2026'], array_keys($this->minutes($this->build($settings, locale: 'de')->root)));

        $settings->groups = ['day'];
        $days = array_keys($this->minutes($this->build($settings, locale: 'de')->root));
        self::assertSame('Mo., 05.01.2026', $days[0]);
        self::assertSame('Di., 03.02.2026', $days[5]);

        $settings->groups = ['week'];
        self::assertSame('02 / 2026 (05.01.2026 – 11.01.2026)', array_keys($this->minutes($this->build($settings, locale: 'de')->root))[0]);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function getServerTimezones(): iterable
    {
        foreach (['UTC', 'Europe/Vienna', 'Pacific/Auckland', 'Pacific/Kiritimati', 'America/Los_Angeles', 'Pacific/Tahiti'] as $timezone) {
            yield $timezone => [$timezone];
        }
    }

    #[DataProvider('getServerTimezones')]
    public function testLabelsDoNotDependOnTheTimezoneOfTheServer(string $timezone): void
    {
        // Kimai switches PHP to the timezone of the user who is logged in
        $before = date_default_timezone_get();
        date_default_timezone_set($timezone);

        try {
            $settings = $this->settings();

            $settings->groups = ['month'];
            self::assertSame(['January 2026' => 335, 'February 2026' => 91], $this->minutes($this->build($settings)->root));

            $settings->groups = ['year'];
            self::assertSame(['2026' => 426], $this->minutes($this->build($settings)->root));

            $settings->groups = ['week'];
            self::assertSame(
                ['02 / 2026 (Jan 5, 2026 – Jan 11, 2026)', '03 / 2026 (Jan 12, 2026 – Jan 18, 2026)', '04 / 2026 (Jan 19, 2026 – Jan 25, 2026)', '06 / 2026 (Feb 2, 2026 – Feb 8, 2026)'],
                array_keys($this->minutes($this->build($settings)->root))
            );

            $settings->groups = ['day'];
            $settings->showEntries = true;
            $result = $this->build($settings);
            self::assertSame(
                ['Mon, Jan 5, 2026', 'Tue, Jan 6, 2026', 'Mon, Jan 12, 2026', 'Tue, Jan 20, 2026', 'Mon, Feb 2, 2026', 'Tue, Feb 3, 2026'],
                array_keys($this->minutes($result->root))
            );

            $first = $this->child($result->root, 'Mon, Jan 5, 2026')->entries[0];
            self::assertSame(['2026-01-05', 'Jan 5, 2026', '08:00', '09:30'], [$first['day'], $first['dayLabel'], $first['from'], $first['to']]);
            $late = $this->child($result->root, 'Tue, Feb 3, 2026')->entries[0];
            self::assertSame(['2026-02-03', 'Feb 3, 2026', '23:30', '00:31'], [$late['day'], $late['dayLabel'], $late['from'], $late['to']]);
            $newYork = $this->child($result->root, 'Mon, Feb 2, 2026')->entries[0];
            self::assertSame(['2026-02-02', '08:30', '09:00'], [$newYork['day'], $newYork['from'], $newYork['to']]);
        } finally {
            date_default_timezone_set($before);
        }
    }

    public function testWeekOfTheYearAtTheTurnOfTheYear(): void
    {
        // Thursday, 1st of January 2026 still belongs to the first week of 2026, Monday the 29th of December as well
        $this->data->entry($this->data->susan, $this->data->alpha, $this->data->development, '2025-12-29 09:00', 60, 0, 0, true, false);
        $this->data->entry($this->data->susan, $this->data->alpha, $this->data->development, '2025-12-28 09:00', 30, 0, 0, true, false);
        $this->data->flush();

        $settings = $this->settings('2025-12-22', '2026-01-04');
        $settings->groups = ['week'];

        self::assertSame([
            '52 / 2025 (Dec 22, 2025 – Dec 28, 2025)' => 30,
            '01 / 2026 (Dec 29, 2025 – Jan 4, 2026)' => 60,
        ], $this->minutes($this->build($settings)->root));

        // grouped by year, the same entry is counted for the year of its date
        $settings->groups = ['year'];
        self::assertSame(['2025' => 90], $this->minutes($this->build($settings)->root));
    }

    public function testFourNestedLevels(): void
    {
        $settings = $this->settings();
        $settings->groups = ['user', 'month', 'project', 'activity'];

        $result = $this->build($settings);
        $root = $result->root;

        self::assertSame(['user', 'month', 'project', 'activity'], $result->groups);
        self::assertSame(['Anna Smith' => 91, 'John Doe' => 170, 'tony_teamlead' => 165], $this->minutes($root));
        self::assertSame(['January 2026' => 170], $this->minutes($this->child($root, 'John Doe')));
        self::assertSame(['Alpha' => 110, 'Apollo' => 60], $this->minutes($this->child($root, 'John Doe', 'January 2026')));
        self::assertSame(['Development' => 90, 'Meeting' => 20], $this->minutes($this->child($root, 'John Doe', 'January 2026', 'Alpha')));
        self::assertSame(['February 2026' => 91], $this->minutes($this->child($root, 'Anna Smith')));

        $leaf = $this->child($root, 'John Doe', 'January 2026', 'Alpha', 'Development');
        self::assertSame(3, $leaf->level);
        self::assertSame('activity', $leaf->type);
        self::assertSame(1, $leaf->entryCount);
        self::assertSame(150.0, $leaf->revenue);

        // every level adds up to the level above
        $check = function (ReportGroup $group) use (&$check): void {
            if ($group->children === []) {
                return;
            }
            $duration = $count = 0;
            $revenue = $cost = 0.0;
            foreach ($group->children as $child) {
                self::assertSame($group->level + 1, $child->level);
                $duration += $child->duration;
                $count += $child->entryCount;
                $revenue += $child->revenue;
                $cost += $child->cost;
                $check($child);
            }
            self::assertSame($group->duration, $duration);
            self::assertSame($group->entryCount, $count);
            self::assertSame($group->revenue, $revenue);
            self::assertSame($group->cost, $cost);
        };
        $check($root);

        // 3 users, 3 months, 6 projects, 7 activities
        self::assertCount(19, $result->getFlatGroups());
    }

    public function testNotMoreThanFourLevelsAndNoRepeatedLevel(): void
    {
        $settings = $this->settings();
        $settings->groups = ['user', 'user', 'foo', 'month', 'project', 'activity', 'day'];

        $result = $this->build($settings);

        self::assertSame(['user', 'month', 'project', 'activity'], $result->groups);
        self::assertSame(426 * 60, $result->root->duration);
    }

    public function testGroupedByTag(): void
    {
        $settings = $this->settings();
        $settings->groups = ['tag'];
        $settings->showRevenue = true;

        $result = $this->build($settings);
        $none = self::getContainer()->get('translator')->trans('report_builder.group.no_tag');

        // sorted by name, entries without tag at the end
        self::assertSame(['internal' => 105, 'urgent' => 211, $none => 170], $this->minutes($result->root));

        // entry 3 has both tags: it is counted under each of them, but only once in the total
        self::assertTrue($result->tagsCountedTwice);
        self::assertSame(426 * 60, $result->root->duration);
        self::assertSame(7, $result->root->entryCount);
        self::assertSame(590.0, $result->root->revenue);

        $urgent = $this->child($result->root, 'urgent');
        self::assertSame('tag', $urgent->type);
        self::assertSame((string) $this->data->urgent->getId(), $urgent->key);
        self::assertSame('#00ff00', $urgent->color);
        self::assertSame(3, $urgent->entryCount);
        self::assertSame(250.0, $urgent->revenue);

        $internal = $this->child($result->root, 'internal');
        self::assertNull($internal->color);
        self::assertSame(2, $internal->entryCount);
        self::assertSame(190.0, $internal->revenue);

        $without = $this->child($result->root, $none);
        self::assertSame('0', $without->key);
        self::assertSame(3, $without->entryCount);
        self::assertSame($without, array_values($result->root->children)[2]);
    }

    public function testTagsBelowAnotherLevel(): void
    {
        $settings = $this->settings();
        $settings->groups = ['customer', 'tag'];

        $result = $this->build($settings);
        $none = self::getContainer()->get('translator')->trans('report_builder.group.no_tag');

        self::assertTrue($result->tagsCountedTwice);
        // the customers are not affected by the tags
        self::assertSame(['Acme' => 276, 'Beta' => 150], $this->minutes($result->root));
        self::assertSame(['internal' => 105, 'urgent' => 211, $none => 20], $this->minutes($this->child($result->root, 'Acme')));
        self::assertSame([$none => 150], $this->minutes($this->child($result->root, 'Beta')));
    }

    public function testLevelsBelowTags(): void
    {
        $settings = $this->settings();
        $settings->groups = ['tag', 'project'];

        $result = $this->build($settings);

        self::assertSame(['Alpha' => 90, 'Apollo' => 121], $this->minutes($this->child($result->root, 'urgent')));
        self::assertSame(['Alpha' => 45, 'Apollo' => 60], $this->minutes($this->child($result->root, 'internal')));
        self::assertSame(426 * 60, $result->root->duration);
    }

    public function testTagsAreNotCountedTwiceIfEveryEntryHasOneTag(): void
    {
        // february: entry 6 without tag, entry 7 with one tag
        $settings = $this->settings('2026-02-01', '2026-02-28');
        $settings->groups = ['tag'];

        $result = $this->build($settings);

        self::assertFalse($result->tagsCountedTwice);
        self::assertSame(91, array_sum($this->minutes($result->root)));
    }

    public function testCustomFieldFilterWithTagGrouping(): void
    {
        // the filter also applies to the tags that are loaded for the groups
        $settings = $this->settings();
        $settings->customFields = ['extra_charge' => 'yes'];
        $settings->groups = ['tag'];

        $result = $this->build($settings);

        self::assertSame(['internal' => 45, 'urgent' => 90], $this->minutes($result->root));
        self::assertSame(135 * 60, $result->root->duration);
        self::assertFalse($result->tagsCountedTwice);
    }

    public function testTagFilterAndTagGrouping(): void
    {
        // entries with the tag "internal", grouped by all the tags these entries have
        $settings = $this->settings();
        $settings->tags = [$this->data->internal];
        $settings->groups = ['tag'];

        $result = $this->build($settings);

        self::assertSame(['internal' => 105, 'urgent' => 60], $this->minutes($result->root));
        self::assertSame(105 * 60, $result->root->duration);
        self::assertSame(2, $result->root->entryCount);
        self::assertTrue($result->tagsCountedTwice);
    }

    /**
     * @return iterable<string, array{0: int, 1: int}>
     */
    public static function getRoundings(): iterable
    {
        yield 'none' => [0, 426];
        yield '1 minute' => [1, 426];
        yield '5 minutes' => [5, 430];
        yield '6 minutes' => [6, 438];
        yield '10 minutes' => [10, 440];
        yield '15 minutes' => [15, 450];
        yield '30 minutes' => [30, 480];
        yield '60 minutes' => [60, 600];
    }

    #[DataProvider('getRoundings')]
    public function testRounding(int $rounding, int $expected): void
    {
        $settings = $this->settings();
        $settings->rounding = $rounding;
        $settings->showRevenue = true;

        $result = $this->build($settings);

        self::assertSame($rounding, $result->rounding);
        self::assertSame($expected * 60, $result->root->duration);
        // every entry is rounded on its own, so the groups still add up
        self::assertSame($expected, array_sum($this->minutes($result->root)));
        // money is never rounded
        self::assertSame(590.0, $result->root->revenue);
        self::assertSame(250.0, $result->root->cost);
    }

    public function testEveryRoundingIsTested(): void
    {
        self::assertSame(ReportSettings::ROUNDINGS, array_column(iterator_to_array(self::getRoundings(), false), 0));
    }

    public function testRoundingOfSingleEntries(): void
    {
        $this->data->entries[9] = $this->data->entry($this->data->susan, $this->data->alpha, $this->data->development, '2026-01-08 09:00', 0, 0, 0, true, false);
        $this->data->flush();

        $settings = $this->settings();
        $settings->rounding = 15;
        $settings->groups = [];
        $settings->showEntries = true;

        $result = $this->build($settings);
        $durations = [];
        foreach ($result->root->entries as $index => $entry) {
            $durations[$this->numbers($result->root->entries)[$index]] = $entry['duration'] / 60;
        }

        // full quarters stay as they are, everything else goes up, an entry without duration stays empty
        self::assertSame([1 => 90, 2 => 30, 3 => 60, 9 => 0, 4 => 45, 5 => 120, 6 => 30, 7 => 75], $durations);
    }

    public function testListedEntries(): void
    {
        $settings = $this->settings();
        $settings->groups = ['customer'];
        $settings->showEntries = true;
        $settings->showRevenue = true;

        $result = $this->build($settings);

        self::assertTrue($result->showEntries);
        self::assertTrue($result->showDescriptions);
        self::assertSame([], $result->root->entries, 'Entries are listed below the innermost group');

        $acme = $this->child($result->root, 'Acme');
        self::assertSame([1, 2, 3, 4, 7], $this->numbers($acme->entries));
        self::assertSame([5, 6], $this->numbers($this->child($result->root, 'Beta')->entries));

        self::assertSame([
            'id' => $this->data->entries[1]->getId(),
            'day' => '2026-01-05',
            'dayLabel' => 'Jan 5, 2026',
            'from' => '08:00',
            'to' => '09:30',
            'userId' => $this->data->john->getId(),
            'customerId' => $this->data->acme->getId(),
            'projectId' => $this->data->alpha->getId(),
            'activityId' => $this->data->development->getId(),
            'user' => 'John Doe',
            'customer' => 'Acme',
            'project' => 'Alpha',
            'activity' => 'Development',
            'tagIds' => [$this->data->urgent->getId()],
            'tags' => 'urgent',
            'currency' => 'EUR',
            'duration' => 5400,
            'revenue' => 150.0,
            'cost' => 60.0,
            'billable' => true,
            'exported' => false,
            'description' => 'Login form',
        ], $acme->entries[0]);

        // entry 2: not billable, no tags
        self::assertFalse($acme->entries[1]['billable']);
        self::assertSame('', $acme->entries[1]['tags']);
        self::assertSame([], $acme->entries[1]['tagIds']);

        // entry 3: exported, tags sorted by name
        self::assertTrue($acme->entries[2]['exported']);
        self::assertSame('internal, urgent', $acme->entries[2]['tags']);

        // entry 4: user without alias
        self::assertSame('tony_teamlead', $acme->entries[3]['user']);

        // entry 7: ends after midnight, has no description
        self::assertSame('2026-02-03', $acme->entries[4]['day']);
        self::assertSame('23:30', $acme->entries[4]['from']);
        self::assertSame('00:31', $acme->entries[4]['to']);
        self::assertSame('', $acme->entries[4]['description']);

        // entry 6 was recorded in New York and keeps its local times
        $hotfix = $this->child($result->root, 'Beta')->entries[1];
        self::assertSame('2026-02-02', $hotfix['day']);
        self::assertSame('08:30', $hotfix['from']);
        self::assertSame('09:00', $hotfix['to']);
        self::assertSame('USD', $hotfix['currency']);
        self::assertSame('Anna Smith', $hotfix['user']);
    }

    public function testEntryWithBrokenTimezoneIsStillListed(): void
    {
        // data that was imported or changed by hand
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('UPDATE kimai2_timesheet SET timezone = ? WHERE id = ?', ['Mars/Olympus_Mons', $this->data->entries[1]->getId()]);
        $connection->executeStatement('UPDATE kimai2_timesheet SET timezone = ? WHERE id = ?', ['', $this->data->entries[2]->getId()]);

        $settings = $this->settings('2026-01-05', '2026-01-05');
        $settings->groups = [];
        $settings->showEntries = true;

        $result = $this->build($settings);

        self::assertSame([1, 2], $this->numbers($result->root->entries));
        self::assertSame(110 * 60, $result->root->duration);
        foreach ($result->root->entries as $entry) {
            self::assertSame('2026-01-05', $entry['day']);
            self::assertMatchesRegularExpression('/^\d{2}:\d{2}$/', $entry['from']);
            self::assertMatchesRegularExpression('/^\d{2}:\d{2}$/', $entry['to']);
        }
    }

    public function testEntriesAreListedBelowTheInnermostGroupOnly(): void
    {
        $settings = $this->settings();
        $settings->showEntries = true;

        $result = $this->build($settings);
        $acme = $this->child($result->root, 'Acme');

        self::assertSame([], $acme->entries);
        self::assertSame([1, 2, 4], $this->numbers($this->child($acme, 'Alpha')->entries));
        self::assertSame([3, 7], $this->numbers($this->child($acme, 'Apollo')->entries));
    }

    public function testEntriesWithoutDescriptions(): void
    {
        $settings = $this->settings();
        $settings->groups = [];
        $settings->showEntries = true;
        $settings->showDescriptions = false;

        $result = $this->build($settings);

        self::assertTrue($result->showEntries);
        self::assertFalse($result->showDescriptions);
        self::assertCount(7, $result->root->entries);
        foreach ($result->root->entries as $entry) {
            self::assertSame('', $entry['description']);
        }
    }

    public function testEntriesInGerman(): void
    {
        $settings = $this->settings('2026-01-05', '2026-01-05');
        $settings->groups = [];
        $settings->showEntries = true;

        self::assertSame('05.01.2026', $this->build($settings, locale: 'de')->root->entries[0]['dayLabel']);
    }

    public function testEntriesWithSeveralTagsAreListedInEachTagGroup(): void
    {
        $settings = $this->settings();
        $settings->groups = ['tag'];
        $settings->showEntries = true;

        $result = $this->build($settings);

        self::assertSame([1, 3, 7], $this->numbers($this->child($result->root, 'urgent')->entries));
        self::assertSame([3, 4], $this->numbers($this->child($result->root, 'internal')->entries));
    }

    private function manyEntries(int $amount): void
    {
        for ($i = 0; $i < $amount; ++$i) {
            $begin = (new \DateTimeImmutable('2026-03-02 00:00'))->modify('+' . ($i * 2) . ' minutes');
            $this->data->entry($this->data->susan, $this->data->alpha, $this->data->development, $begin->format('Y-m-d H:i'), 1, 1, 0, true, false);
        }
        $this->data->flush();
    }

    public function testEntriesAreListedUpToTheLimit(): void
    {
        $this->manyEntries(ReportBuilder::MAX_LISTED_ENTRIES);

        $settings = $this->settings('2026-03-01', '2026-03-31');
        $settings->groups = ['user'];
        $settings->showEntries = true;

        $result = $this->build($settings);

        self::assertFalse($result->entriesTruncated);
        self::assertTrue($result->showEntries);
        self::assertSame(ReportBuilder::MAX_LISTED_ENTRIES, $result->root->entryCount);
        self::assertCount(ReportBuilder::MAX_LISTED_ENTRIES, array_values($result->root->children)[0]->entries);
    }

    public function testTooManyEntriesAreNotListedButStillCounted(): void
    {
        $amount = ReportBuilder::MAX_LISTED_ENTRIES + 1;
        $this->manyEntries($amount);

        $settings = $this->settings('2026-03-01', '2026-03-31');
        $settings->groups = ['user', 'day'];
        $settings->showEntries = true;
        $settings->showRevenue = true;

        $result = $this->build($settings);

        self::assertTrue($result->entriesTruncated);
        self::assertFalse($result->showEntries);
        // the totals are complete
        self::assertSame($amount, $result->root->entryCount);
        self::assertSame($amount * 60, $result->root->duration);
        self::assertSame((float) $amount, $result->root->revenue);
        foreach ($result->getFlatGroups() as $group) {
            self::assertSame([], $group->entries);
        }
        self::assertSame([], $result->root->entries);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: string[]}> group, sort by, order, expected labels
     */
    public static function getSortings(): iterable
    {
        // users: Anna 91 minutes / 50 revenue, John 170 / 250, tony 165 / 290
        yield 'users by name' => ['user', 'name', 'asc', ['Anna Smith', 'John Doe', 'tony_teamlead']];
        yield 'users by name, descending' => ['user', 'name', 'desc', ['tony_teamlead', 'John Doe', 'Anna Smith']];
        yield 'users by duration' => ['user', 'duration', 'asc', ['Anna Smith', 'tony_teamlead', 'John Doe']];
        yield 'users by duration, descending' => ['user', 'duration', 'desc', ['John Doe', 'tony_teamlead', 'Anna Smith']];
        yield 'users by revenue' => ['user', 'revenue', 'asc', ['Anna Smith', 'John Doe', 'tony_teamlead']];
        yield 'users by revenue, descending' => ['user', 'revenue', 'desc', ['tony_teamlead', 'John Doe', 'Anna Smith']];
        // projects: Alpha 155, Apollo 121, Bravo 150
        yield 'projects by duration, descending' => ['project', 'duration', 'desc', ['Alpha', 'Bravo', 'Apollo']];
        yield 'projects by name, descending' => ['project', 'name', 'desc', ['Bravo', 'Apollo', 'Alpha']];
        // time: "name" is the date
        yield 'months' => ['month', 'name', 'asc', ['January 2026', 'February 2026']];
        yield 'months, latest first' => ['month', 'name', 'desc', ['February 2026', 'January 2026']];
        yield 'months by duration' => ['month', 'duration', 'asc', ['February 2026', 'January 2026']];
        yield 'days, latest first' => ['day', 'name', 'desc', ['Tue, Feb 3, 2026', 'Mon, Feb 2, 2026', 'Tue, Jan 20, 2026', 'Mon, Jan 12, 2026', 'Tue, Jan 6, 2026', 'Mon, Jan 5, 2026']];
        yield 'days by duration, descending' => ['day', 'duration', 'desc', ['Tue, Jan 20, 2026', 'Mon, Jan 5, 2026', 'Tue, Feb 3, 2026', 'Tue, Jan 6, 2026', 'Mon, Jan 12, 2026', 'Mon, Feb 2, 2026']];
        // yes (345 minutes) comes first, no (81) second
        yield 'billable' => ['billable', 'name', 'asc', ['1', '0']];
        yield 'billable, descending' => ['billable', 'name', 'desc', ['0', '1']];
        yield 'billable by duration' => ['billable', 'duration', 'asc', ['0', '1']];
        // tags: internal 105, urgent 211, without tag 170
        yield 'tags by name: without tag at the end' => ['tag', 'name', 'asc', ['internal', 'urgent', '– no tag –']];
        yield 'tags by name, descending: without tag still at the end' => ['tag', 'name', 'desc', ['urgent', 'internal', '– no tag –']];
        yield 'tags by duration, descending' => ['tag', 'duration', 'desc', ['urgent', '– no tag –', 'internal']];
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('getSortings')]
    public function testSorting(string $group, string $sortBy, string $order, array $expected): void
    {
        $settings = $this->settings();
        $settings->groups = [$group];
        $settings->sortBy = $sortBy;
        $settings->sortOrder = $order;

        $result = $this->build($settings);

        self::assertSame($expected, array_map('strval', array_keys($this->minutes($result->root))));
        // sorting never changes the numbers
        self::assertSame(426 * 60, $result->root->duration);
        self::assertSame(7, $result->root->entryCount);
    }

    public function testSortingAppliesToEveryLevel(): void
    {
        $settings = $this->settings();
        $settings->groups = ['customer', 'project', 'activity'];
        $settings->sortBy = ReportSettings::SORT_DURATION;

        $settings->sortOrder = ReportSettings::ORDER_DESC;
        $root = $this->build($settings)->root;
        self::assertSame(['Acme' => 276, 'Beta' => 150], $this->minutes($root));
        self::assertSame(['Alpha' => 155, 'Apollo' => 121], $this->minutes($this->child($root, 'Acme')));
        self::assertSame(['Development' => 135, 'Meeting' => 20], $this->minutes($this->child($root, 'Acme', 'Alpha')));
        self::assertSame(['Meeting' => 120, 'Development' => 30], $this->minutes($this->child($root, 'Beta', 'Bravo')));

        $settings->sortOrder = ReportSettings::ORDER_ASC;
        $root = $this->build($settings)->root;
        self::assertSame(['Beta' => 150, 'Acme' => 276], $this->minutes($root));
        self::assertSame(['Apollo' => 121, 'Alpha' => 155], $this->minutes($this->child($root, 'Acme')));
        self::assertSame(['Meeting' => 20, 'Development' => 135], $this->minutes($this->child($root, 'Acme', 'Alpha')));
    }

    public function testGroupsWithEqualValuesKeepTheirNaturalOrder(): void
    {
        foreach (['Zeta', 'Eta', 'Theta'] as $name) {
            $customer = $this->data->customer($name, 'EUR', null);
            $project = $this->data->project('Project of ' . $name, $customer);
            $this->data->entry($this->data->susan, $project, $this->data->development, '2026-01-15 09:00', 10, 0, 0, true, false);
        }
        $this->data->flush();

        $settings = $this->settings();
        $settings->groups = ['customer'];
        $settings->sortBy = ReportSettings::SORT_DURATION;

        $settings->sortOrder = ReportSettings::ORDER_DESC;
        self::assertSame(['Acme', 'Beta', 'Eta', 'Theta', 'Zeta'], array_keys($this->minutes($this->build($settings)->root)));

        $settings->sortOrder = ReportSettings::ORDER_ASC;
        self::assertSame(['Eta', 'Theta', 'Zeta', 'Beta', 'Acme'], array_keys($this->minutes($this->build($settings)->root)));
    }

    public function testSortingUsesRoundedDurations(): void
    {
        // 5 x 10 minutes are more than 45 minutes, but rounded to the hour they are 5 hours against 1
        $customer = $this->data->customer('Many short entries', 'EUR', null);
        $project = $this->data->project('Short', $customer);
        foreach ([9, 10, 11] as $hour) {
            $this->data->entry($this->data->susan, $project, $this->data->development, '2026-03-02 ' . $hour . ':00', 10, 0, 0, true, false);
        }
        $other = $this->data->customer('One long entry', 'EUR', null);
        $this->data->entry($this->data->susan, $this->data->project('Long', $other), $this->data->development, '2026-03-02 14:00', 45, 0, 0, true, false);
        $this->data->flush();

        $settings = $this->settings('2026-03-01', '2026-03-31');
        $settings->groups = ['customer'];
        $settings->sortBy = ReportSettings::SORT_DURATION;
        $settings->sortOrder = ReportSettings::ORDER_DESC;

        self::assertSame(['One long entry' => 45, 'Many short entries' => 30], $this->minutes($this->build($settings)->root));

        $settings->rounding = 60;
        self::assertSame(['Many short entries' => 180, 'One long entry' => 60], $this->minutes($this->build($settings)->root));
    }

    public function testSortingByRevenueWorksWithoutShowingIt(): void
    {
        $settings = $this->settings();
        $settings->groups = ['user'];
        $settings->sortBy = ReportSettings::SORT_REVENUE;
        $settings->sortOrder = ReportSettings::ORDER_DESC;

        // the super admin may see rates, the report just does not show them
        $result = $this->build($settings);
        self::assertFalse($result->hasMoney());
        self::assertSame(['tony_teamlead', 'John Doe', 'Anna Smith'], array_keys($this->minutes($result->root)));
    }

    public function testSortingByRevenueIsNotAppliedWithoutPermissionToSeeRates(): void
    {
        // three entries of john, with a revenue of 150, 0 and 100
        $settings = $this->settings();
        $settings->groups = ['day', 'activity'];
        $settings->sortBy = ReportSettings::SORT_REVENUE;
        $settings->sortOrder = ReportSettings::ORDER_DESC;
        $settings->showRevenue = true;

        // by revenue the 5th of January (150) would come before the 6th (100), for john the order is by date, descending
        $result = $this->build($settings, $this->data->john);
        self::assertTrue($result->moneyHidden);
        self::assertSame(['Tue, Jan 6, 2026', 'Mon, Jan 5, 2026'], array_keys($this->minutes($result->root)));
        // and within the 5th not "Development" (150) before "Meeting" (0), but by name, descending
        self::assertSame(['Meeting', 'Development'], array_keys($this->minutes($this->child($result->root, 'Mon, Jan 5, 2026'))));

        // somebody who may see rates gets the order by revenue: the workshop of the 20th (200) first
        $result = $this->build($settings, $this->data->susan);
        self::assertSame('Tue, Jan 20, 2026', array_key_first($this->minutes($result->root)));
    }

    public function testGroupsAreSortedNaturallyAndWithoutCase(): void
    {
        foreach (['acme 10', 'Acme 2', 'ACME 1', 'Ärger'] as $name) {
            $customer = $this->data->customer($name, 'EUR', null);
            $project = $this->data->project('Project of ' . $name, $customer);
            $this->data->entry($this->data->susan, $project, $this->data->development, '2026-01-15 09:00', 10, 0, 0, true, false);
        }
        $this->data->flush();

        $settings = $this->settings();
        $settings->groups = ['customer'];

        self::assertSame(['Acme', 'ACME 1', 'Acme 2', 'acme 10', 'Beta', 'Ärger'], array_keys($this->minutes($this->build($settings)->root)));
    }

    public function testGroupsWithTheSameNameStaySeparate(): void
    {
        // a second project "Alpha", for the other customer
        $alpha = $this->data->project('Alpha', $this->data->beta);
        $this->data->entry($this->data->susan, $alpha, $this->data->development, '2026-01-15 09:00', 10, 0, 0, true, false);
        $this->data->flush();

        $settings = $this->settings();
        $settings->groups = ['project'];

        $result = $this->build($settings);
        $durations = [];
        foreach ($result->root->children as $child) {
            $durations[] = [$child->label, $child->duration / 60];
        }

        self::assertSame([['Alpha', 155], ['Alpha', 10], ['Apollo', 121], ['Bravo', 150]], $durations);
    }

    public function testPeriodOfTheReport(): void
    {
        $settings = new ReportSettings();

        $settings->dateRange = ReportSettings::RANGE_THIS_MONTH;
        $result = $this->build($settings);
        self::assertSame('2026-02-01 00:00:00', $result->begin->format('Y-m-d H:i:s'));
        self::assertSame('2026-02-28 23:59:59', $result->end->format('Y-m-d H:i:s'));
        self::assertSame([6, 7], $this->entries($settings));

        $settings->dateRange = ReportSettings::RANGE_LAST_MONTH;
        self::assertSame([1, 2, 3, 4, 5], $this->entries($settings));

        $settings->dateRange = ReportSettings::RANGE_THIS_YEAR;
        self::assertSame([1, 2, 3, 4, 5, 6, 7], $this->entries($settings));

        $settings->dateRange = ReportSettings::RANGE_TODAY;
        self::assertSame([], $this->entries($settings));
    }

    public function testAnotherPeriodCanBeRequestedWithoutChangingTheReport(): void
    {
        $settings = $this->settings('2026-01-01', '2026-01-31');

        $result = $this->build($settings, range: ReportSettings::RANGE_THIS_MONTH);
        self::assertSame('2026-02-01', $result->begin->format('Y-m-d'));
        self::assertSame(91 * 60, $result->root->duration);

        $result = $this->build($settings, range: ReportSettings::RANGE_CUSTOM, begin: '2026-01-06', end: '2026-01-12');
        self::assertSame('2026-01-06', $result->begin->format('Y-m-d'));
        self::assertSame('2026-01-12', $result->end->format('Y-m-d'));
        self::assertSame(105 * 60, $result->root->duration);

        // the report itself still is the report for january
        self::assertSame(ReportSettings::RANGE_CUSTOM, $settings->dateRange);
        self::assertSame('2026-01-01', $settings->begin?->format('Y-m-d'));
        self::assertSame(335 * 60, $this->build($settings)->root->duration);
    }

    public function testUnknownPeriodIsIgnored(): void
    {
        $settings = $this->settings('2026-01-01', '2026-01-31');

        $result = $this->build($settings, range: 'all_time', begin: '2020-01-01', end: '2030-01-01');

        self::assertSame('2026-01-01', $result->begin->format('Y-m-d'));
        self::assertSame('2026-01-31', $result->end->format('Y-m-d'));
        self::assertSame(335 * 60, $result->root->duration);
    }

    public function testSteppingThroughPeriods(): void
    {
        $settings = $this->settings('2026-01-01', '2026-01-31');

        $result = $this->build($settings, offset: 1);
        self::assertSame(['2026-02-01', '2026-02-28'], [$result->begin->format('Y-m-d'), $result->end->format('Y-m-d')]);
        self::assertSame(91 * 60, $result->root->duration);

        $result = $this->build($settings, offset: -1);
        self::assertSame(['2025-12-01', '2025-12-31'], [$result->begin->format('Y-m-d'), $result->end->format('Y-m-d')]);
        self::assertTrue($result->isEmpty());

        // stepping also works for a period that was requested for this view only
        $result = $this->build($settings, range: ReportSettings::RANGE_THIS_MONTH, offset: -1);
        self::assertSame(['2026-01-01', '2026-01-31'], [$result->begin->format('Y-m-d'), $result->end->format('Y-m-d')]);
        self::assertSame(335 * 60, $result->root->duration);

        $settings->dateRange = ReportSettings::RANGE_THIS_WEEK;
        $result = $this->build($settings, offset: -5);
        self::assertSame(['2026-01-05', '2026-01-11'], [$result->begin->format('Y-m-d'), $result->end->format('Y-m-d')]);
        self::assertSame(170 * 60, $result->root->duration);
    }

    #[DataProvider('getServerTimezones')]
    public function testEntriesBelongToTheDayTheyWereRecordedOn(string $timezone): void
    {
        // entry 6 started on the 2nd of February at 08:30 in New York, which is the 3rd at 02:30 in Auckland
        // entry 7 started on the 3rd of February at 23:30 in Vienna, which is the 4th at 11:30 in Auckland
        // wherever the viewer lives, they stay on the 2nd and the 3rd
        self::assertSame([6], $this->entries($this->settings('2026-02-02', '2026-02-02'), timezone: $timezone));
        self::assertSame([7], $this->entries($this->settings('2026-02-03', '2026-02-03'), timezone: $timezone));
        self::assertSame([], $this->entries($this->settings('2026-02-04', '2026-02-04'), timezone: $timezone));
        self::assertSame([1, 2, 3, 4, 5], $this->entries($this->settings('2026-01-01', '2026-01-31'), timezone: $timezone));

        $result = $this->build($this->settings('2026-02-03', '2026-02-03'), timezone: $timezone);
        self::assertSame($timezone, $result->begin->getTimezone()->getName());
    }

    public function testDaysOfAReportNeverLieOutsideItsPeriod(): void
    {
        // recorded far east and far west of the viewer, around midnight at both ends of a week
        $data = $this->data;
        $data->entries[10] = $data->entry($data->susan, $data->alpha, $data->development, '2026-03-02 00:10', 30, 0, 0, true, false, [], null, 'Pacific/Kiritimati');
        $data->entries[11] = $data->entry($data->susan, $data->alpha, $data->development, '2026-03-08 23:40', 30, 0, 0, true, false, [], null, 'Pacific/Pago_Pago');
        $data->entries[12] = $data->entry($data->susan, $data->alpha, $data->development, '2026-03-01 23:50', 30, 0, 0, true, false, [], null, 'Pacific/Pago_Pago');
        $data->entries[13] = $data->entry($data->susan, $data->alpha, $data->development, '2026-03-09 00:05', 30, 0, 0, true, false, [], null, 'Pacific/Kiritimati');
        $data->entries[14] = $data->entry($data->susan, $data->alpha, $data->development, '2026-03-05 07:00', 30, 0, 0, true, false, [], null, 'Asia/Tokyo');
        $data->entries[15] = $data->entry($data->susan, $data->alpha, $data->development, '2026-03-05 06:00', 30, 0, 0, true, false, [], null, 'America/New_York');
        $data->flush();

        foreach (['Europe/Vienna', 'Pacific/Kiritimati', 'Pacific/Pago_Pago'] as $timezone) {
            $settings = $this->settings('2026-03-02', '2026-03-08');
            $settings->groups = ['day'];
            $settings->showEntries = true;
            $result = $this->build($settings, timezone: $timezone);

            self::assertSame(['Mon, Mar 2, 2026' => 30, 'Thu, Mar 5, 2026' => 60, 'Sun, Mar 8, 2026' => 30], $this->minutes($result->root), $timezone);
            // within a day the entries are listed by the time that is shown for them
            $thursday = $this->child($result->root, 'Thu, Mar 5, 2026')->entries;
            self::assertSame(['06:00', '07:00'], array_column($thursday, 'from'), $timezone);

            $settings->groups = ['week'];
            self::assertCount(1, $this->build($settings, timezone: $timezone)->root->children, $timezone);
            $settings->groups = ['month'];
            self::assertSame(['March 2026' => 120], $this->minutes($this->build($settings, timezone: $timezone)->root), $timezone);
        }
    }

    // ------------------------------------------------------------------ what a viewer may see

    public function testSuperAdminSeesEverything(): void
    {
        self::assertSame([1, 2, 3, 4, 5, 6, 7], $this->entries($this->settings(), $this->data->susan));
    }

    public function testUserOnlySeesOwnEntries(): void
    {
        $settings = $this->settings();

        // the report asks for all users: everybody gets the part he may see, without a notice
        self::assertSame([1, 2, 3], $this->entries($settings, $this->data->john));
        self::assertFalse($this->build($settings, $this->data->john)->usersRestricted);
    }

    public function testUserDoesNotGetOtherUsersOfAReport(): void
    {
        $settings = $this->settings();

        $settings->users = [$this->data->tony];
        $result = $this->build($settings, $this->data->john);
        self::assertTrue($result->isEmpty());
        self::assertTrue($result->usersRestricted);

        $settings->users = [$this->data->tony, $this->data->john, $this->data->anna];
        self::assertSame([1, 2, 3], $this->entries($settings, $this->data->john));
        self::assertTrue($this->build($settings, $this->data->john)->usersRestricted);

        $settings->users = [$this->data->john];
        self::assertSame([1, 2, 3], $this->entries($settings, $this->data->john));
        self::assertFalse($this->build($settings, $this->data->john)->usersRestricted);
    }

    public function testUserDoesNotGetOtherMembersOfHisTeam(): void
    {
        $settings = $this->settings();
        $settings->teams = [$this->data->blue];

        self::assertSame([1, 2, 3], $this->entries($settings, $this->data->john));
        self::assertTrue($this->build($settings, $this->data->john)->usersRestricted);
    }

    public function testUserDoesNotSeeRates(): void
    {
        $settings = $this->settings();
        $settings->showRevenue = true;
        $settings->showCost = true;
        $settings->showProfit = true;

        $result = $this->build($settings, $this->data->john);

        self::assertTrue($result->moneyHidden);
        self::assertFalse($result->showRevenue);
        self::assertFalse($result->showCost);
        self::assertFalse($result->showProfit);
        self::assertFalse($result->hasMoney());
        // the time is reported as usual
        self::assertSame(170 * 60, $result->root->duration);
    }

    public function testNoNoticeAboutRatesIfTheReportHasNone(): void
    {
        $result = $this->build($this->settings(), $this->data->john);

        self::assertFalse($result->moneyHidden);
        self::assertFalse($result->hasMoney());
    }

    public function testTeamleadSeesHimselfAndHisTeam(): void
    {
        $settings = $this->settings();
        $settings->showRevenue = true;

        self::assertSame([1, 2, 3, 4, 5], $this->entries($settings, $this->data->tony));

        $result = $this->build($settings, $this->data->tony);
        self::assertFalse($result->usersRestricted);
        // teamleads may see rates
        self::assertFalse($result->moneyHidden);
        self::assertTrue($result->showRevenue);
        self::assertSame(540.0, $result->root->revenue);

        $settings->users = [$this->data->john];
        self::assertSame([1, 2, 3], $this->entries($settings, $this->data->tony));
        self::assertFalse($this->build($settings, $this->data->tony)->usersRestricted);

        $settings->users = [$this->data->anna];
        self::assertTrue($this->build($settings, $this->data->tony)->isEmpty());
        self::assertTrue($this->build($settings, $this->data->tony)->usersRestricted);

        $settings->users = [$this->data->anna, $this->data->john];
        self::assertSame([1, 2, 3], $this->entries($settings, $this->data->tony));
        self::assertTrue($this->build($settings, $this->data->tony)->usersRestricted);
    }

    public function testTeamleadDoesNotSeeTeamsHeIsOnlyAMemberOf(): void
    {
        $green = new Team('Green');
        $green->addTeamlead($this->data->anna);
        $green->addUser($this->data->tony);
        $this->getEntityManager()->persist($green);
        $this->getEntityManager()->flush();

        self::assertSame([1, 2, 3, 4, 5], $this->entries($this->settings(), $this->data->tony));
    }

    public function testAdminSeesEverythingIfHeMaySeeAllData(): void
    {
        // Kimai sets this at login, from the permission "view_all_data"
        $this->data->anna->initCanSeeAllData(true);

        self::assertSame([1, 2, 3, 4, 5, 6, 7], $this->entries($this->settings(), $this->data->anna));
    }

    public function testAdminWithoutAccessToAllDataSeesOwnEntries(): void
    {
        $this->data->anna->initCanSeeAllData(false);

        self::assertSame([6, 7], $this->entries($this->settings(), $this->data->anna));
    }

    public function testCustomersOfOtherTeamsAreHiddenLikeInTheTimesheets(): void
    {
        // Beta now belongs to a team that tony is not part of
        $red = new Team('Red');
        $red->addTeamlead($this->data->anna);
        $this->data->beta->addTeam($red);
        $this->getEntityManager()->persist($red);
        $this->getEntityManager()->flush();

        $settings = $this->settings();

        // exactly the entries Kimai shows tony in the timesheet list of his team
        $query = new TimesheetQuery();
        $query->setCurrentUser($this->data->tony);
        $query->setBegin(new \DateTime('2026-01-01 00:00:00', new \DateTimeZone(Scenario::TIMEZONE)));
        $query->setEnd(new \DateTime('2026-02-28 23:59:59', new \DateTimeZone(Scenario::TIMEZONE)));
        $query->setState(TimesheetQuery::STATE_STOPPED);
        $query->addUser($this->data->tony);
        $query->addUser($this->data->john);
        $query->setPageSize(100);
        $kimai = [];
        foreach (self::getContainer()->get(TimesheetRepository::class)->getTimesheetsForQuery($query) as $timesheet) {
            $kimai[] = array_search($timesheet, $this->data->entries, true);
        }
        sort($kimai);

        self::assertSame([1, 2, 3, 4], $kimai, 'Kimai hides the entry for the customer of the other team');
        self::assertSame($kimai, $this->entries($settings, $this->data->tony));

        // the super admin is not restricted by teams
        self::assertSame([1, 2, 3, 4, 5, 6, 7], $this->entries($settings, $this->data->susan));
    }
}
