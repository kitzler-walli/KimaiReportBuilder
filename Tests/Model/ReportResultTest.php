<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Tests\Model;

use KimaiPlugin\ReportBuilderBundle\Model\ReportGroup;
use KimaiPlugin\ReportBuilderBundle\Model\ReportResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReportResult::class)]
class ReportResultTest extends TestCase
{
    private function create(ReportGroup $root, bool $revenue = false, bool $cost = false, bool $profit = false): ReportResult
    {
        return new ReportResult(
            $root,
            new \DateTimeImmutable('2026-01-01 00:00:00'),
            new \DateTimeImmutable('2026-01-31 23:59:59'),
            ['customer', 'project'],
            true,
            false,
            $revenue,
            $cost,
            $profit,
            15,
            true,
            true,
            true,
        );
    }

    public function testConstruct(): void
    {
        $root = new ReportGroup('total', 'total', '', -1);
        $sut = $this->create($root);

        self::assertSame($root, $sut->root);
        self::assertSame('2026-01-01 00:00:00', $sut->begin->format('Y-m-d H:i:s'));
        self::assertSame('2026-01-31 23:59:59', $sut->end->format('Y-m-d H:i:s'));
        self::assertSame(['customer', 'project'], $sut->groups);
        self::assertTrue($sut->showEntries);
        self::assertFalse($sut->showDescriptions);
        self::assertSame(15, $sut->rounding);
        self::assertTrue($sut->moneyHidden);
        self::assertTrue($sut->usersRestricted);
        self::assertTrue($sut->entriesTruncated);
        // optional argument
        self::assertFalse($sut->tagsCountedTwice);
    }

    /**
     * @return iterable<int, array{0: bool, 1: bool, 2: bool, 3: bool}>
     */
    public static function getMoney(): iterable
    {
        yield [false, false, false, false];
        yield [true, false, false, true];
        yield [false, true, false, true];
        yield [false, false, true, true];
        yield [true, true, true, true];
    }

    #[DataProvider('getMoney')]
    public function testHasMoney(bool $revenue, bool $cost, bool $profit, bool $expected): void
    {
        $sut = $this->create(new ReportGroup('total', 'total', '', -1), $revenue, $cost, $profit);

        self::assertSame($expected, $sut->hasMoney());
        self::assertSame($revenue, $sut->showRevenue);
        self::assertSame($cost, $sut->showCost);
        self::assertSame($profit, $sut->showProfit);
    }

    public function testIsEmpty(): void
    {
        $root = new ReportGroup('total', 'total', '', -1);
        $sut = $this->create($root);
        self::assertTrue($sut->isEmpty());
        self::assertSame([], $sut->getFlatGroups());

        $root->entryCount = 1;
        self::assertFalse($sut->isEmpty());
    }

    public function testFlatGroupsAreInDisplayOrder(): void
    {
        $root = new ReportGroup('total', 'total', '', -1);
        $a = new ReportGroup('customer', '1', 'A', 0);
        $b = new ReportGroup('customer', '2', 'B', 0);
        $a1 = new ReportGroup('project', '1', 'A1', 1);
        $a2 = new ReportGroup('project', '2', 'A2', 1);
        $b1 = new ReportGroup('project', '3', 'B1', 1);
        $a1x = new ReportGroup('user', '9', 'A1x', 2);

        $root->children = ['1' => $a, '2' => $b];
        $a->children = ['1' => $a1, '2' => $a2];
        $b->children = ['3' => $b1];
        $a1->children = ['9' => $a1x];

        $sut = $this->create($root);

        self::assertSame([$a, $a1, $a1x, $a2, $b, $b1], $sut->getFlatGroups());
    }
}
