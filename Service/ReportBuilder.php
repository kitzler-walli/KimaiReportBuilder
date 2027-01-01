<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Service;

use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\Tag;
use App\Entity\TimesheetMeta;
use App\Entity\User;
use App\Repository\Query\TimesheetQuery;
use App\Repository\TimesheetRepository;
use App\Timesheet\DateTimeFactory;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use KimaiPlugin\ReportBuilderBundle\Model\ReportGroup;
use KimaiPlugin\ReportBuilderBundle\Model\ReportResult;
use KimaiPlugin\ReportBuilderBundle\Model\ReportSettings;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Calculates a report for one viewer.
 *
 * The time entries are selected through Kimai's own timesheet query, so the team restrictions for
 * customers, projects and activities apply exactly as in the timesheet listings. On top of that the
 * viewer only gets the users he may see, and rates only with the matching permission.
 */
final class ReportBuilder
{
    /** above this number the single entries are not listed any more (the totals stay complete) */
    public const MAX_LISTED_ENTRIES = 2000;

    public function __construct(
        private readonly TimesheetRepository $timesheetRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly DateRangeResolver $dateRangeResolver,
        private readonly Security $security,
        private readonly TranslatorInterface $translator,
        private readonly CustomFieldProvider $customFields,
    ) {
    }

    /**
     * @param string|null $rangeOverride one of ReportSettings::RANGES, to look at another period without changing the report
     * @param int $offset steps back (negative) or forward from that period, see DateRangeResolver
     */
    public function build(
        ReportSettings $settings,
        User $viewer,
        DateTimeFactory $dateFactory,
        string $locale,
        ?string $rangeOverride = null,
        ?\DateTimeInterface $beginOverride = null,
        ?\DateTimeInterface $endOverride = null,
        int $offset = 0,
    ): ReportResult {
        if ($rangeOverride !== null && \in_array($rangeOverride, ReportSettings::RANGES, true)) {
            [$begin, $end] = $this->dateRangeResolver->resolve($rangeOverride, $beginOverride, $endOverride, $dateFactory, $offset);
        } else {
            [$begin, $end] = $this->dateRangeResolver->resolve($settings->dateRange, $settings->begin, $settings->end, $dateFactory, $offset);
        }

        $groups = ReportSettings::cleanGroups($settings->groups);
        $canSeeOthers = $this->security->isGranted('view_other_timesheet');
        $canSeeRates = $this->security->isGranted($canSeeOthers ? 'view_rate_other_timesheet' : 'view_rate_own_timesheet');

        $wantsMoney = $settings->showRevenue || $settings->showCost || $settings->showProfit;
        $showRevenue = $canSeeRates && $settings->showRevenue;
        $showCost = $canSeeRates && $settings->showCost;
        $showProfit = $canSeeRates && $settings->showProfit;

        $root = new ReportGroup('total', 'total', '', -1);
        $usersRestricted = false;
        $truncated = false;
        $tagsCountedTwice = false;

        $users = $this->resolveUsers($settings, $viewer, $canSeeOthers, $usersRestricted);

        // null = the viewer may not see any of the requested users, so the report stays empty
        if ($users !== null) {
            $query = new TimesheetQuery();
            $query->setCurrentUser($viewer);
            $query->setState(TimesheetQuery::STATE_STOPPED);

            foreach ($users as $user) {
                $query->addUser($user);
            }

            if ($settings->customers !== []) {
                $query->setCustomers($settings->customers);
            }
            if ($settings->projects !== []) {
                $query->setProjects($settings->projects);
            }
            if ($settings->activities !== []) {
                $query->setActivities($settings->activities);
            }
            foreach ($settings->tags as $tag) {
                $query->addTag($tag);
            }
            if ($settings->billable !== ReportSettings::FILTER_ALL) {
                $query->setBillable($settings->billable === ReportSettings::FILTER_YES);
            }
            if ($settings->exported === ReportSettings::FILTER_YES) {
                $query->setExported(TimesheetQuery::STATE_EXPORTED);
            } elseif ($settings->exported === ReportSettings::FILTER_NO) {
                $query->setExported(TimesheetQuery::STATE_NOT_EXPORTED);
            }

            // the tags of the entries are only needed to group by them or to show them next to listed entries
            $groupByTag = \in_array(ReportSettings::GROUP_TAG, $groups, true);
            $tagMap = ($groupByTag || $settings->showEntries) ? $this->fetchTags($query, $settings, $begin, $end) : [];

            $rows = $this->fetchRows($query, $settings, $begin, $end, $settings->showEntries && $settings->showDescriptions);
            $truncated = $this->aggregate($root, $rows, $groups, $settings, $locale, $showRevenue || $showCost || $showProfit, $canSeeRates, $tagMap, $tagsCountedTwice);
        }

        return new ReportResult(
            $root,
            $begin,
            $end,
            $groups,
            $settings->showEntries && !$truncated,
            $settings->showDescriptions,
            $showRevenue,
            $showCost,
            $showProfit,
            $settings->rounding,
            $wantsMoney && !$canSeeRates,
            $usersRestricted,
            $truncated,
            $tagsCountedTwice,
        );
    }

