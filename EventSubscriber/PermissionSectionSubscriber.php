<?php

namespace KimaiPlugin\ReportBuilderBundle\EventSubscriber;

use App\Event\PermissionSectionsEvent;
use App\Model\PermissionSection;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Shows the plugin's permissions as an own block on the roles screen.
 */
final class PermissionSectionSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [PermissionSectionsEvent::class => ['onEvent', 100]];
    }

    public function onEvent(PermissionSectionsEvent $event): void
    {
        $event->addSection(new PermissionSection('report_builder.title', '_custom_report'));
    }
}
