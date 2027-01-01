<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\EventSubscriber;

use App\Event\ReportingEvent;
use App\Reporting\Report;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Adds the report builder to the list of reports.
 */
final class ReportingSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly Security $security)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [ReportingEvent::class => ['onReporting', 100]];
    }

    public function onReporting(ReportingEvent $event): void
    {
        if (!$this->security->isGranted('view_custom_report')) {
            return;
        }

        $event->addReport(new Report('report_builder', 'report_builder_index', 'report_builder.title', 'reporting', 'messages'));
    }
}
