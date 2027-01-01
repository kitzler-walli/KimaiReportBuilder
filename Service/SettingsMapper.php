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
use App\Entity\Team;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use KimaiPlugin\ReportBuilderBundle\Model\ReportSettings;

/**
 * Converts report settings between the object used in forms and the plain array stored in the database.
 */
final class SettingsMapper
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(ReportSettings $settings): array
    {
        $custom = $settings->dateRange === ReportSettings::RANGE_CUSTOM;

        return [
            'dateRange' => $settings->dateRange,
            'begin' => $custom ? $settings->begin?->format('Y-m-d') : null,
            'end' => $custom ? $settings->end?->format('Y-m-d') : null,
            'customers' => $this->ids($settings->customers),
            'projects' => $this->ids($settings->projects),
            'activities' => $this->ids($settings->activities),
            'users' => $this->ids($settings->users),
            'teams' => $this->ids($settings->teams),
            'tags' => $this->ids($settings->tags),
            'customFields' => self::cleanCustomFields($settings->customFields),
            'billable' => $settings->billable,
            'exported' => $settings->exported,
            'groups' => ReportSettings::cleanGroups($settings->groups),
            'sortBy' => $settings->sortBy,
            'sortOrder' => $settings->sortOrder,
            'showEntries' => $settings->showEntries,
            'showDescriptions' => $settings->showDescriptions,
            'showRevenue' => $settings->showRevenue,
            'showCost' => $settings->showCost,
            'showProfit' => $settings->showProfit,
            'rounding' => $settings->rounding,
            'chart' => $settings->chart,
        ];
    }

    /**
     * Unknown or broken values fall back to the defaults, entities that were deleted in the meantime are skipped.
     *
     * @param array<string, mixed> $data
     */
    public function fromArray(array $data): ReportSettings
    {
        $settings = new ReportSettings();

        $settings->dateRange = $this->choice($data['dateRange'] ?? null, ReportSettings::RANGES, $settings->dateRange);
        $settings->begin = $this->date($data['begin'] ?? null);
        $settings->end = $this->date($data['end'] ?? null);

        $settings->customers = $this->entities(Customer::class, $data['customers'] ?? []);
        $settings->projects = $this->entities(Project::class, $data['projects'] ?? []);
        $settings->activities = $this->entities(Activity::class, $data['activities'] ?? []);
        $settings->users = $this->entities(User::class, $data['users'] ?? []);
        $settings->teams = $this->entities(Team::class, $data['teams'] ?? []);
        $settings->tags = $this->entities(Tag::class, $data['tags'] ?? []);
        $settings->customFields = self::cleanCustomFields($data['customFields'] ?? []);

        $filter = [ReportSettings::FILTER_ALL, ReportSettings::FILTER_YES, ReportSettings::FILTER_NO];
        $settings->billable = $this->choice($data['billable'] ?? null, $filter, ReportSettings::FILTER_ALL);
        $settings->exported = $this->choice($data['exported'] ?? null, $filter, ReportSettings::FILTER_ALL);

        if (\array_key_exists('groups', $data) && \is_array($data['groups'])) {
            $settings->groups = ReportSettings::cleanGroups($data['groups']);
        }

        $settings->sortBy = $this->choice(
            $data['sortBy'] ?? null,
            [ReportSettings::SORT_NAME, ReportSettings::SORT_DURATION, ReportSettings::SORT_REVENUE],
            ReportSettings::SORT_NAME
        );
        $settings->sortOrder = $this->choice($data['sortOrder'] ?? null, [ReportSettings::ORDER_ASC, ReportSettings::ORDER_DESC], ReportSettings::ORDER_ASC);

        $settings->showEntries = (bool) ($data['showEntries'] ?? $settings->showEntries);
        $settings->showDescriptions = (bool) ($data['showDescriptions'] ?? $settings->showDescriptions);
        $settings->showRevenue = (bool) ($data['showRevenue'] ?? $settings->showRevenue);
        $settings->showCost = (bool) ($data['showCost'] ?? $settings->showCost);
        $settings->showProfit = (bool) ($data['showProfit'] ?? $settings->showProfit);

        $rounding = $data['rounding'] ?? 0;
        $settings->rounding = \is_int($rounding) && \in_array($rounding, ReportSettings::ROUNDINGS, true) ? $rounding : 0;
        $settings->chart = $this->choice(
            $data['chart'] ?? null,
            [ReportSettings::CHART_NONE, ReportSettings::CHART_BAR, ReportSettings::CHART_PIE],
            $settings->chart
        );

        return $settings;
    }

    /**
     * Keeps the filters that have a field name and a value.
     *
     * @return array<string, string>
     */
    public static function cleanCustomFields(mixed $filters): array
    {
        if (!\is_array($filters)) {
            return [];
        }

        $clean = [];
        foreach ($filters as $name => $value) {
            if (!\is_string($name) || $name === '' || !\is_string($value)) {
                continue;
            }
            $value = mb_substr(trim($value), 0, 200);
            if ($value !== '') {
                $clean[$name] = $value;
            }
        }

        return \array_slice($clean, 0, 20, true);
    }

    /**
     * @param array<object> $entities
     * @return int[]
     */
    private function ids(array $entities): array
    {
        $ids = [];
        foreach ($entities as $entity) {
            if (method_exists($entity, 'getId') && $entity->getId() !== null) {
                $ids[] = (int) $entity->getId();
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T[]
     */
    private function entities(string $class, mixed $ids): array
    {
        if (!\is_array($ids)) {
            return [];
        }

        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($id) => is_numeric($id) ? (int) $id : 0, $ids),
            static fn (int $id) => $id > 0
        )));

        if ($ids === []) {
            return [];
        }

        return $this->entityManager->getRepository($class)->findBy(['id' => $ids]);
    }

    /**
     * @param string[] $allowed
     */
    private function choice(mixed $value, array $allowed, string $default): string
    {
        return \is_string($value) && \in_array($value, $allowed, true) ? $value : $default;
    }

    private function date(mixed $value): ?\DateTimeImmutable
    {
        if (!\is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date === false ? null : $date;
    }
}
