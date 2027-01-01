<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Tests\Entity;

use App\Entity\Team;
use App\Entity\User;
use KimaiPlugin\ReportBuilderBundle\Entity\SavedReport;
use KimaiPlugin\ReportBuilderBundle\Model\ReportSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SavedReport::class)]
class SavedReportTest extends TestCase
{
    private function user(int $id): User
    {
        $user = new User();
        $user->setUserIdentifier('user' . $id);
        $property = new \ReflectionProperty(User::class, 'id');
        $property->setValue($user, $id);

        return $user;
    }

    private function setId(SavedReport $report, int $id): void
    {
        $property = new \ReflectionProperty(SavedReport::class, 'id');
        $property->setValue($report, $id);
    }

    public function testDefaults(): void
    {
        $before = new \DateTime();
        $sut = new SavedReport();

        self::assertNull($sut->getId());
        self::assertNull($sut->getOwner());
        self::assertNull($sut->getName());
        self::assertNull($sut->getDescription());
        self::assertSame(SavedReport::VISIBILITY_PRIVATE, $sut->getVisibility());
        self::assertCount(0, $sut->getTeams());
        self::assertSame([], $sut->getSettings());
        self::assertNull($sut->getSettingsModel());
        self::assertGreaterThanOrEqual($before->getTimestamp(), $sut->getCreatedAt()->getTimestamp());
        self::assertGreaterThanOrEqual($before->getTimestamp(), $sut->getModifiedAt()->getTimestamp());
    }

    public function testSetter(): void
    {
        $sut = new SavedReport();
        $owner = $this->user(1);
        $model = new ReportSettings();

        $sut->setOwner($owner);
        $sut->setName('Monthly overview');
        $sut->setDescription('All customers');
        $sut->setVisibility(SavedReport::VISIBILITY_ALL);
        $sut->setSettingsModel($model);

        self::assertSame($owner, $sut->getOwner());
        self::assertSame('Monthly overview', $sut->getName());
        self::assertSame('All customers', $sut->getDescription());
        self::assertSame(SavedReport::VISIBILITY_ALL, $sut->getVisibility());
        self::assertSame($model, $sut->getSettingsModel());

        $sut->setName(null);
        $sut->setDescription(null);
        $sut->setSettingsModel(null);
        self::assertNull($sut->getName());
        self::assertNull($sut->getDescription());
        self::assertNull($sut->getSettingsModel());
    }

    public function testSettingsChangeTheModificationDate(): void
    {
        $sut = new SavedReport();
        $property = new \ReflectionProperty(SavedReport::class, 'modifiedAt');
        $property->setValue($sut, new \DateTime('2020-01-01 12:00:00'));

        $sut->setSettings(['dateRange' => 'today']);

        self::assertSame(['dateRange' => 'today'], $sut->getSettings());
        self::assertGreaterThan((new \DateTime('2020-01-02'))->getTimestamp(), $sut->getModifiedAt()->getTimestamp());
    }

    public function testTeams(): void
    {
        $sut = new SavedReport();
        $team1 = new Team('one');
        $team2 = new Team('two');

        $sut->addTeam($team1);
        $sut->addTeam($team1);
        $sut->addTeam($team2);
        self::assertCount(2, $sut->getTeams());

        $sut->removeTeam($team1);
        self::assertSame([$team2], array_values($sut->getTeams()->toArray()));

        // removing a team that is not assigned does nothing
        $sut->removeTeam($team1);
        self::assertCount(1, $sut->getTeams());
    }

    public function testIsOwnedBy(): void
    {
        $sut = new SavedReport();
        self::assertFalse($sut->isOwnedBy($this->user(1)));

        $sut->setOwner($this->user(1));
        self::assertTrue($sut->isOwnedBy($this->user(1)));
        self::assertFalse($sut->isOwnedBy($this->user(2)));
    }

    public function testPrivateReportIsSharedWithNobody(): void
    {
        $team = new Team('one');
        $member = $this->user(2);
        $team->addUser($member);

        $sut = new SavedReport();
        $sut->setOwner($this->user(1));
        // teams are ignored as long as the report is private
        $sut->addTeam($team);

        self::assertFalse($sut->isSharedWith($member));
        self::assertFalse($sut->isSharedWith($this->user(3)));
    }

    public function testReportForAllIsSharedWithEverybody(): void
    {
        $sut = new SavedReport();
        $sut->setOwner($this->user(1));
        $sut->setVisibility(SavedReport::VISIBILITY_ALL);

        self::assertTrue($sut->isSharedWith($this->user(2)));
        self::assertTrue($sut->isSharedWith($this->user(3)));
    }

    public function testTeamReportIsSharedWithTeamMembers(): void
    {
        $team1 = new Team('one');
        $team2 = new Team('two');
        $other = new Team('other');
        $member = $this->user(2);
        $teamlead = $this->user(3);
        $outsider = $this->user(4);
        $team2->addUser($member);
        $team2->addTeamlead($teamlead);
        $other->addUser($outsider);

        $sut = new SavedReport();
        $sut->setOwner($this->user(1));
        $sut->setVisibility(SavedReport::VISIBILITY_TEAMS);

        // shared with teams, but no team selected
        self::assertFalse($sut->isSharedWith($member));

        $sut->addTeam($team1);
        $sut->addTeam($team2);

        self::assertTrue($sut->isSharedWith($member));
        self::assertTrue($sut->isSharedWith($teamlead));
        self::assertFalse($sut->isSharedWith($outsider));
    }

    public function testCloneOfNewReportKeepsEverything(): void
    {
        $sut = new SavedReport();
        $sut->setName('Foo');
        $clone = clone $sut;

        self::assertNull($clone->getId());
        self::assertSame('Foo', $clone->getName());
        self::assertSame($sut->getTeams(), $clone->getTeams());
    }

    public function testCloneOfSavedReportIsANewReport(): void
    {
        $team = new Team('one');
        $sut = new SavedReport();
        $sut->setName('Foo');
        $sut->addTeam($team);
        $sut->setSettings(['chart' => 'pie']);
        $this->setId($sut, 15);
        (new \ReflectionProperty(SavedReport::class, 'createdAt'))->setValue($sut, new \DateTime('2020-01-01 12:00:00'));

        $clone = clone $sut;

        self::assertSame(15, $sut->getId());
        self::assertNull($clone->getId());
        self::assertSame('Foo', $clone->getName());
        self::assertSame(['chart' => 'pie'], $clone->getSettings());
        self::assertNotSame($sut->getTeams(), $clone->getTeams());
        self::assertSame([$team], $clone->getTeams()->toArray());
        self::assertGreaterThan($sut->getCreatedAt()->getTimestamp(), $clone->getCreatedAt()->getTimestamp());

        // the team lists are independent of each other
        $clone->removeTeam($team);
        self::assertCount(1, $sut->getTeams());
    }
}
