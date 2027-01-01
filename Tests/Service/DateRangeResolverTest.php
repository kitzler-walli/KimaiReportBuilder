<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Tests\Service;

use App\Timesheet\DateTimeFactory;
use KimaiPlugin\ReportBuilderBundle\Model\ReportSettings;
use KimaiPlugin\ReportBuilderBundle\Service\DateRangeResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(DateRangeResolver::class)]
class DateRangeResolverTest extends TestCase
{
    private const FORMAT = 'Y-m-d H:i:s';

    /**
     * @return array{0: string, 1: string}
     */
    private function resolve(
        string $now,
        string $range,
        int $offset = 0,
        ?string $begin = null,
        ?string $end = null,
        string $timezone = 'Europe/Vienna',
        bool $sunday = false,
    ): array {
        $zone = new \DateTimeZone($timezone);
        $sut = new DateRangeResolver(new MockClock(new \DateTimeImmutable($now, $zone)));
        $factory = new DateTimeFactory($zone, $sunday);

        [$from, $to] = $sut->resolve(
            $range,
            $begin === null ? null : new \DateTimeImmutable($begin, new \DateTimeZone('UTC')),
            $end === null ? null : new \DateTimeImmutable($end, new \DateTimeZone('UTC')),
            $factory,
            $offset
        );

        self::assertSame($timezone, $from->getTimezone()->getName());
        self::assertSame($timezone, $to->getTimezone()->getName());
        self::assertSame('00:00:00', $from->format('H:i:s'), 'A period starts at midnight');
        self::assertSame('23:59:59', $to->format('H:i:s'), 'A period ends one second before midnight');
        self::assertLessThan($to, $from);

        return [$from->format('Y-m-d'), $to->format('Y-m-d')];
    }

    /**
     * Thursday, 14th of May 2026.
     *
     * @return iterable<string, array{0: string, 1: string, 2: string}>
     */
    public static function getRanges(): iterable
    {
        yield 'today' => [ReportSettings::RANGE_TODAY, '2026-05-14', '2026-05-14'];
        yield 'yesterday' => [ReportSettings::RANGE_YESTERDAY, '2026-05-13', '2026-05-13'];
        yield 'this week' => [ReportSettings::RANGE_THIS_WEEK, '2026-05-11', '2026-05-17'];
        yield 'last week' => [ReportSettings::RANGE_LAST_WEEK, '2026-05-04', '2026-05-10'];
        yield 'this month' => [ReportSettings::RANGE_THIS_MONTH, '2026-05-01', '2026-05-31'];
        yield 'last month' => [ReportSettings::RANGE_LAST_MONTH, '2026-04-01', '2026-04-30'];
        yield 'this quarter' => [ReportSettings::RANGE_THIS_QUARTER, '2026-04-01', '2026-06-30'];
        yield 'last quarter' => [ReportSettings::RANGE_LAST_QUARTER, '2026-01-01', '2026-03-31'];
        yield 'this year' => [ReportSettings::RANGE_THIS_YEAR, '2026-01-01', '2026-12-31'];
        yield 'last year' => [ReportSettings::RANGE_LAST_YEAR, '2025-01-01', '2025-12-31'];
        yield 'last 7 days' => [ReportSettings::RANGE_LAST_7_DAYS, '2026-05-08', '2026-05-14'];
        yield 'last 30 days' => [ReportSettings::RANGE_LAST_30_DAYS, '2026-04-15', '2026-05-14'];
        yield 'unknown range is this month' => ['foo', '2026-05-01', '2026-05-31'];
        yield 'custom without dates is this month' => [ReportSettings::RANGE_CUSTOM, '2026-05-01', '2026-05-31'];
    }

    #[DataProvider('getRanges')]
    public function testRanges(string $range, string $begin, string $end): void
    {
        self::assertSame([$begin, $end], $this->resolve('2026-05-14 10:30:00', $range));
    }

    public function testEveryRangeIsKnown(): void
    {
        $tested = array_column(iterator_to_array(self::getRanges(), false), 0);
        foreach (ReportSettings::RANGES as $range) {
            self::assertContains($range, $tested, 'Missing test for range: ' . $range);
        }
    }

    public function testWeekStartsOnSundayIfTheUserWantsIt(): void
    {
        self::assertSame(['2026-05-10', '2026-05-16'], $this->resolve('2026-05-14 10:30:00', ReportSettings::RANGE_THIS_WEEK, sunday: true));
        self::assertSame(['2026-05-03', '2026-05-09'], $this->resolve('2026-05-14 10:30:00', ReportSettings::RANGE_LAST_WEEK, sunday: true));
        // on a sunday the new week has already started
        self::assertSame(['2026-05-17', '2026-05-23'], $this->resolve('2026-05-17 08:00:00', ReportSettings::RANGE_THIS_WEEK, sunday: true));
        self::assertSame(['2026-05-11', '2026-05-17'], $this->resolve('2026-05-17 08:00:00', ReportSettings::RANGE_THIS_WEEK));
    }

