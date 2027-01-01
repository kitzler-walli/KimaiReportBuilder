<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Tests\EventSubscriber;

use App\Entity\User;
use App\Event\ReportingEvent;
use KimaiPlugin\ReportBuilderBundle\EventSubscriber\ReportingSubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

#[CoversClass(ReportingSubscriber::class)]
class ReportingSubscriberTest extends TestCase
{
    private function dispatch(bool $granted): ReportingEvent
    {
        $security = $this->createMock(Security::class);
        $security->expects($this->once())->method('isGranted')->with('view_custom_report')->willReturn($granted);

        $event = new ReportingEvent(new User());
        (new ReportingSubscriber($security))->onReporting($event);

        return $event;
    }

    public function testGetSubscribedEvents(): void
    {
        $events = ReportingSubscriber::getSubscribedEvents();

        self::assertSame([ReportingEvent::class], array_keys($events));
        self::assertSame('onReporting', $events[ReportingEvent::class][0]);
        self::assertTrue(method_exists(ReportingSubscriber::class, $events[ReportingEvent::class][0]));
    }

    public function testAddsReportWithPermission(): void
    {
        $reports = $this->dispatch(true)->getReports();

        self::assertCount(1, $reports);
        $report = array_values($reports)[0];
        self::assertSame('report_builder', $report->getId());
        self::assertSame('report_builder_index', $report->getRoute());
        self::assertSame('report_builder.title', $report->getLabel());
        self::assertSame('reporting', $report->getReportIcon());
        self::assertSame('messages', $report->getTranslationDomain());
    }

    public function testAddsNothingWithoutPermission(): void
    {
        self::assertCount(0, $this->dispatch(false)->getReports());
    }
}
