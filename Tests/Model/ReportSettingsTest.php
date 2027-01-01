<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Tests\Model;

use KimaiPlugin\ReportBuilderBundle\Model\ReportSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validation;

#[CoversClass(ReportSettings::class)]
class ReportSettingsTest extends TestCase
{
    /**
     * @return array<string, string> property path => message
     */
    private function validate(ReportSettings $settings): array
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $violations = $validator->validate($settings);
        self::assertInstanceOf(ConstraintViolationListInterface::class, $violations);

        $result = [];
        foreach ($violations as $violation) {
            $result[$violation->getPropertyPath()] = (string) $violation->getMessageTemplate();
        }

        return $result;
    }

    public function testDefaults(): void
    {
        $sut = new ReportSettings();

        self::assertSame(ReportSettings::RANGE_THIS_MONTH, $sut->dateRange);
        self::assertNull($sut->begin);
        self::assertNull($sut->end);
        self::assertSame([], $sut->customers);
        self::assertSame([], $sut->projects);
        self::assertSame([], $sut->activities);
        self::assertSame([], $sut->users);
        self::assertSame([], $sut->teams);
        self::assertSame([], $sut->tags);
        self::assertSame([], $sut->customFields);
        self::assertSame(ReportSettings::SORT_NAME, $sut->sortBy);
        self::assertSame(ReportSettings::ORDER_ASC, $sut->sortOrder);
        self::assertSame(ReportSettings::FILTER_ALL, $sut->billable);
        self::assertSame(ReportSettings::FILTER_ALL, $sut->exported);
        self::assertSame([ReportSettings::GROUP_CUSTOMER, ReportSettings::GROUP_PROJECT], $sut->groups);
        self::assertFalse($sut->showEntries);
        self::assertTrue($sut->showDescriptions);
        self::assertFalse($sut->showRevenue);
        self::assertFalse($sut->showCost);
        self::assertFalse($sut->showProfit);
        self::assertSame(0, $sut->rounding);
        self::assertSame(ReportSettings::CHART_BAR, $sut->chart);
        self::assertSame([], $this->validate($sut));
    }

    public function testConstantsAreConsistent(): void
    {
        self::assertCount(13, ReportSettings::RANGES);
        self::assertSame(ReportSettings::RANGES, array_values(array_unique(ReportSettings::RANGES)));
        self::assertCount(11, ReportSettings::GROUPS);
        self::assertSame(ReportSettings::GROUPS, array_values(array_unique(ReportSettings::GROUPS)));
        self::assertContains(0, ReportSettings::ROUNDINGS);
        self::assertSame(4, ReportSettings::MAX_GROUPS);
    }

    /**
     * @return iterable<string, array{0: array<mixed>, 1: string[]}>
     */
    public static function getGroups(): iterable
    {
        yield 'empty' => [[], []];
        yield 'keeps the order' => [['user', 'customer'], ['user', 'customer']];
        yield 'removes repeated levels' => [['user', 'user', 'customer', 'user'], ['user', 'customer']];
        yield 'removes unknown levels' => [['foo', 'customer', 'Customer', ''], ['customer']];
        yield 'removes values that are no strings' => [[null, 1, ['customer'], true, 'day'], ['day']];
        yield 'not more than four levels' => [['customer', 'project', 'activity', 'user', 'tag', 'day'], ['customer', 'project', 'activity', 'user']];
        yield 'gaps do not count as a level' => [[null, 'customer', null, 'project', 'foo', 'activity', 'user', 'tag'], ['customer', 'project', 'activity', 'user']];
        yield 'all time based levels' => [['year', 'month', 'week', 'day'], ['year', 'month', 'week', 'day']];
        yield 'keys are ignored' => [['a' => 'billable', 7 => 'exported'], ['billable', 'exported']];
    }

    /**
     * @param array<mixed> $groups
     * @param string[] $expected
     */
    #[DataProvider('getGroups')]
    public function testCleanGroups(array $groups, array $expected): void
    {
        self::assertSame($expected, ReportSettings::cleanGroups($groups));
    }

    public function testEveryGroupIsAccepted(): void
    {
        foreach (ReportSettings::GROUPS as $group) {
            self::assertSame([$group], ReportSettings::cleanGroups([$group]));
        }
    }

    public function testCustomRangeNeedsBothDates(): void
    {
        $sut = new ReportSettings();
        $sut->dateRange = ReportSettings::RANGE_CUSTOM;

        self::assertSame(
            ['begin' => 'This value should not be blank.', 'end' => 'This value should not be blank.'],
            $this->validate($sut)
        );

        $sut->begin = new \DateTimeImmutable('2026-01-01');
        self::assertSame(['end' => 'This value should not be blank.'], $this->validate($sut));

        $sut->begin = null;
        $sut->end = new \DateTimeImmutable('2026-01-01');
        self::assertSame(['begin' => 'This value should not be blank.'], $this->validate($sut));
    }

    public function testCustomRangeMustNotEndBeforeItStarts(): void
    {
        $sut = new ReportSettings();
        $sut->dateRange = ReportSettings::RANGE_CUSTOM;
        $sut->begin = new \DateTimeImmutable('2026-02-01');
        $sut->end = new \DateTimeImmutable('2026-01-31');

        self::assertSame(['end' => 'End date must not be earlier then start date.'], $this->validate($sut));

        // a single day is a valid period
        $sut->end = new \DateTimeImmutable('2026-02-01');
        self::assertSame([], $this->validate($sut));
    }

    public function testDatesAreOnlyCheckedForCustomRange(): void
    {
        $sut = new ReportSettings();
        $sut->dateRange = ReportSettings::RANGE_LAST_MONTH;
        $sut->begin = new \DateTimeImmutable('2026-02-01');
        $sut->end = new \DateTimeImmutable('2026-01-01');

        self::assertSame([], $this->validate($sut));
    }

    public function testReportNeedsGroupingOrEntries(): void
    {
        $sut = new ReportSettings();
        $sut->groups = [];

        self::assertSame(['groups' => 'report_builder.error.no_grouping'], $this->validate($sut));

        $sut->showEntries = true;
        self::assertSame([], $this->validate($sut));
    }

    /**
     * @return iterable<string, array{0: string, 1: mixed}>
     */
    public static function getInvalidChoices(): iterable
    {
        yield 'dateRange' => ['dateRange', 'next_month'];
        yield 'billable' => ['billable', 'maybe'];
        yield 'exported' => ['exported', '1'];
        yield 'rounding' => ['rounding', 7];
        yield 'chart' => ['chart', 'line'];
        yield 'sortBy' => ['sortBy', 'cost'];
        yield 'sortOrder' => ['sortOrder', 'random'];
    }

    #[DataProvider('getInvalidChoices')]
    public function testInvalidChoices(string $property, mixed $value): void
    {
        $sut = new ReportSettings();
        $sut->{$property} = $value;

        self::assertSame([$property], array_keys($this->validate($sut)));
    }

    public function testAllChoicesAreValid(): void
    {
        foreach (ReportSettings::RANGES as $range) {
            $sut = new ReportSettings();
            $sut->dateRange = $range;
            $sut->begin = new \DateTimeImmutable('2026-01-01');
            $sut->end = new \DateTimeImmutable('2026-01-31');
            self::assertSame([], $this->validate($sut), $range);
        }

        foreach (ReportSettings::ROUNDINGS as $rounding) {
            $sut = new ReportSettings();
            $sut->rounding = $rounding;
            self::assertSame([], $this->validate($sut), (string) $rounding);
        }

        foreach ([ReportSettings::FILTER_ALL, ReportSettings::FILTER_YES, ReportSettings::FILTER_NO] as $filter) {
            $sut = new ReportSettings();
            $sut->billable = $filter;
            $sut->exported = $filter;
            self::assertSame([], $this->validate($sut), $filter);
        }

        foreach ([ReportSettings::SORT_NAME, ReportSettings::SORT_DURATION, ReportSettings::SORT_REVENUE] as $sortBy) {
            foreach ([ReportSettings::ORDER_ASC, ReportSettings::ORDER_DESC] as $order) {
                $sut = new ReportSettings();
                $sut->sortBy = $sortBy;
                $sut->sortOrder = $order;
                self::assertSame([], $this->validate($sut), $sortBy . ' ' . $order);
            }
        }

        foreach ([ReportSettings::CHART_NONE, ReportSettings::CHART_BAR, ReportSettings::CHART_PIE] as $chart) {
            $sut = new ReportSettings();
            $sut->chart = $chart;
            self::assertSame([], $this->validate($sut), $chart);
        }
    }
}
