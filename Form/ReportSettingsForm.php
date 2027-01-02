<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Form;

use App\Entity\Tag;
use App\Form\Type\ActivityType;
use App\Form\Type\CustomerType;
use App\Form\Type\DatePickerType;
use App\Form\Type\ProjectType;
use App\Form\Type\TeamType;
use App\Form\Type\UserType;
use Doctrine\ORM\EntityRepository;
use KimaiPlugin\ReportBuilderBundle\Model\ReportSettings;
use KimaiPlugin\ReportBuilderBundle\Service\CustomFieldProvider;
use KimaiPlugin\ReportBuilderBundle\Service\SettingsMapper;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<ReportSettings>
 */
final class ReportSettingsForm extends AbstractType
{
    public function __construct(private readonly CustomFieldProvider $customFields)
    {
    }

    /**
     * Custom fields can have any name, the form fields get a name that is safe in HTML.
     */
    public static function customFieldName(string $name): string
    {
        return 'cf_' . substr(md5($name), 0, 12);
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $ranges = [];
        foreach (ReportSettings::RANGES as $range) {
            $ranges['report_builder.range.' . $range] = $range;
        }

        $groups = [];
        foreach (ReportSettings::GROUPS as $group) {
            $groups['report_builder.group.' . $group] = $group;
        }

        $yesNo = [
            'report_builder.filter.all' => ReportSettings::FILTER_ALL,
            'yes' => ReportSettings::FILTER_YES,
            'no' => ReportSettings::FILTER_NO,
        ];

        $roundings = [];
        foreach (ReportSettings::ROUNDINGS as $minutes) {
            $roundings[$minutes === 0 ? 'report_builder.rounding.none' : $minutes . ' min'] = $minutes;
        }

        $builder
            ->add('dateRange', ChoiceType::class, [
                'label' => 'report_builder.field.date_range',
                'choices' => $ranges,
            ])
            // the date picker of Kimai: its theme binds the picker with the format of the locale to every date field,
            // which a plain HTML5 date input silently refuses (it only takes Y-m-d)
            ->add('begin', DatePickerType::class, [
                'label' => 'begin',
                'input' => 'datetime_immutable',
                'required' => false,
            ])
            ->add('end', DatePickerType::class, [
                'label' => 'end',
                'input' => 'datetime_immutable',
                'required' => false,
            ])
            ->add('customers', CustomerType::class, [
                'label' => 'customer',
                'multiple' => true,
                'required' => false,
                'help' => 'report_builder.help.empty_means_all',
            ])
            ->add('projects', ProjectType::class, [
                'label' => 'project',
                'multiple' => true,
                'required' => false,
            ])
            ->add('activities', ActivityType::class, [
                'label' => 'activity',
                'multiple' => true,
                'required' => false,
            ])
            ->add('users', UserType::class, [
                'label' => 'user',
                'multiple' => true,
                'required' => false,
            ])
            ->add('teams', TeamType::class, [
                'label' => 'team',
                'multiple' => true,
                'required' => false,
                'help' => 'report_builder.help.team_filter',
            ])
            ->add('tags', EntityType::class, [
                'label' => 'tag',
                'class' => Tag::class,
                'choice_label' => 'name',
                'choice_translation_domain' => false,
                'query_builder' => static fn (EntityRepository $repository) => $repository->createQueryBuilder('tag')->orderBy('tag.name', 'ASC'),
                'multiple' => true,
                'required' => false,
                'help' => 'report_builder.help.tag_filter',
            ])
            ->add('billable', ChoiceType::class, [
                'label' => 'billable',
                'choices' => $yesNo,
            ])
            ->add('exported', ChoiceType::class, [
                'label' => 'exported',
                'choices' => $yesNo,
            ])
        ;

        // one filter per custom field of the time entries
        $customFields = $this->customFields->getTimesheetFields();
        foreach ($customFields as $name => $field) {
            if ($field['type'] === CustomFieldProvider::TYPE_BOOLEAN) {
                $builder->add(self::customFieldName($name), ChoiceType::class, [
                    'label' => $field['label'],
                    'choices' => $yesNo,
                    'mapped' => false,
                ]);
            } else {
                $builder->add(self::customFieldName($name), TextType::class, [
                    'label' => $field['label'],
                    'required' => false,
                    'mapped' => false,
                    'attr' => ['maxlength' => 200, 'placeholder' => 'report_builder.help.custom_field_text'],
                ]);
            }
        }

        foreach ([1, 2, 3, 4] as $level) {
            $builder->add('group' . $level, ChoiceType::class, [
                'label' => 'report_builder.field.group' . $level,
                'choices' => $groups,
                'required' => false,
                'placeholder' => 'report_builder.group.none',
                'mapped' => false,
            ]);
        }

        $builder
            ->add('sortBy', ChoiceType::class, [
                'label' => 'report_builder.field.sort_by',
                'choices' => [
                    'report_builder.sort.name' => ReportSettings::SORT_NAME,
                    'report_builder.sort.duration' => ReportSettings::SORT_DURATION,
                    'report_builder.sort.revenue' => ReportSettings::SORT_REVENUE,
                ],
                'help' => 'report_builder.help.sort',
            ])
            ->add('sortOrder', ChoiceType::class, [
                'label' => 'report_builder.field.sort_order',
                'choices' => [
                    'report_builder.order.asc' => ReportSettings::ORDER_ASC,
                    'report_builder.order.desc' => ReportSettings::ORDER_DESC,
                ],
            ])
        ;

        // the four level fields together make up the ordered list of groups
        $builder->addEventListener(FormEvents::POST_SET_DATA, static function (FormEvent $event) use ($customFields): void {
            $settings = $event->getData();
            if (!($settings instanceof ReportSettings)) {
                return;
            }
            foreach ($customFields as $name => $field) {
                $default = $field['type'] === CustomFieldProvider::TYPE_BOOLEAN ? ReportSettings::FILTER_ALL : null;
                $event->getForm()->get(self::customFieldName($name))->setData($settings->customFields[$name] ?? $default);
            }
            foreach ([1, 2, 3, 4] as $level) {
                $event->getForm()->get('group' . $level)->setData($settings->groups[$level - 1] ?? null);
            }
        });

        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event) use ($customFields): void {
            $settings = $event->getData();
            if (!($settings instanceof ReportSettings)) {
                return;
            }
            $filters = [];
            foreach ($customFields as $name => $field) {
                $value = $event->getForm()->get(self::customFieldName($name))->getData();
                if (\is_string($value) && $value !== ReportSettings::FILTER_ALL) {
                    $filters[$name] = $value;
                }
            }
            $settings->customFields = SettingsMapper::cleanCustomFields($filters);
            $groups = [];
            foreach ([1, 2, 3, 4] as $level) {
                $groups[] = $event->getForm()->get('group' . $level)->getData();
            }
            $settings->groups = ReportSettings::cleanGroups($groups);
            // before the validation, which is a listener of the same event
        }, 10);

        $builder
            ->add('showEntries', CheckboxType::class, [
                'label' => 'report_builder.field.show_entries',
                'required' => false,
            ])
            ->add('showDescriptions', CheckboxType::class, [
                'label' => 'report_builder.field.show_descriptions',
                'required' => false,
            ])
            ->add('showRevenue', CheckboxType::class, [
                'label' => 'report_builder.field.show_revenue',
                'required' => false,
            ])
            ->add('showCost', CheckboxType::class, [
                'label' => 'report_builder.field.show_cost',
                'required' => false,
            ])
            ->add('showProfit', CheckboxType::class, [
                'label' => 'report_builder.field.show_profit',
                'required' => false,
            ])
            ->add('rounding', ChoiceType::class, [
                'label' => 'report_builder.field.rounding',
                'choices' => $roundings,
                'choice_translation_domain' => 'messages',
                'help' => 'report_builder.help.rounding',
            ])
            ->add('chart', ChoiceType::class, [
                'label' => 'report_builder.field.chart',
                'choices' => [
                    'report_builder.chart.bar' => ReportSettings::CHART_BAR,
                    'report_builder.chart.pie' => ReportSettings::CHART_PIE,
                    'report_builder.chart.none' => ReportSettings::CHART_NONE,
                ],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ReportSettings::class,
            'label' => false,
            // show errors of the settings at the top of the form
            'error_bubbling' => true,
        ]);
    }
}
