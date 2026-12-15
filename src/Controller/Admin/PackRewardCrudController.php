<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\TournamentCard\PackReward;
use App\Enum\TournamentCard\CardBand;
use App\Enum\TournamentCard\PackRewardTrigger;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;

/**
 * Which pack each in-game moment grants. Judged on the device and sent with the season's
 * conclude call, granted once per club and season by the server.
 */
final class PackRewardCrudController extends AbstractCrudController
{
    public static function getEntityFqcn(): string
    {
        return PackReward::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Pack reward')
            ->setEntityLabelInPlural('Pack rewards');
    }

    public function configureFields(string $pageName): iterable
    {
        yield ChoiceField::new('trigger', 'When')
            ->setFormType(\Symfony\Component\Form\Extension\Core\Type\EnumType::class)
            ->setFormTypeOptions(['class' => PackRewardTrigger::class, 'choice_label' => static fn (PackRewardTrigger $c) => $c->label()])
            ->formatValue(static fn ($v) => $v?->label())
            ->setHelp('Mandate beaten also earns the Mandate hit reward.');
        yield ChoiceField::new('band', 'Pack')
            ->setFormType(\Symfony\Component\Form\Extension\Core\Type\EnumType::class)
            ->setFormTypeOptions(['class' => CardBand::class, 'choice_label' => static fn (CardBand $c) => $c->label()])
            ->formatValue(static fn ($v) => $v?->label());
        yield IntegerField::new('packCount', 'How many')->setFormTypeOption('attr', ['min' => 0, 'max' => 5]);
        yield BooleanField::new('active')->renderAsSwitch(true);
    }
}
