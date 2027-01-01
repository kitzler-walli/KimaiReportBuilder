<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Tests\EventSubscriber;

use App\Event\PermissionSectionsEvent;
use KimaiPlugin\ReportBuilderBundle\EventSubscriber\PermissionSectionSubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PermissionSectionSubscriber::class)]
class PermissionSectionSubscriberTest extends TestCase
{
    public function testGetSubscribedEvents(): void
    {
        $events = PermissionSectionSubscriber::getSubscribedEvents();

        self::assertSame([PermissionSectionsEvent::class], array_keys($events));
        self::assertTrue(method_exists(PermissionSectionSubscriber::class, $events[PermissionSectionsEvent::class][0]));
    }

    public function testSectionContainsThePermissionsOfThePlugin(): void
    {
        $event = new PermissionSectionsEvent();
        (new PermissionSectionSubscriber())->onEvent($event);

        $sections = $event->getSections();
        self::assertCount(1, $sections);
        $section = array_values($sections)[0];

        // printed as it is, Kimai does not translate these titles
        self::assertSame('Custom reports', $section->getTitle());
        self::assertTrue($section->filter('view_custom_report'));
        self::assertTrue($section->filter('create_custom_report'));
        self::assertTrue($section->filter('manage_custom_report'));
        // permissions of Kimai itself stay in their own sections
        self::assertFalse($section->filter('view_reporting'));
        self::assertFalse($section->filter('view_other_timesheet'));
    }
}