    /**
     * Which users have to be queried.
     *
     * @return User[]|null empty array = no user filter (viewer sees everything), null = nothing to show
     */
    private function resolveUsers(ReportSettings $settings, User $viewer, bool $canSeeOthers, bool &$restricted): ?array
    {
        $requested = [];
        foreach ($settings->users as $user) {
            $requested[(int) $user->getId()] = $user;
        }
        foreach ($settings->teams as $team) {
            foreach ($team->getUsers() as $user) {
                $requested[(int) $user->getId()] = $user;
            }
        }

        if ($canSeeOthers && $viewer->canSeeAllData()) {
            return array_values($requested);
        }

        // everybody else: himself, and as teamlead the members of his teams
        $allowed = [(int) $viewer->getId() => $viewer];
        if ($canSeeOthers) {
            foreach ($viewer->getTeams() as $team) {
                if ($viewer->isTeamleadOf($team)) {
                    foreach ($team->getUsers() as $user) {
                        $allowed[(int) $user->getId()] = $user;
                    }
                }
            }
        }

        if ($requested === []) {
            // the report asks for "all users": the viewer gets the part he is allowed to see
            return array_values($allowed);
        }

        $visible = array_intersect_key($requested, $allowed);
        $restricted = \count($visible) < \count($requested);

        return $visible === [] ? null : array_values($visible);
    }

    /**
     * Loads the matching time entries as plain rows instead of entities, which keeps reports over long periods cheap.
     *
     * @return iterable<array<string, mixed>>
     */
    private function fetchRows(TimesheetQuery $query, ReportSettings $settings, \DateTimeInterface $begin, \DateTimeInterface $end, bool $withDescription): iterable
    {
        $qb = $this->timesheetRepository->getQueryBuilderForQuery($query);
        $this->restrictToPeriod($qb, $begin, $end);
        $this->restrictToCustomFields($qb, $settings);

        // the repository only joins what its filters need
        $aliases = $qb->getAllAliases();
        if (!\in_array('p', $aliases, true)) {
            $qb->leftJoin('t.project', 'p');
        }

        $qb->resetDQLPart('select');
        $qb->resetDQLPart('orderBy');
        $qb->select(
            't.id AS id',
            'IDENTITY(t.user) AS userId',
            'IDENTITY(t.project) AS projectId',
            'IDENTITY(p.customer) AS customerId',
            'IDENTITY(t.activity) AS activityId',
            't.date AS day',
            't.begin AS beginAt',
            't.end AS endAt',
            't.duration AS duration',
            't.rate AS rate',
            't.internalRate AS internalRate',
            't.billable AS billable',
            't.exported AS exported',
            't.timezone AS timezone'
        );
        if ($withDescription) {
            $qb->addSelect('t.description AS description');
        }
        $qb->orderBy('t.date', 'ASC')->addOrderBy('t.begin', 'ASC')->addOrderBy('t.id', 'ASC');
        $qb->setMaxResults(null);

        return $qb->getQuery()->toIterable([], AbstractQuery::HYDRATE_ARRAY);
    }

    /**
     * A period is a range of calendar days. An entry belongs to the day it was recorded on, in the timezone it
     * was recorded in - the same date Kimai uses for its own reports and the one the report groups by.
     * So an entry can never show up under a day, week or month outside the period, wherever the viewer lives.
     */
    private function restrictToPeriod(QueryBuilder $qb, \DateTimeInterface $begin, \DateTimeInterface $end): void
    {
        $qb->andWhere($qb->expr()->between('t.date', ':rbBegin', ':rbEnd'))
            ->setParameter('rbBegin', $begin->format('Y-m-d'))
            ->setParameter('rbEnd', $end->format('Y-m-d'));
    }