    public function testWeekAcrossTheTurnOfTheYear(): void
    {
        self::assertSame(['2026-12-28', '2027-01-03'], $this->resolve('2027-01-01 09:00:00', ReportSettings::RANGE_THIS_WEEK));
        self::assertSame(['2026-12-21', '2026-12-27'], $this->resolve('2027-01-01 09:00:00', ReportSettings::RANGE_LAST_WEEK));
    }

    public function testMonthsAtTheTurnOfTheYear(): void
    {
        self::assertSame(['2025-12-01', '2025-12-31'], $this->resolve('2026-01-15 09:00:00', ReportSettings::RANGE_LAST_MONTH));
        self::assertSame(['2025-10-01', '2025-12-31'], $this->resolve('2026-01-15 09:00:00', ReportSettings::RANGE_LAST_QUARTER));
        self::assertSame(['2026-10-01', '2026-12-31'], $this->resolve('2026-12-31 23:00:00', ReportSettings::RANGE_THIS_QUARTER));
    }

    public function testLastMonthOnTheLastDayOfALongMonth(): void
    {
        // the 31st has no counterpart in february
        self::assertSame(['2026-02-01', '2026-02-28'], $this->resolve('2026-03-31 12:00:00', ReportSettings::RANGE_LAST_MONTH));
        self::assertSame(['2028-02-01', '2028-02-29'], $this->resolve('2028-03-31 12:00:00', ReportSettings::RANGE_LAST_MONTH));
    }

    /**
     * @return iterable<string, array{0: int, 1: string, 2: string, 3: string}>
     */
    public static function getQuarters(): iterable
    {
        yield 'january' => [1, '2026-01-01', '2026-03-31', '2025-10-01'];
        yield 'march' => [3, '2026-01-01', '2026-03-31', '2025-10-01'];
        yield 'april' => [4, '2026-04-01', '2026-06-30', '2026-01-01'];
        yield 'june' => [6, '2026-04-01', '2026-06-30', '2026-01-01'];
        yield 'july' => [7, '2026-07-01', '2026-09-30', '2026-04-01'];
        yield 'september' => [9, '2026-07-01', '2026-09-30', '2026-04-01'];
        yield 'october' => [10, '2026-10-01', '2026-12-31', '2026-07-01'];
        yield 'december' => [12, '2026-10-01', '2026-12-31', '2026-07-01'];
    }

    #[DataProvider('getQuarters')]
    public function testQuarters(int $month, string $begin, string $end, string $lastBegin): void
    {
        $now = \sprintf('2026-%02d-15 12:00:00', $month);

        self::assertSame([$begin, $end], $this->resolve($now, ReportSettings::RANGE_THIS_QUARTER));
        self::assertSame($lastBegin, $this->resolve($now, ReportSettings::RANGE_LAST_QUARTER)[0]);
    }

    public function testCustomRange(): void
    {
        self::assertSame(
            ['2026-02-10', '2026-02-20'],
            $this->resolve('2026-05-14 10:30:00', ReportSettings::RANGE_CUSTOM, 0, '2026-02-10', '2026-02-20')
        );
        // a single day
        self::assertSame(
            ['2026-02-10', '2026-02-10'],
            $this->resolve('2026-05-14 10:30:00', ReportSettings::RANGE_CUSTOM, 0, '2026-02-10', '2026-02-10')
        );
        // mixed up dates are put in order
        self::assertSame(
            ['2026-02-10', '2026-02-20'],
            $this->resolve('2026-05-14 10:30:00', ReportSettings::RANGE_CUSTOM, 0, '2026-02-20', '2026-02-10')
        );
        // only one date: falls back to this month
        self::assertSame(
            ['2026-05-01', '2026-05-31'],
            $this->resolve('2026-05-14 10:30:00', ReportSettings::RANGE_CUSTOM, 0, '2026-02-10', null)
        );
    }

    public function testCustomRangeUsesTheCalendarDayInEveryTimezone(): void
    {
        // the dates are stored without timezone, they must not move by a day for users far away from UTC
        foreach (['Pacific/Auckland', 'America/Los_Angeles', 'Pacific/Kiritimati', 'Pacific/Tahiti', 'UTC'] as $timezone) {
            self::assertSame(
                ['2026-02-10', '2026-02-20'],
                $this->resolve('2026-05-14 10:30:00', ReportSettings::RANGE_CUSTOM, 0, '2026-02-10', '2026-02-20', $timezone),
                $timezone
            );
        }
    }

