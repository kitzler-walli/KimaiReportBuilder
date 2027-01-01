<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Tests\Service;

use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\Tag;
use App\Entity\Team;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use KimaiPlugin\ReportBuilderBundle\Model\ReportSettings;
use KimaiPlugin\ReportBuilderBundle\Service\SettingsMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SettingsMapper::class)]
class SettingsMapperTest extends TestCase
{
    /** @var array<int, array{0: string, 1: int[]}> the lookups that were sent to the database */
    private array $lookups = [];

    /**
     * An entity manager whose repositories "find" every requested ID, except the ones listed as deleted.
     *
     * @param int[] $deleted
     */
    private function sut(array $deleted = []): SettingsMapper
    {
        $this->lookups = [];
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(function (string $class) use ($deleted) {
            $repository = $this->createMock(EntityRepository::class);
            $repository->method('findBy')->willReturnCallback(function (array $criteria) use ($class, $deleted) {
                $this->lookups[] = [$class, $criteria['id']];
                $result = [];
                foreach ($criteria['id'] as $id) {
                    if (!\in_array($id, $deleted, true)) {
                        $result[] = self::entity($class, $id);
                    }
                }

                return $result;
            });

            return $repository;
        });

        return new SettingsMapper($em);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private static function entity(string $class, ?int $id): object
    {
        $entity = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        if ($id !== null) {
            (new \ReflectionProperty($class, 'id'))->setValue($entity, $id);
        }

        return $entity;
    }

    /**
     * @param object[] $entities
     * @return array<int|null>
     */
    private static function ids(array $entities): array
    {
        return array_map(static fn (object $entity) => $entity->getId(), $entities); // @phpstan-ignore method.notFound
    }

    public function testDefaultsToArray(): void
    {
        self::assertSame([
            'dateRange' => 'this_month',
            'begin' => null,
            'end' => null,
            'customers' => [],
            'projects' => [],
            'activities' => [],
            'users' => [],
            'teams' => [],
            'tags' => [],
            'customFields' => [],
            'billable' => 'all',
            'exported' => 'all',
            'groups' => ['customer', 'project'],
            'sortBy' => 'name',
            'sortOrder' => 'asc',
            'showEntries' => false,
            'showDescriptions' => true,
            'showRevenue' => false,
            'showCost' => false,
            'showProfit' => false,
            'rounding' => 0,
            'chart' => 'bar',
        ], $this->sut()->toArray(new ReportSettings()));
    }

    public function testToArray(): void
    {
        $settings = new ReportSettings();
        $settings->dateRange = ReportSettings::RANGE_CUSTOM;
        $settings->begin = new \DateTimeImmutable('2026-01-05 13:14:15');
        $settings->end = new \DateTimeImmutable('2026-02-06 23:59:59');
        $settings->customers = [self::entity(Customer::class, 3), self::entity(Customer::class, 1)];
        $settings->projects = [self::entity(Project::class, 7)];
        $settings->activities = [self::entity(Activity::class, 9), self::entity(Activity::class, 9)];
        $settings->users = [self::entity(User::class, 2), self::entity(User::class, null)];
        $settings->teams = [self::entity(Team::class, 4)];
        $settings->tags = [self::entity(Tag::class, 5), self::entity(Tag::class, 6)];
        $settings->customFields = ['extra_charge' => 'yes', 'ticket' => '  ABC  ', 'empty' => ''];
        $settings->billable = ReportSettings::FILTER_YES;
        $settings->exported = ReportSettings::FILTER_NO;
        $settings->groups = ['user', 'foo', 'user', 'tag'];
        $settings->sortBy = ReportSettings::SORT_DURATION;
        $settings->sortOrder = ReportSettings::ORDER_DESC;
        $settings->showEntries = true;
        $settings->showDescriptions = false;
        $settings->showRevenue = true;
        $settings->showCost = true;
        $settings->showProfit = true;
        $settings->rounding = 15;
        $settings->chart = ReportSettings::CHART_PIE;

        $data = $this->sut()->toArray($settings);

        self::assertSame([
            'dateRange' => 'custom',
            'begin' => '2026-01-05',
            'end' => '2026-02-06',
            'customers' => [3, 1],
            'projects' => [7],
            // every ID only once, entities that were never saved are skipped
            'activities' => [9],
            'users' => [2],
            'teams' => [4],
            'tags' => [5, 6],
            // trimmed, filters without value are dropped
            'customFields' => ['extra_charge' => 'yes', 'ticket' => 'ABC'],
            'billable' => 'yes',
            'exported' => 'no',
            'groups' => ['user', 'tag'],
            'sortBy' => 'duration',
            'sortOrder' => 'desc',
            'showEntries' => true,
            'showDescriptions' => false,
            'showRevenue' => true,
            'showCost' => true,
            'showProfit' => true,
            'rounding' => 15,
            'chart' => 'pie',
        ], $data);

        // everything can be stored as JSON and comes back unchanged
        self::assertSame($data, json_decode((string) json_encode($data), true));
    }

    public function testDatesAreOnlyStoredForCustomRange(): void
    {
        $settings = new ReportSettings();
        $settings->dateRange = ReportSettings::RANGE_LAST_MONTH;
        $settings->begin = new \DateTimeImmutable('2026-01-05');
        $settings->end = new \DateTimeImmutable('2026-02-06');

        $data = $this->sut()->toArray($settings);

        self::assertNull($data['begin']);
        self::assertNull($data['end']);
    }

    public function testEmptyArrayGivesDefaults(): void
    {
        $sut = $this->sut();

        self::assertEquals(new ReportSettings(), $sut->fromArray([]));
        self::assertSame([], $this->lookups, 'Nothing has to be loaded for empty filters');
    }

    public function testFromArray(): void
    {
        $settings = $this->sut()->fromArray([
            'dateRange' => 'custom',
            'begin' => '2026-01-05',
            'end' => '2026-02-06',
            'customers' => [3, 1],
            'projects' => [7],
            'activities' => [9],
            'users' => [2],
            'teams' => [4],
            'tags' => [5, 6],
            'billable' => 'yes',
            'exported' => 'no',
            'groups' => ['user', 'tag'],
            'showEntries' => true,
            'showDescriptions' => false,
            'showRevenue' => true,
            'showCost' => true,
            'showProfit' => true,
            'rounding' => 15,
            'chart' => 'pie',
        ]);

        self::assertSame('custom', $settings->dateRange);
        self::assertSame('2026-01-05 00:00:00', $settings->begin?->format('Y-m-d H:i:s'));
        self::assertSame('2026-02-06 00:00:00', $settings->end?->format('Y-m-d H:i:s'));
        self::assertSame([3, 1], self::ids($settings->customers));
        self::assertContainsOnlyInstancesOf(Customer::class, $settings->customers);
        self::assertSame([7], self::ids($settings->projects));
        self::assertContainsOnlyInstancesOf(Project::class, $settings->projects);
        self::assertSame([9], self::ids($settings->activities));
        self::assertContainsOnlyInstancesOf(Activity::class, $settings->activities);
        self::assertSame([2], self::ids($settings->users));
        self::assertContainsOnlyInstancesOf(User::class, $settings->users);
        self::assertSame([4], self::ids($settings->teams));
        self::assertContainsOnlyInstancesOf(Team::class, $settings->teams);
        self::assertSame([5, 6], self::ids($settings->tags));
        self::assertContainsOnlyInstancesOf(Tag::class, $settings->tags);
        self::assertSame('yes', $settings->billable);
        self::assertSame('no', $settings->exported);
        self::assertSame(['user', 'tag'], $settings->groups);
        self::assertTrue($settings->showEntries);
        self::assertFalse($settings->showDescriptions);
        self::assertTrue($settings->showRevenue);
        self::assertTrue($settings->showCost);
        self::assertTrue($settings->showProfit);
        self::assertSame(15, $settings->rounding);
        self::assertSame('pie', $settings->chart);

        self::assertSame([
            [Customer::class, [3, 1]],
            [Project::class, [7]],
            [Activity::class, [9]],
            [User::class, [2]],
            [Team::class, [4]],
            [Tag::class, [5, 6]],
        ], $this->lookups);
    }

    public function testRoundTrip(): void
    {
        $sut = $this->sut();
        $data = [
            'dateRange' => 'custom',
            'begin' => '2026-01-05',
            'end' => '2026-02-06',
            'customers' => [3, 1],
            'projects' => [7],
            'activities' => [9],
            'users' => [2],
            'teams' => [4],
            'tags' => [5, 6],
            'customFields' => ['extra_charge' => 'no', 'ticket' => 'ABC-1'],
            'billable' => 'yes',
            'exported' => 'no',
            'groups' => ['user', 'tag', 'month', 'day'],
            'sortBy' => 'revenue',
            'sortOrder' => 'desc',
            'showEntries' => true,
            'showDescriptions' => false,
            'showRevenue' => true,
            'showCost' => false,
            'showProfit' => true,
            'rounding' => 30,
            'chart' => 'none',
        ];

        self::assertSame($data, $sut->toArray($sut->fromArray($data)));
        self::assertSame($sut->toArray(new ReportSettings()), $sut->toArray($sut->fromArray($sut->toArray(new ReportSettings()))));
    }

    public function testDeletedEntitiesAreSkipped(): void
    {
        $settings = $this->sut([3, 7])->fromArray(['customers' => [3, 1], 'projects' => [7], 'tags' => [5]]);

        self::assertSame([1], self::ids($settings->customers));
        self::assertSame([], $settings->projects);
        self::assertSame([5], self::ids($settings->tags));
    }

    public function testBrokenIdsAreIgnored(): void
    {
        $sut = $this->sut();
        $settings = $sut->fromArray([
            'customers' => ['3', 3, 'abc', null, 0, '0', -0, -7, '-8', 1.0, [5], 3, '1 OR 1=1', true],
            'projects' => 'all',
            'activities' => null,
            'users' => 12,
            'teams' => [],
            'tags' => ['x'],
        ]);

        self::assertSame([3, 1], self::ids($settings->customers));
        self::assertSame([], $settings->projects);
        self::assertSame([], $settings->activities);
        self::assertSame([], $settings->users);
        self::assertSame([], $settings->teams);
        self::assertSame([], $settings->tags);
        // only clean, unique integers reach the database
        self::assertSame([[Customer::class, [3, 1]]], $this->lookups);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string, 2: mixed}>
     */
    public static function getBrokenValues(): iterable
    {
        yield 'unknown range' => [['dateRange' => 'next_month'], 'dateRange', 'this_month'];
        yield 'range is no string' => [['dateRange' => ['custom']], 'dateRange', 'this_month'];
        yield 'unknown billable' => [['billable' => 'maybe'], 'billable', 'all'];
        yield 'billable as boolean' => [['billable' => true], 'billable', 'all'];
        yield 'unknown exported' => [['exported' => 1], 'exported', 'all'];
        yield 'unknown chart' => [['chart' => 'line'], 'chart', 'bar'];
        yield 'unknown sorting' => [['sortBy' => 'cost'], 'sortBy', 'name'];
        yield 'sorting is no text' => [['sortBy' => 1], 'sortBy', 'name'];
        yield 'unknown order' => [['sortOrder' => 'DESC'], 'sortOrder', 'asc'];
        yield 'order is null' => [['sortOrder' => null], 'sortOrder', 'asc'];
        yield 'sorting is restored' => [['sortBy' => 'duration'], 'sortBy', 'duration'];
        yield 'order is restored' => [['sortOrder' => 'desc'], 'sortOrder', 'desc'];
        yield 'chart is null' => [['chart' => null], 'chart', 'bar'];
        yield 'unknown rounding' => [['rounding' => 7], 'rounding', 0];
        yield 'rounding as string' => [['rounding' => '15'], 'rounding', 0];
        yield 'negative rounding' => [['rounding' => -15], 'rounding', 0];
        yield 'rounding is null' => [['rounding' => null], 'rounding', 0];
        yield 'groups is no list' => [['groups' => 'customer'], 'groups', ['customer', 'project']];
        yield 'groups is null' => [['groups' => null], 'groups', ['customer', 'project']];
        yield 'groups are cleaned' => [['groups' => ['foo', 'day', 'day', 5]], 'groups', ['day']];
        yield 'no grouping is kept' => [['groups' => []], 'groups', []];
        yield 'only unknown groups means no grouping' => [['groups' => ['foo']], 'groups', []];
        yield 'begin in another format' => [['begin' => '05.01.2026'], 'begin', null];
        yield 'begin with time' => [['begin' => '2026-01-05 10:00:00'], 'begin', null];
        yield 'begin is no string' => [['begin' => 20260105], 'begin', null];
        yield 'end is empty' => [['end' => ''], 'end', null];
        yield 'flags are cast: entries' => [['showEntries' => 1], 'showEntries', true];
        yield 'flags are cast: descriptions' => [['showDescriptions' => 0], 'showDescriptions', false];
        yield 'flags are cast: revenue' => [['showRevenue' => 'yes'], 'showRevenue', true];
        yield 'flags are cast: cost' => [['showCost' => ''], 'showCost', false];
        yield 'missing flag keeps the default' => [['showEntries' => true], 'showDescriptions', true];
        yield 'null flag keeps the default' => [['showDescriptions' => null], 'showDescriptions', true];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('getBrokenValues')]
    public function testBrokenValuesFallBackToDefaults(array $data, string $property, mixed $expected): void
    {
        $settings = $this->sut()->fromArray($data);

        self::assertSame($expected, $settings->{$property});
    }

    /**
     * @return iterable<string, array{0: mixed, 1: array<string, string>}>
     */
    public static function getCustomFields(): iterable
    {
        yield 'valid' => [['extra_charge' => 'yes', 'ticket' => 'ABC'], ['extra_charge' => 'yes', 'ticket' => 'ABC']];
        yield 'missing' => [null, []];
        yield 'no list' => ['extra_charge=yes', []];
        yield 'empty and blank values' => [['a' => '', 'b' => '   ', 'c' => 'x'], ['c' => 'x']];
        yield 'values are trimmed' => [['a' => '  x y  '], ['a' => 'x y']];
        yield 'values that are no text' => [['a' => 1, 'b' => true, 'c' => ['x'], 'd' => null, 'e' => 'ok'], ['e' => 'ok']];
        yield 'fields without name' => [['yes', 'no', '' => 'x', 'named' => 'y'], ['named' => 'y']];
        yield 'long values are cut' => [['a' => str_repeat('ä', 300)], ['a' => str_repeat('ä', 200)]];
    }

    /**
     * @param array<string, string> $expected
     */
    #[DataProvider('getCustomFields')]
    public function testCustomFieldFilters(mixed $stored, array $expected): void
    {
        $sut = $this->sut();

        self::assertSame($expected, $sut->fromArray(['customFields' => $stored])->customFields);
        self::assertSame($expected, SettingsMapper::cleanCustomFields($stored));
    }

    public function testNotMoreThanTwentyCustomFieldFilters(): void
    {
        $filters = [];
        for ($i = 1; $i <= 30; ++$i) {
            $filters['field' . $i] = 'x';
        }

        $clean = SettingsMapper::cleanCustomFields($filters);

        self::assertCount(20, $clean);
        self::assertSame('field1', array_key_first($clean));
    }

    public function testEveryKnownValueIsRestored(): void
    {
        $sut = $this->sut();

        foreach (ReportSettings::RANGES as $range) {
            self::assertSame($range, $sut->fromArray(['dateRange' => $range])->dateRange);
        }
        foreach (ReportSettings::ROUNDINGS as $rounding) {
            self::assertSame($rounding, $sut->fromArray(['rounding' => $rounding])->rounding);
        }
        foreach (ReportSettings::GROUPS as $group) {
            self::assertSame([$group], $sut->fromArray(['groups' => [$group]])->groups);
        }
        foreach (['all', 'yes', 'no'] as $filter) {
            self::assertSame($filter, $sut->fromArray(['billable' => $filter])->billable);
            self::assertSame($filter, $sut->fromArray(['exported' => $filter])->exported);
        }
        foreach (['none', 'bar', 'pie'] as $chart) {
            self::assertSame($chart, $sut->fromArray(['chart' => $chart])->chart);
        }
    }

    public function testSettingsFromAnOlderVersionWithoutTags(): void
    {
        // reports that were saved before the tag filter existed
        $settings = $this->sut()->fromArray(['dateRange' => 'last_month', 'groups' => ['user'], 'customers' => [1]]);

        self::assertSame([], $settings->tags);
        self::assertSame('last_month', $settings->dateRange);
        self::assertSame(['user'], $settings->groups);
    }
}