    /**
     * Filters on custom fields of the time entries. Filters for fields that do not exist (any more) are skipped.
     *
     * A yes-no field set to "no" also matches entries where the field was never filled in.
     * All other fields match if their value contains the given text.
     */
    private function restrictToCustomFields(QueryBuilder $qb, ReportSettings $settings): void
    {
        if ($settings->customFields === []) {
            return;
        }

        $defined = $this->customFields->getTimesheetFields();
        $index = 0;
        foreach ($settings->customFields as $name => $value) {
            if (!isset($defined[$name]) || $value === '') {
                continue;
            }

            $alias = 'rbMeta' . $index;
            $nameParameter = 'rbMetaName' . $index;
            $valueParameter = 'rbMetaValue' . $index;
            ++$index;

            $boolean = $defined[$name]['type'] === CustomFieldProvider::TYPE_BOOLEAN;
            if ($boolean && $value !== ReportSettings::FILTER_YES && $value !== ReportSettings::FILTER_NO) {
                continue;
            }

            $subQuery = \sprintf('SELECT %1$s.id FROM %2$s %1$s WHERE %1$s.timesheet = t AND %1$s.name = :%3$s', $alias, TimesheetMeta::class, $nameParameter);
            $qb->setParameter($nameParameter, $name);

            if ($boolean) {
                $exists = $qb->expr()->exists($subQuery . \sprintf(' AND %s.value IN (:%s)', $alias, $valueParameter));
                $qb->andWhere($value === ReportSettings::FILTER_YES ? $exists : $qb->expr()->not($exists));
                $qb->setParameter($valueParameter, ['1', 'true']);
            } else {
                $qb->andWhere($qb->expr()->exists($subQuery . \sprintf(' AND %s.value LIKE :%s', $alias, $valueParameter)));
                $qb->setParameter($valueParameter, '%' . addcslashes($value, '%_\\') . '%');
            }
        }
    }

    /**
     * The tags of all matching time entries, with the same filters and permissions as the entries themselves.
     *
     * @return array<int, int[]> timesheet ID => tag IDs
     */
    private function fetchTags(TimesheetQuery $query, ReportSettings $settings, \DateTimeInterface $begin, \DateTimeInterface $end): array
    {
        $qb = $this->timesheetRepository->getQueryBuilderForQuery($query);
        $this->restrictToPeriod($qb, $begin, $end);
        $this->restrictToCustomFields($qb, $settings);
        $qb->resetDQLPart('select');
        $qb->resetDQLPart('orderBy');
        $qb->select('t.id AS id', 'rbTag.id AS tagId');
        $qb->innerJoin('t.tags', 'rbTag');
        $qb->setMaxResults(null);

        $map = [];
        // not iterable: Doctrine does not allow to iterate over a query that joins a collection
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $map[(int) $row['id']][] = (int) $row['tagId'];
        }