    public function testDatesGivenForOtherRangesAreIgnored(): void
    {
        self::assertSame(
            ['2026-04-01', '2026-04-30'],
            $this->resolve('2026-05-14 10:30:00', ReportSettings::RANGE_LAST_MONTH, 0, '2020-01-01', '2020-01-31')
        );
    }

    public function testTodayDependsOnTheTimezoneOfTheUser(): void
    {
        // the same instant: still the 31st of May in Los Angeles, already the 1st of June in Auckland
        $sut = new DateRangeResolver(new MockClock(new \DateTimeImmutable('2026-05-31 23:30:00', new \DateTimeZone('UTC'))));

        [$from, $to] = $sut->resolve(ReportSettings::RANGE_THIS_MONTH, null, null, new DateTimeFactory(new \DateTimeZone('America/Los_Angeles')));
        self::assertSame('2026-05-01 00:00:00', $from->format(self::FORMAT));
        self::assertSame('2026-05-31 23:59:59', $to->format(self::FORMAT));

        [$from, $to] = $sut->resolve(ReportSettings::RANGE_THIS_MONTH, null, null, new DateTimeFactory(new \DateTimeZone('Pacific/Auckland')));
        self::assertSame('2026-06-01 00:00:00', $from->format(self::FORMAT));
        self::assertSame('2026-06-30 23:59:59', $to->format(self::FORMAT));

        [$from] = $sut->resolve(ReportSettings::RANGE_TODAY, null, null, new DateTimeFactory(new \DateTimeZone('Pacific/Auckland')));
        self::assertSame('2026-06-01', $from->format('Y-m-d'));
        [$from] = $sut->resolve(ReportSettings::RANGE_TODAY, null, null, new DateTimeFactory(new \DateTimeZone('America/Los_Angeles')));
        self::assertSame('2026-05-31', $from->format('Y-m-d'));
    }

