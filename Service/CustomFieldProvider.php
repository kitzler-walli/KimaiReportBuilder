<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Service;

use App\Entity\Timesheet;
use App\Event\TimesheetMetaDefinitionEvent;
use App\Form\Type\YesNoType;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;

/**
 * The custom fields of time entries, as they are defined in this Kimai installation
 * (by the "Custom fields" plugin or any other plugin that adds fields to time entries).
 */
final class CustomFieldProvider
{
    public const TYPE_BOOLEAN = 'boolean';
    public const TYPE_TEXT = 'text';

    /** @var array<string, array{label: string, type: string}>|null */
    private ?array $fields = null;

    public function __construct(private readonly EventDispatcherInterface $dispatcher)
    {
    }

    /**
     * Only fields that are visible to users. Fields that are limited to single customers, projects
     * or activities are not included, because they are not defined for a time entry in general.
     *
     * @return array<string, array{label: string, type: string}> field name => label and kind of filter
     */
    public function getTimesheetFields(): array
    {
        if ($this->fields !== null) {
            return $this->fields;
        }

        $event = new TimesheetMetaDefinitionEvent(new Timesheet());
        $this->dispatcher->dispatch($event);

        $fields = [];
        foreach ($event->getEntity()->getMetaFields() as $field) {
            $name = $field->getName();
            if ($name === null || $name === '' || !$field->isVisible() || $field->getType() === null) {
                continue;
            }

            $label = $field->getLabel();
            $fields[$name] = [
                'label' => $label === null || $label === '' ? $name : $label,
                'type' => \in_array($field->getType(), [YesNoType::class, CheckboxType::class], true) ? self::TYPE_BOOLEAN : self::TYPE_TEXT,
            ];
        }

        return $this->fields = $fields;
    }
}
