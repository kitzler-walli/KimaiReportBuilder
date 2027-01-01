<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Tests\Model;

use KimaiPlugin\ReportBuilderBundle\Model\ReportGroup;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReportGroup::class)]
class ReportGroupTest extends TestCase
{
    public function testDefaults(): void
    {
        $sut = new ReportGroup('customer', '12', 'Acme', 1);

        self::assertSame('customer', $sut->type);
        self::assertSame('12', $sut->key);
        self::assertSame('Acme', $sut->label);
        self::assertSame(1, $sut->level);
        self::assertNull($sut->color);
        self::assertSame(0, $sut->duration);
        self::assertSame(0.0, $sut->revenue);
        self::assertSame(0.0, $sut->cost);
        self::assertSame(0, $sut->entryCount);
        self::assertSame([], $sut->currencies);
        self::assertSame([], $sut->children);
        self::assertSame([], $sut->entries);
        self::assertSame(0.0, $sut->getProfit());
        self::assertNull($sut->getCurrency());
        self::assertFalse($sut->hasMixedCurrencies());
    }

    public function testColor(): void
    {
        $sut = new ReportGroup('customer', '12', 'Acme', 0, '#ff0000');
        self::assertSame('#ff0000', $sut->color);
    }

    public function testProfit(): void
    {
        $sut = new ReportGroup('project', '1', 'Foo', 0);
        $sut->revenue = 150.5;
        $sut->cost = 100.25;
        self::assertSame(50.25, $sut->getProfit());

        // costs can be higher than the revenue
        $sut->cost = 200.0;
        self::assertSame(-49.5, $sut->getProfit());
    }

    public function testCurrencies(): void
    {
        $sut = new ReportGroup('project', '1', 'Foo', 0);

        $sut->currencies = ['EUR' => true];
        self::assertSame('EUR', $sut->getCurrency());
        self::assertFalse($sut->hasMixedCurrencies());

        $sut->currencies = ['EUR' => true, 'USD' => true];
        self::assertNull($sut->getCurrency());
        self::assertTrue($sut->hasMixedCurrencies());
    }
}
