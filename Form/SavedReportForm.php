<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Form;

use App\Form\Type\TeamType;
use KimaiPlugin\ReportBuilderBundle\Entity\SavedReport;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<SavedReport>
 */
final class SavedReportForm extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'name',
            ])
            ->add('description', TextareaType::class, [
                'label' => 'description',
                'required' => false,
            ])
            ->add('visibility', ChoiceType::class, [
                'label' => 'report_builder.field.visibility',
                'choices' => [
                    'report_builder.visibility.private' => SavedReport::VISIBILITY_PRIVATE,
                    'report_builder.visibility.teams' => SavedReport::VISIBILITY_TEAMS,
                    'report_builder.visibility.all' => SavedReport::VISIBILITY_ALL,
                ],
                'help' => 'report_builder.help.visibility',
            ])
            ->add('teams', TeamType::class, [
                'label' => 'report_builder.field.shared_teams',
                'multiple' => true,
                'required' => false,
                'by_reference' => false,
            ])
            ->add('settingsModel', ReportSettingsForm::class)
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => SavedReport::class,
            'csrf_protection' => true,
            'csrf_field_name' => '_token',
            'csrf_token_id' => 'report_builder_edit',
            'attr' => ['id' => 'report_builder_form'],
        ]);
    }
}