        return $map;
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     * @param string[] $groups
     * @param array<int, int[]> $tagMap
     * @return bool whether the single entries had to be dropped because there are too many
     */
    private function aggregate(ReportGroup $root, iterable $rows, array $groups, ReportSettings $settings, string $locale, bool $withMoney, bool $canSeeRates, array $tagMap, bool &$tagsCountedTwice): bool
    {
        $listEntries = $settings->showEntries;
        $truncated = false;
        $step = $settings->rounding * 60;
        $ids = ['customer' => [], 'project' => [], 'activity' => [], 'user' => [], 'tag' => []];
        /** @var ReportGroup[] $leaves */
        $leaves = [];

        foreach ($rows as $row) {
            $duration = (int) ($row['duration'] ?? 0);
            if ($step > 0 && $duration > 0) {
                $duration = (int) (ceil($duration / $step) * $step);
            }
            $revenue = (float) ($row['rate'] ?? 0.0);
            $cost = (float) ($row['internalRate'] ?? 0.0);
            $customerId = (int) ($row['customerId'] ?? 0);

            foreach (['customer', 'project', 'activity', 'user'] as $type) {
                $ids[$type][(int) ($row[$type . 'Id'] ?? 0)] = true;
            }
            $tagIds = $tagMap[(int) $row['id']] ?? [];
            foreach ($tagIds as $tagId) {
                $ids['tag'][$tagId] = true;
            }

            // an entry normally belongs to exactly one group per level, only tags can put it into several:
            // it is then counted in each of its tag groups, but only once in every level above
            $visited = [$root];
            $current = [$root];
            foreach ($groups as $level => $type) {
                if ($type === ReportSettings::GROUP_TAG) {
                    $keys = $tagIds === [] ? ['0'] : array_map('strval', $tagIds);
                    if (\count($keys) > 1) {
                        $tagsCountedTwice = true;
                    }
                } else {
                    $keys = [$this->groupKey($type, $row)];
                }

                $next = [];
                foreach ($current as $node) {
                    foreach ($keys as $key) {
                        if (!isset($node->children[$key])) {
                            $node->children[$key] = new ReportGroup($type, $key, '', $level);
                        }
                        $next[] = $node->children[$key];
                        $visited[] = $node->children[$key];
                    }
                }
                $current = $next;
            }

            foreach ($visited as $group) {
                $group->duration += $duration;
                $group->revenue += $revenue;
                $group->cost += $cost;
                ++$group->entryCount;
                // the currency is resolved from the customer once all rows are read
                $group->currencies['#' . $customerId] = true;
            }

            if ($listEntries) {
                if ($root->entryCount > self::MAX_LISTED_ENTRIES) {
                    $listEntries = false;
                    $truncated = true;
                    foreach ($leaves as $leaf) {
                        $leaf->entries = [];
                    }
                    $leaves = [];
                } else {
                    $entry = $this->entry($row, $duration, $revenue, $cost, $tagIds);
                    foreach ($current as $node) {
                        $node->entries[] = $entry;
                        $leaves[spl_object_id($node)] = $node;
                    }
                }
            }
        }

        $names = $this->loadNames($ids);
        // sorting by revenue would reveal it to viewers who may not see rates
        $sortBy = $settings->sortBy === ReportSettings::SORT_REVENUE && !$canSeeRates ? ReportSettings::SORT_NAME : $settings->sortBy;
        $this->finish($root, $names, $locale, $withMoney, $sortBy, $settings->sortOrder === ReportSettings::ORDER_DESC);

        return $truncated;
    }

