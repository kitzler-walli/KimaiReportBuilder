<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Service;

use App\Timesheet\DateTimeFactory;
use KimaiPlugin\ReportBuilderBundle\Model\ReportSettings;
use Psr\Clock\ClockInterface;

/**
 * Turns a date range setting ("last month") into concrete begin and end dates, in the timezone
 * and with the week start of the viewing user.
 */
final class DateRangeResolver
{
    public function __construct(private readonly ?ClockInterface $clock = null)
    {
    }

    /**
     * @param int $offset moves the period: -1 is the period before, 1 the one after (a month for "this month",
     *                    a week for "this week", the own length for fixed dates, ...)
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable} begin (00:00:00) and end (23:59:59)
     */
    public function resolve(string $range, ?\DateTimeInterface $begin, ?\DateTimeInterface $end, DateTimeFactory $factory, int $offset = 0): array
    {
        $known = \in_array($range, ReportSettings::RANGES, true);
        $complete = $range !== ReportSettings::RANGE_CUSTOM || ($begin !== null && $end !== null);
        if (!$known || !$complete) {
            // unknown or incomplete settings are shown, and stepped through, as "this month"
            $range = ReportSettings::RANGE_THIS_MONTH;
        }

        [$from, $to] = $this->resolveBase($range, $begin, $end, $factory);

        if ($offset === 0) {
            return [$from, $to];
        }

        return $this->shift($range, $from, $to, $offset);
    }

    /**
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    private function shift(string $range, \DateTimeImmutable $from, \DateTimeImmutable $to, int $offset): array
    {
        $months = match ($range) {
            ReportSettings::RANGE_THIS_MONTH, ReportSettings::RANGE_LAST_MONTH => 1,
            ReportSettings::RANGE_THIS_QUARTER, ReportSettings::RANGE_LAST_QUARTER => 3,
            ReportSettings::RANGE_THIS_YEAR, ReportSettings::RANGE_LAST_YEAR => 12,
            default => 0,
        };

        // fixed dates that cover whole calendar months are moved month by month as well
        if ($months === 0 && $range === ReportSettings::RANGE_CUSTOM
            && $from->format('j') === '1' && $to->format('j') === $to->format('t')) {
            $months = ((int) $to->format('Y') - (int) $from->format('Y')) * 12 + (int) $to->format('n') - (int) $from->format('n') + 1;
        }

        if ($months > 0) {
            // calculated from the first day of a month, so there is no overflow at the end of short months
            $first = $from->setDate((int) $from->format('Y'), (int) $from->format('n') + $months * $offset, 1);
            $last = $first->setDate((int) $first->format('Y'), (int) $first->format('n') + $months, 0);

            return [$first->setTime(0, 0, 0), $last->setTime(23, 59, 59)];
        }

        // everything else is moved by its own length in days
        $days = (int) $from->setTime(0, 0, 0)->diff($to->setTime(0, 0, 0))->days + 1;
        $move = \sprintf('%+d days', $days * $offset);

        return [$from->modify($move)->setTime(0, 0, 0), $to->modify($move)->setTime(23, 59, 59)];
    }

    /**
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    private function resolveBase(string $range, ?\DateTimeInterface $begin, ?\DateTimeInterface $end, DateTimeFactory $factory): array
    {
        $today = $this->clock === null
            ? $factory->create('today')
            : \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($factory->getTimezone())->setTime(0, 0, 0);

        switch ($range) {
            case ReportSettings::RANGE_TODAY:
                return $this->days($factory, $today, $today);

            case ReportSettings::RANGE_YESTERDAY:
                $day = $today->modify('-1 day');

                return $this->days($factory, $day, $day);

            case ReportSettings::RANGE_THIS_WEEK:
                return $this->days($factory, $factory->getStartOfWeek($today), $factory->getEndOfWeek($today));

            case ReportSettings::RANGE_LAST_WEEK:
                $day = $today->modify('-7 days');

                return $this->days($factory, $factory->getStartOfWeek($day), $factory->getEndOfWeek($day));

            case ReportSettings::RANGE_LAST_MONTH:
                $day = $today->modify('first day of last month');

                return $this->days($factory, $day, $day->modify('last day of this month'));

            case ReportSettings::RANGE_THIS_QUARTER:
            case ReportSettings::RANGE_LAST_QUARTER:
                $month = (int) $today->format('n');
                $first = $today->setDate((int) $today->format('Y'), $month - (($month - 1) % 3), 1);
                if ($range === ReportSettings::RANGE_LAST_QUARTER) {
                    $first = $first->modify('-3 months');
                }

                return $this->days($factory, $first, $first->modify('+2 months')->modify('last day of this month'));

            case ReportSettings::RANGE_THIS_YEAR:
            case ReportSettings::RANGE_LAST_YEAR:
                $year = (int) $today->format('Y') - ($range === ReportSettings::RANGE_LAST_YEAR ? 1 : 0);

                return $this->days($factory, $today->setDate($year, 1, 1), $today->setDate($year, 12, 31));

            case ReportSettings::RANGE_LAST_7_DAYS:
                return $this->days($factory, $today->modify('-6 days'), $today);

            case ReportSettings::RANGE_LAST_30_DAYS:
                return $this->days($factory, $today->modify('-29 days'), $today);

            case ReportSettings::RANGE_CUSTOM:
                // resolve() only passes complete periods
                \assert($begin !== null && $end !== null);
                // stored as plain dates: take the calendar day, not the instant
                $from = $today->setDate((int) $begin->format('Y'), (int) $begin->format('n'), (int) $begin->format('j'));
                $to = $today->setDate((int) $end->format('Y'), (int) $end->format('n'), (int) $end->format('j'));
                if ($from > $to) {
                    [$from, $to] = [$to, $from];
                }

                return $this->days($factory, $from, $to);
        }

        // "this month"
        $first = $today->modify('first day of this month');

        return $this->days($factory, $first, $first->modify('last day of this month'));
    }

    /**
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    private function days(DateTimeFactory $factory, \DateTimeInterface $begin, \DateTimeInterface $end): array
    {
        $timezone = $factory->getTimezone();

        return [
            \DateTimeImmutable::createFromInterface($begin)->setTimezone($timezone)->setTime(0, 0, 0),
            \DateTimeImmutable::createFromInterface($end)->setTimezone($timezone)->setTime(23, 59, 59),
        ];
    }
}
