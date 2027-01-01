<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Model;

use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\Tag;
use App\Entity\Team;
use App\Entity\User;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Everything that defines a report: which data, how it is grouped and what is displayed.
 */
final class ReportSettings
{
    public const RANGE_TODAY = 'today';
    public const RANGE_YESTERDAY = 'yesterday';
    public const RANGE_THIS_WEEK = 'this_week';
    public const RANGE_LAST_WEEK = 'last_week';
    public const RANGE_THIS_MONTH = 'this_month';
    public const RANGE_LAST_MONTH = 'last_month';
    public const RANGE_THIS_QUARTER = 'this_quarter';
    public const RANGE_LAST_QUARTER = 'last_quarter';
    public const RANGE_THIS_YEAR = 'this_year';
    public const RANGE_LAST_YEAR = 'last_year';
    public const RANGE_LAST_7_DAYS = 'last_7_days';
    public const RANGE_LAST_30_DAYS = 'last_30_days';
    public const RANGE_CUSTOM = 'custom';

    public const RANGES = [
        self::RANGE_TODAY, self::RANGE_YESTERDAY, self::RANGE_THIS_WEEK, self::RANGE_LAST_WEEK,
        self::RANGE_THIS_MONTH, self::RANGE_LAST_MONTH, self::RANGE_THIS_QUARTER, self::RANGE_LAST_QUARTER,
        self::RANGE_THIS_YEAR, self::RANGE_LAST_YEAR, self::RANGE_LAST_7_DAYS, self::RANGE_LAST_30_DAYS,
        self::RANGE_CUSTOM,
    ];

    public const GROUP_CUSTOMER = 'customer';
    public const GROUP_PROJECT = 'project';
    public const GROUP_ACTIVITY = 'activity';
    public const GROUP_USER = 'user';
    public const GROUP_TAG = 'tag';
    public const GROUP_DAY = 'day';
    public const GROUP_WEEK = 'week';
    public const GROUP_MONTH = 'month';
    public const GROUP_YEAR = 'year';
    public const GROUP_BILLABLE = 'billable';
    public const GROUP_EXPORTED = 'exported';

    public const GROUPS = [
        self::GROUP_CUSTOMER, self::GROUP_PROJECT, self::GROUP_ACTIVITY, self::GROUP_USER, self::GROUP_TAG,
        self::GROUP_DAY, self::GROUP_WEEK, self::GROUP_MONTH, self::GROUP_YEAR,
        self::GROUP_BILLABLE, self::GROUP_EXPORTED,
    ];

    public const MAX_GROUPS = 4;

    public const FILTER_ALL = 'all';
    public const FILTER_YES = 'yes';
    public const FILTER_NO = 'no';

    public const CHART_NONE = 'none';
    public const CHART_BAR = 'bar';
    public const CHART_PIE = 'pie';

    public const ROUNDINGS = [0, 1, 5, 6, 10, 15, 30, 60];

    public const SORT_NAME = 'name';
    public const SORT_DURATION = 'duration';
    public const SORT_REVENUE = 'revenue';

    public const ORDER_ASC = 'asc';
    public const ORDER_DESC = 'desc';

    #[Assert\Choice(choices: self::RANGES)]
    public string $dateRange = self::RANGE_THIS_MONTH;
    public ?\DateTimeInterface $begin = null;
    public ?\DateTimeInterface $end = null;

    /** @var Customer[] */
    public array $customers = [];
    /** @var Project[] */
    public array $projects = [];
    /** @var Activity[] */
    public array $activities = [];
    /** @var User[] */
    public array $users = [];
    /** @var Team[] */
    public array $teams = [];
    /** @var Tag[] entries that have at least one of these tags */
    public array $tags = [];

    /**
     * Filters on custom fields of the time entries: field name => "yes" / "no" for yes-no fields,
     * a text the value has to contain for all other fields.
     *
     * @var array<string, string>
     */
    public array $customFields = [];

    #[Assert\Choice(choices: [self::FILTER_ALL, self::FILTER_YES, self::FILTER_NO])]
    public string $billable = self::FILTER_ALL;
    #[Assert\Choice(choices: [self::FILTER_ALL, self::FILTER_YES, self::FILTER_NO])]
    public string $exported = self::FILTER_ALL;

    /**
     * Ordered grouping levels, the first one is the outermost.
     *
     * @var string[]
     */
    public array $groups = [self::GROUP_CUSTOMER, self::GROUP_PROJECT];

    /**
     * How the groups of every level are sorted. "name" is the natural order of a level:
     * alphabetical for customers, projects, activities, users and tags, chronological for days, weeks, months and years.
     */
    #[Assert\Choice(choices: [self::SORT_NAME, self::SORT_DURATION, self::SORT_REVENUE])]
    public string $sortBy = self::SORT_NAME;
    #[Assert\Choice(choices: [self::ORDER_ASC, self::ORDER_DESC])]
    public string $sortOrder = self::ORDER_ASC;

    /** list every single time entry below the innermost group */
    public bool $showEntries = false;
    public bool $showDescriptions = true;
    public bool $showRevenue = false;
    public bool $showCost = false;
    public bool $showProfit = false;

    /** round every entry up to this number of minutes, 0 = no rounding */
    #[Assert\Choice(choices: self::ROUNDINGS)]
    public int $rounding = 0;

    #[Assert\Choice(choices: [self::CHART_NONE, self::CHART_BAR, self::CHART_PIE])]
    public string $chart = self::CHART_BAR;

    /**
     * Removes empty, unknown and repeated levels and keeps the order.
     *
     * @param array<mixed> $groups
     * @return string[]
     */
    public static function cleanGroups(array $groups): array
    {
        $clean = [];
        foreach ($groups as $group) {
            if (\is_string($group) && \in_array($group, self::GROUPS, true) && !\in_array($group, $clean, true)) {
                $clean[] = $group;
            }
        }

        return \array_slice($clean, 0, self::MAX_GROUPS);
    }

    #[Assert\Callback]
    public function validate(ExecutionContextInterface $context): void
    {
        if ($this->dateRange === self::RANGE_CUSTOM) {
            if ($this->begin === null) {
                $context->buildViolation('This value should not be blank.')->atPath('begin')->addViolation();
            }
            if ($this->end === null) {
                $context->buildViolation('This value should not be blank.')->atPath('end')->addViolation();
            }
            if ($this->begin !== null && $this->end !== null && $this->begin > $this->end) {
                $context->buildViolation('End date must not be earlier then start date.')->atPath('end')->addViolation();
            }
        }

        if ($this->groups === [] && !$this->showEntries) {
            $context->buildViolation('report_builder.error.no_grouping')->atPath('groups')->addViolation();
        }
    }
}
