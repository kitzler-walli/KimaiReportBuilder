<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Tests\Service;

use App\Entity\TimesheetMeta;
use App\Event\TimesheetMetaDefinitionEvent;
use App\Form\Type\YesNoType;
use KimaiPlugin\ReportBuilderBundle\Service\CustomFieldProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;

#[CoversClass(CustomFieldProvider::class)]
class CustomFieldProviderTest extends TestCase
{
    public function testInstallationWithoutCustomFields(): void
    {
        $sut = new CustomFieldProvider(new EventDispatcher());

        self::assertSame([], $sut->getTimesheetFields());
    }

    public function testFields(): void
    {
        $calls = 0;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(TimesheetMetaDefinitionEvent::class, static function (TimesheetMetaDefinitionEvent $event) use (&$calls): void {
            ++$calls;
            $entry = $event->getEntity();
            $entry->setMetaField((new TimesheetMeta())->setName('extra_charge')->setLabel('Zusatzverrechnung')->setType(YesNoType::class)->setIsVisible(true));
            $entry->setMetaField((new TimesheetMeta())->setName('checked')->setLabel('Checked')->setType(CheckboxType::class)->setIsVisible(true));
            $entry->setMetaField((new TimesheetMeta())->setName('ticket')->setLabel('Ticket')->setType(TextType::class)->setIsVisible(true));
            $entry->setMetaField((new TimesheetMeta())->setName('notes')->setLabel('Notes')->setType(TextareaType::class)->setIsVisible(true));
            $entry->setMetaField((new TimesheetMeta())->setName('amount')->setLabel('Amount')->setType(IntegerType::class)->setIsVisible(true));
            $entry->setMetaField((new TimesheetMeta())->setName('kind')->setLabel('Kind')->setType(ChoiceType::class)->setIsVisible(true));
            // without label the name is shown
            $entry->setMetaField((new TimesheetMeta())->setName('no_label')->setType(TextType::class)->setIsVisible(true));
            $entry->setMetaField((new TimesheetMeta())->setName('empty_label')->setLabel('')->setType(TextType::class)->setIsVisible(true));
            // not offered: hidden from users, or a field that only stores data and has no form type
            $entry->setMetaField((new TimesheetMeta())->setName('hidden')->setLabel('Hidden')->setType(TextType::class)->setIsVisible(false));
            $entry->setMetaField((new TimesheetMeta())->setName('internal')->setLabel('Internal')->setIsVisible(true));
        });

        $sut = new CustomFieldProvider($dispatcher);

        self::assertSame([
            'extra_charge' => ['label' => 'Zusatzverrechnung', 'type' => 'boolean'],
            'checked' => ['label' => 'Checked', 'type' => 'boolean'],
            'ticket' => ['label' => 'Ticket', 'type' => 'text'],
            'notes' => ['label' => 'Notes', 'type' => 'text'],
            'amount' => ['label' => 'Amount', 'type' => 'text'],
            'kind' => ['label' => 'Kind', 'type' => 'text'],
            'no_label' => ['label' => 'no_label', 'type' => 'text'],
            'empty_label' => ['label' => 'empty_label', 'type' => 'text'],
        ], $sut->getTimesheetFields());

        // the definitions are only collected once per request
        $sut->getTimesheetFields();
        self::assertSame(1, $calls);
    }
}