    public function testWithoutClockTheCurrentDateIsUsed(): void
    {
        $zone = new \DateTimeZone('Europe/Vienna');
        $sut = new DateRangeResolver();

        $before = new \DateTimeImmutable('today', $zone);
        [$from, $to] = $sut->resolve(ReportSettings::RANGE_TODAY, null, null, new DateTimeFactory($zone));
        $after = new \DateTimeImmutable('today', $zone);

        // both dates are compared, in case the test runs exactly at midnight
        self::assertContains($from->format('Y-m-d'), [$before->format('Y-m-d'), $after->format('Y-m-d')]);
        self::assertSame($from->format('Y-m-d'), $to->format('Y-m-d'));
        self::assertSame('00:00:00', $from->format('H:i:s'));
        self::assertSame('23:59:59', $to->format('H:i:s'));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: int, 3: string, 4: string}>
     */
    public static function getSteps(): iterable
    {
        $now = '2026-05-14 10:30:00';

        yield 'no step' => [$now, ReportSettings::RANGE_THIS_MONTH, 0, '2026-05-01', '2026-05-31'];
        yield 'month back' => [$now, ReportSettings::RANGE_THIS_MONTH, -1, '2026-04-01', '2026-04-30'];
        yield 'two months back' => [$now, ReportSettings::RANGE_THIS_MONTH, -2, '2026-03-01', '2026-03-31'];
        yield 'to february' => [$now, ReportSettings::RANGE_THIS_MONTH, -3, '2026-02-01', '2026-02-28'];
        yield 'month forward' => [$now, ReportSettings::RANGE_THIS_MONTH, 1, '2026-06-01', '2026-06-30'];
        yield 'months into last year' => [$now, ReportSettings::RANGE_THIS_MONTH, -5, '2025-12-01', '2025-12-31'];
        yield 'months into next year' => [$now, ReportSettings::RANGE_THIS_MONTH, 8, '2027-01-01', '2027-01-31'];
        yield 'many months' => [$now, ReportSettings::RANGE_THIS_MONTH, -27, '2024-02-01', '2024-02-29'];
        yield 'last month back' => [$now, ReportSettings::RANGE_LAST_MONTH, -1, '2026-03-01', '2026-03-31'];
        yield 'last month forward is this month' => [$now, ReportSettings::RANGE_LAST_MONTH, 1, '2026-05-01', '2026-05-31'];

        yield 'from the 31st to a short month' => ['2026-01-31 12:00:00', ReportSettings::RANGE_THIS_MONTH, 1, '2026-02-01', '2026-02-28'];
        yield 'from the 31st to a 30 day month' => ['2026-03-31 12:00:00', ReportSettings::RANGE_THIS_MONTH, 1, '2026-04-01', '2026-04-30'];
        yield 'from the 31st back to february' => ['2026-03-31 12:00:00', ReportSettings::RANGE_THIS_MONTH, -1, '2026-02-01', '2026-02-28'];
        yield 'leap year' => ['2028-01-31 12:00:00', ReportSettings::RANGE_THIS_MONTH, 1, '2028-02-01', '2028-02-29'];
        yield 'leap day back a year' => ['2028-02-29 12:00:00', ReportSettings::RANGE_THIS_MONTH, -12, '2027-02-01', '2027-02-28'];

        yield 'quarter back' => [$now, ReportSettings::RANGE_THIS_QUARTER, -1, '2026-01-01', '2026-03-31'];
        yield 'two quarters back' => [$now, ReportSettings::RANGE_THIS_QUARTER, -2, '2025-10-01', '2025-12-31'];
        yield 'quarter forward' => [$now, ReportSettings::RANGE_THIS_QUARTER, 1, '2026-07-01', '2026-09-30'];
        yield 'last quarter back' => [$now, ReportSettings::RANGE_LAST_QUARTER, -1, '2025-10-01', '2025-12-31'];

        yield 'year back' => [$now, ReportSettings::RANGE_THIS_YEAR, -1, '2025-01-01', '2025-12-31'];
        yield 'to a leap year' => [$now, ReportSettings::RANGE_THIS_YEAR, 2, '2028-01-01', '2028-12-31'];
        yield 'last year back' => [$now, ReportSettings::RANGE_LAST_YEAR, -1, '2024-01-01', '2024-12-31'];

        yield 'week back' => [$now, ReportSettings::RANGE_THIS_WEEK, -1, '2026-05-04', '2026-05-10'];
        yield 'week forward' => [$now, ReportSettings::RANGE_THIS_WEEK, 1, '2026-05-18', '2026-05-24'];
        yield 'last week back' => [$now, ReportSettings::RANGE_LAST_WEEK, -1, '2026-04-27', '2026-05-03'];
        yield 'weeks over the turn of the year' => ['2027-01-06 09:00:00', ReportSettings::RANGE_THIS_WEEK, -1, '2026-12-28', '2027-01-03'];
        yield 'weeks into last year' => ['2027-01-06 09:00:00', ReportSettings::RANGE_THIS_WEEK, -2, '2026-12-21', '2026-12-27'];
        yield 'a year of weeks' => [$now, ReportSettings::RANGE_THIS_WEEK, -52, '2025-05-12', '2025-05-18'];

        yield 'day back' => [$now, ReportSettings::RANGE_TODAY, -1, '2026-05-13', '2026-05-13'];
        yield 'day forward' => [$now, ReportSettings::RANGE_TODAY, 1, '2026-05-15', '2026-05-15'];
        yield 'yesterday back' => [$now, ReportSettings::RANGE_YESTERDAY, -1, '2026-05-12', '2026-05-12'];
        yield 'day over the end of the month' => ['2026-03-01 08:00:00', ReportSettings::RANGE_TODAY, -1, '2026-02-28', '2026-02-28'];

        yield '7 days back' => [$now, ReportSettings::RANGE_LAST_7_DAYS, -1, '2026-05-01', '2026-05-07'];
        yield '7 days forward' => [$now, ReportSettings::RANGE_LAST_7_DAYS, 1, '2026-05-15', '2026-05-21'];
        yield '30 days back' => [$now, ReportSettings::RANGE_LAST_30_DAYS, -1, '2026-03-16', '2026-04-14'];
        yield '30 days twice back' => [$now, ReportSettings::RANGE_LAST_30_DAYS, -2, '2026-02-14', '2026-03-15'];

        yield 'unknown range steps like this month' => [$now, 'foo', -1, '2026-04-01', '2026-04-30'];
        yield 'custom range without dates steps like this month' => [$now, ReportSettings::RANGE_CUSTOM, -2, '2026-03-01', '2026-03-31'];
    }

