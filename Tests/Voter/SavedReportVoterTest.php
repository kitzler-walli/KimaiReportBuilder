<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Tests\Voter;

use App\Entity\Team;
use App\Entity\User;
use App\Tests\Voter\AbstractVoterTestCase;
use KimaiPlugin\ReportBuilderBundle\Entity\SavedReport;
use KimaiPlugin\ReportBuilderBundle\Voter\SavedReportVoter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

#[CoversClass(SavedReportVoter::class)]
class SavedReportVoterTest extends AbstractVoterTestCase
{
    private const GRANTED = VoterInterface::ACCESS_GRANTED;
    private const DENIED = VoterInterface::ACCESS_DENIED;
    private const ABSTAIN = VoterInterface::ACCESS_ABSTAIN;

    /**
     * viewer: may only open reports, author: the default for all roles, manager: the super admin, nobody: no permission at all
     */
    private function voter(): SavedReportVoter
    {
        return new SavedReportVoter($this->getRolePermissionManager([
            'ROLE_VIEWER' => ['view_custom_report'],
            'ROLE_AUTHOR' => ['view_custom_report', 'create_custom_report'],
            'ROLE_CREATE_ONLY' => ['create_custom_report'],
            'ROLE_MANAGER' => ['view_custom_report', 'create_custom_report', 'manage_custom_report'],
            'ROLE_MANAGE_ONLY' => ['manage_custom_report'],
            'ROLE_NOBODY' => ['view_own_timesheet'],
        ], true));
    }

    private static function user(int $id, string $role): User
    {
        $user = new User();
        $user->setRoles([$role]);
        $user->setUserIdentifier((string) $id);
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }

    private function vote(User $user, string $attribute, mixed $subject): int
    {
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());

