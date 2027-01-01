<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Tests\Repository;

use App\Entity\Team;
use App\Entity\User;
use App\Tests\KernelTestTrait;
use KimaiPlugin\ReportBuilderBundle\Entity\SavedReport;
use KimaiPlugin\ReportBuilderBundle\Repository\SavedReportRepository;
use KimaiPlugin\ReportBuilderBundle\Tests\Scenario;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[CoversClass(SavedReportRepository::class)]
#[CoversClass(SavedReport::class)]
class SavedReportRepositoryTest extends KernelTestCase
{
    use KernelTestTrait;

    private Scenario $data;
    private SavedReportRepository $sut;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $this->data = Scenario::create($this->getEntityManager());
        $sut = self::getContainer()->get(SavedReportRepository::class);
        self::assertInstanceOf(SavedReportRepository::class, $sut);
        $this->sut = $sut;
    }

    /**
     * @param Team[] $teams
     */
    private function report(User $owner, string $name, string $visibility = SavedReport::VISIBILITY_PRIVATE, array $teams = []): SavedReport
    {
        $report = new SavedReport();
        $report->setOwner($owner);
        $report->setName($name);
        $report->setVisibility($visibility);
        foreach ($teams as $team) {
            $report->addTeam($team);
        }
        $this->sut->save($report);

        return $report;
    }

    private function team(string $name, ?User $teamlead = null, ?User $member = null): Team
    {
        $team = new Team($name);
        if ($teamlead !== null) {
            $team->addTeamlead($teamlead);
        }
        if ($member !== null) {
            $team->addUser($member);
        }
        $this->getEntityManager()->persist($team);
        $this->getEntityManager()->flush();

        return $team;
    }

    /**
     * @return string[]
     */
    private function visible(User $user, bool $all = false): array
    {
        return array_map(static fn (SavedReport $report) => (string) $report->getName(), $this->sut->findVisibleFor($user, $all));
    }

    public function testRepositoryIsTheOneOfDoctrine(): void
    {
        self::assertSame($this->getEntityManager()->getRepository(SavedReport::class), $this->sut);
    }

    public function testSaveAndLoad(): void
    {
        $settings = [
            'dateRange' => 'custom',
            'begin' => '2026-01-01',
            'customers' => [3, 1],
            'groups' => ['user', 'tag'],
            'showEntries' => true,
            'rounding' => 15,
            'nested' => ['a' => ['b' => null]],
            'text' => 'Ümläuts, "quotes", 日本語 and \\ backslashes',
        ];
        $report = new SavedReport();
        $report->setOwner($this->data->john);
        $report->setName('Ümläuts & <tags> 日本語');
        $report->setDescription(str_repeat("Long text\n", 2000));
        $report->setVisibility(SavedReport::VISIBILITY_TEAMS);
        $report->addTeam($this->data->blue);
        $report->setSettings($settings);

        self::assertNull($report->getId());
        $this->sut->save($report);
        $id = $report->getId();
        self::assertNotNull($id);

        $this->getEntityManager()->clear();
        $loaded = $this->sut->find($id);

        self::assertInstanceOf(SavedReport::class, $loaded);
        self::assertNotSame($report, $loaded);
        self::assertSame('Ümläuts & <tags> 日本語', $loaded->getName());
        self::assertSame(20000, \strlen((string) $loaded->getDescription()));
        self::assertSame(SavedReport::VISIBILITY_TEAMS, $loaded->getVisibility());
        self::assertSame($this->data->john->getId(), $loaded->getOwner()?->getId());
        self::assertCount(1, $loaded->getTeams());
        self::assertSame('Blue', $loaded->getTeams()->first()->getName());
        // the settings come back exactly as they were stored, including types
        self::assertEquals($settings, $loaded->getSettings());
        self::assertSame(15, $loaded->getSettings()['rounding']);
        self::assertTrue($loaded->getSettings()['showEntries']);
        self::assertSame([3, 1], $loaded->getSettings()['customers']);
        // the object for the form is not stored
        self::assertNull($loaded->getSettingsModel());
        self::assertEqualsWithDelta(time(), $loaded->getCreatedAt()->getTimestamp(), 120);
        self::assertEqualsWithDelta(time(), $loaded->getModifiedAt()->getTimestamp(), 120);
    }

    public function testUpdate(): void
    {
        $report = $this->report($this->data->john, 'Before', SavedReport::VISIBILITY_TEAMS, [$this->data->blue]);
        $id = $report->getId();

        $report->setName('After');
        $report->setVisibility(SavedReport::VISIBILITY_PRIVATE);
        $report->removeTeam($this->data->blue);
        $this->sut->save($report);
        $this->getEntityManager()->clear();

        $loaded = $this->sut->find($id);
        self::assertSame('After', $loaded?->getName());
        self::assertSame(SavedReport::VISIBILITY_PRIVATE, $loaded?->getVisibility());
        self::assertCount(0, $loaded->getTeams());
        self::assertSame(1, $this->sut->count([]));
    }

    public function testDelete(): void
    {
        $report = $this->report($this->data->john, 'One', SavedReport::VISIBILITY_TEAMS, [$this->data->blue]);
        $other = $this->report($this->data->john, 'Two');
        $id = $report->getId();
        $connection = $this->getEntityManager()->getConnection();
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM kimai2_report_builder_reports_teams'));

        $this->sut->delete($report);
        $this->getEntityManager()->clear();

        self::assertNull($this->sut->find($id));
        self::assertNotNull($this->sut->find($other->getId()));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM kimai2_report_builder_reports_teams'));
        // the team itself is not touched
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM kimai2_teams WHERE name = ?', ['Blue']));
    }

    public function testNameIsRequired(): void
    {
        $report = new SavedReport();
        $report->setOwner($this->data->john);

        $this->expectException(\Doctrine\DBAL\Exception::class);
        $this->sut->save($report);
    }

    public function testFindVisibleFor(): void
    {
        $other = $this->team('Other', $this->data->anna);
        $this->report($this->data->john, 'private john');
        $this->report($this->data->tony, 'private tony');
        $this->report($this->data->tony, 'for all', SavedReport::VISIBILITY_ALL);
        $this->report($this->data->tony, 'team blue', SavedReport::VISIBILITY_TEAMS, [$this->data->blue]);
        $this->report($this->data->anna, 'team other', SavedReport::VISIBILITY_TEAMS, [$other]);
        $this->report($this->data->anna, 'team none', SavedReport::VISIBILITY_TEAMS);
        // a private report never is shared, also if teams are still assigned to it
        $this->report($this->data->anna, 'private with team', SavedReport::VISIBILITY_PRIVATE, [$this->data->blue]);
        $this->getEntityManager()->clear();

        $users = $this->getEntityManager()->getRepository(User::class);
        $john = $users->find($this->data->john->getId());
        $tony = $users->find($this->data->tony->getId());
        $anna = $users->find($this->data->anna->getId());
        $susan = $users->find($this->data->susan->getId());
        self::assertNotNull($john);
        self::assertNotNull($tony);
        self::assertNotNull($anna);
        self::assertNotNull($susan);

        // member of team blue
        self::assertSame(['for all', 'private john', 'team blue'], $this->visible($john));
        // teamlead of team blue
        self::assertSame(['for all', 'private tony', 'team blue'], $this->visible($tony));
        // own reports are always visible, whatever their sharing is
        self::assertSame(['for all', 'private with team', 'team none', 'team other'], $this->visible($anna));
        // no team and no own report
        self::assertSame(['for all'], $this->visible($susan));
        // managers get everything
        self::assertSame(['for all', 'private john', 'private tony', 'private with team', 'team blue', 'team none', 'team other'], $this->visible($susan, true));
        self::assertCount(7, $this->visible($john, true));
    }

    public function testFindVisibleForWithoutReports(): void
    {
        self::assertSame([], $this->sut->findVisibleFor($this->data->john));
        self::assertSame([], $this->sut->findVisibleFor($this->data->john, true));
    }

    public function testReportSharedWithSeveralTeamsIsListedOnce(): void
    {
        $second = $this->team('Second', $this->data->anna, $this->data->john);
        $third = $this->team('Third', $this->data->anna, $this->data->john);
        $this->report($this->data->anna, 'many teams', SavedReport::VISIBILITY_TEAMS, [$this->data->blue, $second, $third]);
        $this->getEntityManager()->clear();

        $john = $this->getEntityManager()->getRepository(User::class)->find($this->data->john->getId());
        self::assertNotNull($john);
        self::assertCount(3, $john->getTeams());

        self::assertSame(['many teams'], $this->visible($john));
    }

    public function testReportsAreSortedByName(): void
    {
        $this->report($this->data->john, 'b');
        $this->report($this->data->john, 'C');
        $this->report($this->data->john, 'a');
        $first = $this->report($this->data->john, 'same');
        $second = $this->report($this->data->john, 'same');

        $reports = $this->sut->findVisibleFor($this->data->john);

        self::assertSame(['a', 'b', 'C', 'same', 'same'], array_map(static fn (SavedReport $report) => $report->getName(), $reports));
        // equal names in the order they were created
        self::assertSame([$first->getId(), $second->getId()], [$reports[3]->getId(), $reports[4]->getId()]);
    }

    public function testDeletingATeamOnlyRemovesTheShare(): void
    {
        $team = $this->team('Temporary', $this->data->anna);
        $report = $this->report($this->data->john, 'Shared', SavedReport::VISIBILITY_TEAMS, [$team, $this->data->blue]);
        $connection = $this->getEntityManager()->getConnection();

        $connection->executeStatement('DELETE FROM kimai2_teams WHERE id = ?', [$team->getId()]);
        $this->getEntityManager()->clear();

        $loaded = $this->sut->find($report->getId());
        self::assertNotNull($loaded);
        self::assertCount(1, $loaded->getTeams());
        self::assertSame('Blue', $loaded->getTeams()->first()->getName());
    }

    public function testDeletingAUserRemovesHisReports(): void
    {
        $user = new User();
        $user->setUserIdentifier('leaving_user');
        $user->setEmail('leaving_user@example.com');
        $user->setPassword('not-a-real-password');
        $this->getEntityManager()->persist($user);
        $this->getEntityManager()->flush();

        $gone = $this->report($user, 'Report of the user', SavedReport::VISIBILITY_TEAMS, [$this->data->blue]);
        $stays = $this->report($this->data->john, 'Report of somebody else');
        $connection = $this->getEntityManager()->getConnection();

        $connection->executeStatement('DELETE FROM kimai2_users WHERE id = ?', [$user->getId()]);
        $this->getEntityManager()->clear();

        self::assertNull($this->sut->find($gone->getId()));
        self::assertNotNull($this->sut->find($stays->getId()));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM kimai2_report_builder_reports_teams'));
    }
}