    #[DataProvider('getSteps')]
    public function testSteps(string $now, string $range, int $offset, string $begin, string $end): void
    {
        self::assertSame([$begin, $end], $this->resolve($now, $range, $offset));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: int, 3: string, 4: string}>
     */
    public static function getCustomSteps(): iterable
    {
        yield 'one whole month back' => ['2026-03-01', '2026-03-31', -1, '2026-02-01', '2026-02-28'];
        yield 'one whole month forward' => ['2026-01-01', '2026-01-31', 1, '2026-02-01', '2026-02-28'];
        yield 'february forward' => ['2026-02-01', '2026-02-28', 1, '2026-03-01', '2026-03-31'];
        yield 'leap february back a year' => ['2028-02-01', '2028-02-29', -12, '2027-02-01', '2027-02-28'];
        yield 'three whole months back' => ['2026-01-01', '2026-03-31', -1, '2025-10-01', '2025-12-31'];
        yield 'three whole months forward' => ['2026-01-01', '2026-03-31', 2, '2026-07-01', '2026-09-30'];
        yield 'half a year' => ['2026-07-01', '2026-12-31', 1, '2027-01-01', '2027-06-30'];
        yield 'whole year' => ['2026-01-01', '2026-12-31', -1, '2025-01-01', '2025-12-31'];
        yield 'over two years' => ['2025-11-01', '2026-02-28', -1, '2025-07-01', '2025-10-31'];
        yield 'ten days back' => ['2026-02-10', '2026-02-19', -1, '2026-01-31', '2026-02-09'];
        yield 'ten days forward' => ['2026-02-10', '2026-02-19', 1, '2026-02-20', '2026-03-01'];
        yield 'single day' => ['2026-02-10', '2026-02-10', 3, '2026-02-13', '2026-02-13'];
        yield 'from the first, but not to the end of a month' => ['2026-02-01', '2026-02-27', 1, '2026-02-28', '2026-03-26'];
        yield 'to the end, but not from the first of a month' => ['2026-02-02', '2026-02-28', -1, '2026-01-06', '2026-02-01'];
        yield 'mixed up dates' => ['2026-03-31', '2026-03-01', -1, '2026-02-01', '2026-02-28'];
    }

    #[DataProvider('getCustomSteps')]
    public function testCustomSteps(string $begin, string $end, int $offset, string $expectedBegin, string $expectedEnd): void
    {
        self::assertSame(
            [$expectedBegin, $expectedEnd],
            $this->resolve('2026-05-14 10:30:00', ReportSettings::RANGE_CUSTOM, $offset, $begin, $end)
        );
    }

    public function testStepsAreSeamless(): void
    {
        // walking back period by period must neither skip nor repeat a day
        $ranges = [
            ReportSettings::RANGE_TODAY, ReportSettings::RANGE_THIS_WEEK, ReportSettings::RANGE_THIS_MONTH,
            ReportSettings::RANGE_THIS_QUARTER, ReportSettings::RANGE_THIS_YEAR,
            ReportSettings::RANGE_LAST_7_DAYS, ReportSettings::RANGE_LAST_30_DAYS,
        ];

        foreach ($ranges as $range) {
            foreach (['Europe/Vienna', 'America/New_York', 'Australia/Sydney'] as $timezone) {
                $previousBegin = null;
                for ($offset = 6; $offset >= -30; --$offset) {
                    [$begin, $end] = $this->resolve('2026-05-14 10:30:00', $range, $offset, null, null, $timezone);
                    if ($previousBegin !== null) {
                        $dayAfter = (new \DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d');
                        self::assertSame($previousBegin, $dayAfter, \sprintf('%s in %s at step %d', $range, $timezone, $offset));
                    }
                    $previousBegin = $begin;
                }
            }
        }
    }

    public function testStepsOverDaylightSavingTime(): void
    {
        // the clocks in Vienna change on 29th of March and 25th of October 2026
        self::assertSame(['2026-03-23', '2026-03-29'], $this->resolve('2026-03-31 09:00:00', ReportSettings::RANGE_THIS_WEEK, -1));
        self::assertSame(['2026-03-30', '2026-04-05'], $this->resolve('2026-03-25 09:00:00', ReportSettings::RANGE_THIS_WEEK, 1));
        self::assertSame(['2026-10-19', '2026-10-25'], $this->resolve('2026-10-28 09:00:00', ReportSettings::RANGE_THIS_WEEK, -1));
        self::assertSame(['2026-03-29', '2026-03-29'], $this->resolve('2026-03-30 09:00:00', ReportSettings::RANGE_TODAY, -1));
        self::assertSame(['2026-10-25', '2026-10-25'], $this->resolve('2026-10-26 00:30:00', ReportSettings::RANGE_TODAY, -1));
        self::assertSame(['2026-03-23', '2026-03-29'], $this->resolve('2026-04-05 23:00:00', ReportSettings::RANGE_LAST_7_DAYS, -1));
    }
}