    /**
     * The values of one time entry as they are listed in the report, times in the timezone they were recorded in.
     *
     * @param array<string, mixed> $row
     * @param int[] $tagIds
     * @return array<string, mixed>
     */
    private function entry(array $row, int $duration, float $revenue, float $cost, array $tagIds): array
    {
        $timezone = null;
        if (\is_string($row['timezone'] ?? null) && $row['timezone'] !== '') {
            try {
                $timezone = new \DateTimeZone($row['timezone']);
            } catch (\Exception) {
                // an unknown timezone: the times are shown as they are stored
            }
        }

        $time = static function (mixed $value) use ($timezone): string {
            if (!($value instanceof \DateTimeInterface)) {
                return '';
            }
            $value = \DateTimeImmutable::createFromInterface($value);

            return ($timezone === null ? $value : $value->setTimezone($timezone))->format('H:i');
        };

        $day = $row['day'] ?? null;

        return [
            'id' => (int) $row['id'],
            'day' => $day instanceof \DateTimeInterface ? $day->format('Y-m-d') : '',
            'dayLabel' => '',
            'from' => $time($row['beginAt'] ?? null),
            'to' => $time($row['endAt'] ?? null),
            'userId' => (int) ($row['userId'] ?? 0),
            'customerId' => (int) ($row['customerId'] ?? 0),
            'projectId' => (int) ($row['projectId'] ?? 0),
            'activityId' => (int) ($row['activityId'] ?? 0),
            'user' => '',
            'customer' => '',
            'project' => '',
            'activity' => '',
            'tagIds' => $tagIds,
            'tags' => '',
            'currency' => null,
            'duration' => $duration,
            'revenue' => $revenue,
            'cost' => $cost,
            'billable' => (bool) $row['billable'],
            'exported' => (bool) $row['exported'],
            'description' => \is_string($row['description'] ?? null) ? $row['description'] : '',
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function groupKey(string $type, array $row): string
    {
        $date = $row['day'] ?? null;
        if (!($date instanceof \DateTimeInterface)) {
            $date = ($row['beginAt'] ?? null) instanceof \DateTimeInterface ? $row['beginAt'] : new \DateTimeImmutable('1970-01-01');
        }

        return match ($type) {
            ReportSettings::GROUP_DAY => $date->format('Y-m-d'),
            ReportSettings::GROUP_WEEK => $date->format('o-W'),
            ReportSettings::GROUP_MONTH => $date->format('Y-m'),
            ReportSettings::GROUP_YEAR => $date->format('Y'),
            ReportSettings::GROUP_BILLABLE => ((bool) $row['billable']) ? '1' : '0',
            ReportSettings::GROUP_EXPORTED => ((bool) $row['exported']) ? '1' : '0',
            default => (string) (int) ($row[$type . 'Id'] ?? 0),
        };
    }

    /**
     * Names, colors and currencies of everything that shows up in the report, in a few small queries.
     *
     * @param array<string, array<int, true>> $ids
     * @return array<string, array<int, array{name: string, color: ?string, currency?: ?string}>>
     */
    private function loadNames(array $ids): array
    {
        $names = ['customer' => [], 'project' => [], 'activity' => [], 'user' => [], 'tag' => []];
        $classes = ['customer' => Customer::class, 'project' => Project::class, 'activity' => Activity::class, 'tag' => Tag::class];

        foreach ($classes as $type => $class) {
            $list = array_keys($ids[$type]);
            if ($list === []) {
                continue;
            }
            $select = $type === 'customer' ? 'e.id, e.name, e.color, e.currency' : 'e.id, e.name, e.color';
            $rows = $this->entityManager->createQuery('SELECT ' . $select . ' FROM ' . $class . ' e WHERE e.id IN (:ids)')
                ->setParameter('ids', $list)
                ->getArrayResult();
            foreach ($rows as $row) {
                $names[$type][(int) $row['id']] = [
                    'name' => (string) $row['name'],
                    'color' => $row['color'] ?? null,
                    'currency' => $row['currency'] ?? null,
                ];
            }
        }

        $list = array_keys($ids['user']);
        if ($list !== []) {
            $rows = $this->entityManager->createQuery('SELECT e.id, e.alias, e.username, e.color FROM ' . User::class . ' e WHERE e.id IN (:ids)')
                ->setParameter('ids', $list)
                ->getArrayResult();
            foreach ($rows as $row) {
                $alias = \is_string($row['alias'] ?? null) ? trim($row['alias']) : '';
                $names['user'][(int) $row['id']] = [
                    'name' => $alias !== '' ? $alias : (string) $row['username'],
                    'color' => $row['color'] ?? null,
                ];
            }
        }

        return $names;
    }

    /**
     * Labels, currencies and sorting for the whole tree.
     *
     * @param array<string, array<int, array{name: string, color: ?string, currency?: ?string}>> $names
     */
    private function finish(ReportGroup $group, array $names, string $locale, bool $withMoney, string $sortBy, bool $descending): void
    {
        $currencies = [];
        foreach (array_keys($group->currencies) as $marker) {
            $currency = $names['customer'][(int) substr((string) $marker, 1)]['currency'] ?? null;
            if ($withMoney && \is_string($currency) && $currency !== '') {
                $currencies[$currency] = true;
            }
        }
        $group->currencies = $currencies;

        foreach ($group->entries as $index => $entry) {
            foreach (['user', 'customer', 'project', 'activity'] as $type) {
                $entry[$type] = $names[$type][$entry[$type . 'Id']]['name'] ?? '';
            }
            $tags = [];
            foreach ($entry['tagIds'] as $tagId) {
                if (isset($names['tag'][$tagId])) {
                    $tags[] = $names['tag'][$tagId]['name'];
                }
            }
            sort($tags, SORT_NATURAL | SORT_FLAG_CASE);
            $entry['tags'] = implode(', ', $tags);
            $entry['currency'] = $names['customer'][$entry['customerId']]['currency'] ?? null;
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $entry['day']);
            $entry['dayLabel'] = $date === false ? $entry['day'] : $this->formatDate($date, $locale);
            $group->entries[$index] = $entry;
        }

        // by day and local start time, which is how they are shown (entries can come from different timezones)
        usort($group->entries, static fn (array $a, array $b) => [$a['day'], $a['from'], $a['id']] <=> [$b['day'], $b['from'], $b['id']]);

        foreach ($group->children as $child) {
            $this->label($child, $names, $locale);
            $this->finish($child, $names, $locale, $withMoney, $sortBy, $descending);
        }

        if ($group->children !== []) {
            $this->sort($group, $sortBy, $descending);
        }
    }

    /**
     * Sorts the groups below the given one.
     *
     * The natural order of a level is by name for customers, projects, activities, users and tags, by date for
     * days, weeks, months and years, and "yes" before "no". Sorting by duration or revenue keeps that order
     * for groups with equal values. Entries without tag stay at the end as long as the tags are sorted by name.
     */
    private function sort(ReportGroup $group, string $sortBy, bool $descending): void
    {
        $first = reset($group->children);
        if ($first === false) {
            return;
        }
        $type = $first->type;

        if ($type === ReportSettings::GROUP_TAG || \in_array($type, [ReportSettings::GROUP_CUSTOMER, ReportSettings::GROUP_PROJECT, ReportSettings::GROUP_ACTIVITY, ReportSettings::GROUP_USER], true)) {
            uasort($group->children, static function (ReportGroup $a, ReportGroup $b): int {
                $byName = strnatcasecmp($a->label, $b->label);

                // equal names: the older one first
                return $byName !== 0 ? $byName : (int) $a->key <=> (int) $b->key;
            });
        } elseif (\in_array($type, [ReportSettings::GROUP_BILLABLE, ReportSettings::GROUP_EXPORTED], true)) {
            krsort($group->children, SORT_STRING);
        } else {
            ksort($group->children, SORT_STRING);
        }

        if ($sortBy === ReportSettings::SORT_NAME) {
            if ($descending) {
                $group->children = array_reverse($group->children, true);
            }
            if ($type === ReportSettings::GROUP_TAG && isset($group->children['0'])) {
                $withoutTag = $group->children['0'];
                unset($group->children['0']);
                $group->children['0'] = $withoutTag;
            }

            return;
        }

        $position = array_flip(array_keys($group->children));
        uasort($group->children, static function (ReportGroup $a, ReportGroup $b) use ($sortBy, $descending, $position): int {
            $byValue = $sortBy === ReportSettings::SORT_REVENUE ? $a->revenue <=> $b->revenue : $a->duration <=> $b->duration;
            if ($byValue !== 0) {
                return $descending ? -$byValue : $byValue;
            }

            return $position[$a->key] <=> $position[$b->key];
        });
    }

    /**
     * @param array<string, array<int, array{name: string, color: ?string, currency?: ?string}>> $names
     */
    private function label(ReportGroup $group, array $names, string $locale): void
    {
        switch ($group->type) {
            case ReportSettings::GROUP_DAY:
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $group->key);
                $group->label = $date === false ? $group->key : $this->formatDate($date, $locale, 'EEE, ');
                break;

            case ReportSettings::GROUP_WEEK:
                [$year, $week] = explode('-', $group->key);
                $monday = (new \DateTimeImmutable('today'))->setISODate((int) $year, (int) $week, 1);
                $group->label = \sprintf('%s / %s (%s – %s)', $week, $year, $this->formatDate($monday, $locale), $this->formatDate($monday->modify('+6 days'), $locale));
                break;

            case ReportSettings::GROUP_MONTH:
                // in UTC like the formatter, otherwise the month moves for servers and users east of Greenwich
                $date = \DateTimeImmutable::createFromFormat('!Y-m', $group->key, new \DateTimeZone('UTC'));
                $formatter = new \IntlDateFormatter($locale, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'UTC', null, 'LLLL y');
                $formatted = $date === false ? false : $formatter->format($date);
                $group->label = $formatted === false ? $group->key : $formatted;
                break;

            case ReportSettings::GROUP_YEAR:
            case ReportSettings::GROUP_BILLABLE:
            case ReportSettings::GROUP_EXPORTED:
                // yes/no is translated in the templates
                $group->label = $group->key;
                break;

            case ReportSettings::GROUP_TAG:
                $entry = $names['tag'][(int) $group->key] ?? null;
                $group->label = $group->key === '0' ? $this->translator->trans('report_builder.group.no_tag') : ($entry['name'] ?? ('#' . $group->key));
                $group->color = $entry['color'] ?? null;
                break;

            default:
                $entry = $names[$group->type][(int) $group->key] ?? null;
                $group->label = $entry['name'] ?? ('#' . $group->key);
                $group->color = $entry['color'] ?? null;
        }
    }

    private function formatDate(\DateTimeInterface $date, string $locale, string $prefixPattern = ''): string
    {
        $formatter = new \IntlDateFormatter($locale, \IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE, 'UTC');
        if ($prefixPattern !== '') {
            $formatter->setPattern($prefixPattern . $formatter->getPattern());
        }
        // the dates are calendar days without a timezone, so they are formatted as they are
        $utc = new \DateTimeImmutable($date->format('Y-m-d') . ' 00:00:00', new \DateTimeZone('UTC'));
        $formatted = $formatter->format($utc);

        return $formatted === false ? $date->format('Y-m-d') : $formatted;
    }
}
