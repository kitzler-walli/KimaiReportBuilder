<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Tests;

use App\Entity\TimesheetMeta;
use App\Event\TimesheetMetaDefinitionEvent;
use App\Form\Type\YesNoType;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Form\Extension\Core\Type\TextType;

/**
 * Gives the time entries of the test installation custom fields, as the "Custom fields" plugin would:
 * a yes-no field, a text field, and one field that is hidden from users.
 */
final class CustomFieldSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [TimesheetMetaDefinitionEvent::class => ['onDefinition', 200]];
    }

    public function onDefinition(TimesheetMetaDefinitionEvent $event): void
    {
        $event->getEntity()->setMetaField((new TimesheetMeta())->setName('extra_charge')->setLabel('Extra charge')->setType(YesNoType::class)->setIsVisible(true));
        $event->getEntity()->setMetaField((new TimesheetMeta())->setName('ticket')->setLabel('Ticket')->setType(TextType::class)->setIsVisible(true));
        $event->getEntity()->setMetaField((new TimesheetMeta())->setName('secret')->setLabel('Secret')->setType(TextType::class)->setIsVisible(false));
    }
}