        return $this->voter()->vote($token, $subject, [$attribute]);
    }

    private function report(User $owner, string $visibility = SavedReport::VISIBILITY_PRIVATE, ?Team $team = null): SavedReport
    {
        $report = new SavedReport();
        $report->setOwner($owner);
        $report->setName('Test');
        $report->setVisibility($visibility);
        if ($team !== null) {
            $report->addTeam($team);
        }

        return $report;
    }

    public function testSupports(): void
    {
        $sut = $this->voter();

        self::assertTrue($sut->supportsAttribute('view'));
        self::assertTrue($sut->supportsAttribute('edit'));
        self::assertTrue($sut->supportsAttribute('delete'));
        self::assertFalse($sut->supportsAttribute('create'));
        self::assertFalse($sut->supportsAttribute('VIEW'));
        self::assertFalse($sut->supportsAttribute('view_custom_report'));

        self::assertTrue($sut->supportsType(SavedReport::class));
        self::assertFalse($sut->supportsType(User::class));
        self::assertFalse($sut->supportsType('string'));
        self::assertFalse($sut->supportsType('null'));
    }

    public function testAbstainsForOtherSubjectsAndAttributes(): void
    {
        $user = self::user(1, 'ROLE_MANAGER');
        $report = $this->report($user);

        self::assertSame(self::ABSTAIN, $this->vote($user, 'view', new \stdClass()));
        self::assertSame(self::ABSTAIN, $this->vote($user, 'view', null));
        self::assertSame(self::ABSTAIN, $this->vote($user, 'view', $user));
        self::assertSame(self::ABSTAIN, $this->vote($user, 'create', $report));
        self::assertSame(self::ABSTAIN, $this->vote($user, 'view_custom_report', $report));
    }

    public function testDeniesWithoutKimaiUser(): void
    {
        $report = $this->report(self::user(1, 'ROLE_AUTHOR'), SavedReport::VISIBILITY_ALL);
        $token = $this->createMock(\Symfony\Component\Security\Core\Authentication\Token\TokenInterface::class);
        $token->method('getUser')->willReturn(null);

        foreach (['view', 'edit', 'delete'] as $attribute) {
            self::assertSame(self::DENIED, $this->voter()->vote($token, $report, [$attribute]));
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: int, 3: int, 4: int}> role, visibility, view, edit, delete
     */
    public static function getOwnReports(): iterable
    {
        foreach ([SavedReport::VISIBILITY_PRIVATE, SavedReport::VISIBILITY_TEAMS, SavedReport::VISIBILITY_ALL] as $visibility) {
            yield 'author: ' . $visibility => ['ROLE_AUTHOR', $visibility, self::GRANTED, self::GRANTED, self::GRANTED];
            yield 'manager: ' . $visibility => ['ROLE_MANAGER', $visibility, self::GRANTED, self::GRANTED, self::GRANTED];
            yield 'manage only: ' . $visibility => ['ROLE_MANAGE_ONLY', $visibility, self::GRANTED, self::GRANTED, self::GRANTED];
            // the permission to create reports was taken away after the report was created
            yield 'viewer: ' . $visibility => ['ROLE_VIEWER', $visibility, self::GRANTED, self::DENIED, self::DENIED];
            yield 'create only: ' . $visibility => ['ROLE_CREATE_ONLY', $visibility, self::DENIED, self::GRANTED, self::GRANTED];
            yield 'nobody: ' . $visibility => ['ROLE_NOBODY', $visibility, self::DENIED, self::DENIED, self::DENIED];
        }
    }

    #[DataProvider('getOwnReports')]
    public function testOwnReport(string $role, string $visibility, int $view, int $edit, int $delete): void
    {
        $user = self::user(1, $role);
        $report = $this->report($user, $visibility);

        self::assertSame($view, $this->vote($user, 'view', $report), 'view');
        self::assertSame($edit, $this->vote($user, 'edit', $report), 'edit');
        self::assertSame($delete, $this->vote($user, 'delete', $report), 'delete');
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: bool, 3: int, 4: int}> role, visibility, team member, view, edit + delete
     */
    public static function getForeignReports(): iterable
    {
        yield 'author: private' => ['ROLE_AUTHOR', SavedReport::VISIBILITY_PRIVATE, false, self::DENIED, self::DENIED];
        yield 'author: private, although in team' => ['ROLE_AUTHOR', SavedReport::VISIBILITY_PRIVATE, true, self::DENIED, self::DENIED];
        yield 'author: other team' => ['ROLE_AUTHOR', SavedReport::VISIBILITY_TEAMS, false, self::DENIED, self::DENIED];
        yield 'author: own team' => ['ROLE_AUTHOR', SavedReport::VISIBILITY_TEAMS, true, self::GRANTED, self::DENIED];
        yield 'author: all' => ['ROLE_AUTHOR', SavedReport::VISIBILITY_ALL, false, self::GRANTED, self::DENIED];

        yield 'viewer: private' => ['ROLE_VIEWER', SavedReport::VISIBILITY_PRIVATE, false, self::DENIED, self::DENIED];
        yield 'viewer: other team' => ['ROLE_VIEWER', SavedReport::VISIBILITY_TEAMS, false, self::DENIED, self::DENIED];
        yield 'viewer: own team' => ['ROLE_VIEWER', SavedReport::VISIBILITY_TEAMS, true, self::GRANTED, self::DENIED];
        yield 'viewer: all' => ['ROLE_VIEWER', SavedReport::VISIBILITY_ALL, false, self::GRANTED, self::DENIED];

        yield 'manager: private' => ['ROLE_MANAGER', SavedReport::VISIBILITY_PRIVATE, false, self::GRANTED, self::GRANTED];
        yield 'manager: other team' => ['ROLE_MANAGER', SavedReport::VISIBILITY_TEAMS, false, self::GRANTED, self::GRANTED];
        yield 'manager: all' => ['ROLE_MANAGER', SavedReport::VISIBILITY_ALL, false, self::GRANTED, self::GRANTED];
        yield 'manage only: private' => ['ROLE_MANAGE_ONLY', SavedReport::VISIBILITY_PRIVATE, false, self::GRANTED, self::GRANTED];

        yield 'create only: all' => ['ROLE_CREATE_ONLY', SavedReport::VISIBILITY_ALL, false, self::DENIED, self::DENIED];
        yield 'create only: own team' => ['ROLE_CREATE_ONLY', SavedReport::VISIBILITY_TEAMS, true, self::DENIED, self::DENIED];
        yield 'nobody: all' => ['ROLE_NOBODY', SavedReport::VISIBILITY_ALL, false, self::DENIED, self::DENIED];
        yield 'nobody: own team' => ['ROLE_NOBODY', SavedReport::VISIBILITY_TEAMS, true, self::DENIED, self::DENIED];
    }

    #[DataProvider('getForeignReports')]
    public function testReportOfSomebodyElse(string $role, string $visibility, bool $member, int $view, int $change): void
    {
        $owner = self::user(1, 'ROLE_AUTHOR');
        $user = self::user(2, $role);

        $team = new Team('Report team');
        if ($member) {
            $team->addUser($user);
        }

        $report = $this->report($owner, $visibility, $team);

        self::assertSame($view, $this->vote($user, 'view', $report), 'view');
        self::assertSame($change, $this->vote($user, 'edit', $report), 'edit');
        self::assertSame($change, $this->vote($user, 'delete', $report), 'delete');
    }

    public function testUserWithSeveralRoles(): void
    {
        $owner = self::user(1, 'ROLE_AUTHOR');
        $user = self::user(2, 'ROLE_NOBODY');
        $report = $this->report($owner);

        self::assertSame(self::DENIED, $this->vote($user, 'edit', $report));

        $user->addRole('ROLE_MANAGER');
        self::assertSame(self::GRANTED, $this->vote($user, 'view', $report));
        self::assertSame(self::GRANTED, $this->vote($user, 'edit', $report));
        self::assertSame(self::GRANTED, $this->vote($user, 'delete', $report));
    }

    public function testReportWithoutOwner(): void
    {
        $report = new SavedReport();
        $report->setName('New');

        self::assertSame(self::DENIED, $this->vote(self::user(1, 'ROLE_AUTHOR'), 'view', $report));
        self::assertSame(self::DENIED, $this->vote(self::user(1, 'ROLE_AUTHOR'), 'edit', $report));
        self::assertSame(self::GRANTED, $this->vote(self::user(1, 'ROLE_MANAGER'), 'edit', $report));
    }
}
