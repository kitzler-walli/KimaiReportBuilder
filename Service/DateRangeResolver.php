<?php

namespace KimaiPlugin\ReportBuilderBundle\Service;

use App\Timesheet\DateTimeFactory;
use KimaiPlugin\ReportBuilderBundle\Model\ReportSettings;

/**
 * Turns a date range setting ("last month") into concrete begin and end dates, in the timezone
 * and with the week start of the viewing user.
 */
final class DateRangeResolver
{
    /**
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable} begin (00:00:00) and end (23:59:59)
     */
    public function resolve(string $range, ?\DateTimeInterface $begin, ?\DateTimeInterface $end, DateTimeFactory $factory): array
    {
        $today = $factory->create('today');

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
                if ($begin !== null && $end !== null) {
                    // stored as plain dates: take the calendar day, not the instant
                    $from = $today->setDate((int) $begin->format('Y'), (int) $begin->format('n'), (int) $begin->format('j'));
                    $to = $today->setDate((int) $end->format('Y'), (int) $end->format('n'), (int) $end->format('j'));
                    if ($from > $to) {
                        [$from, $to] = [$to, $from];
                    }

                    return $this->days($factory, $from, $to);
                }
                break;
        }

        // "this month" is also the fallback for unknown or incomplete settings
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
