<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\TournamentCard\CardPack;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

/** Read-only list of packs players have bought or earned, for support. */
final class OwnerCardPackCrudController extends AbstractCrudController
{
    public static function getEntityFqcn(): string
    {
        return CardPack::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Owner card pack')
            ->setEntityLabelInPlural('Owner card packs')
            ->setDefaultSort(['createdAt' => 'DESC'])
            ->setPaginatorPageSize(50);
    }

    public function configureActions(Actions $actions): Actions
    {
        return $actions
            ->disable(Action::NEW, Action::EDIT, Action::DELETE)
            ->add(Crud::PAGE_INDEX, Action::DETAIL);
    }

    public function configureFields(string $pageName): iterable
    {
        yield AssociationField::new('owner');
        yield Field::new('band')->formatValue(static fn ($v) => $v?->label());
        yield Field::new('status')->formatValue(static fn ($v) => $v?->value);
        yield TextField::new('sourceKind', 'Source');
        yield TextField::new('label');
        yield Field::new('pricePence', 'Paid')->formatValue(static fn ($v) => '£' . number_format(intdiv((int) $v, 100)));
        yield DateTimeField::new('createdAt', 'Created');
        yield DateTimeField::new('openedAt', 'Opened')->hideOnIndex();
        yield TextField::new('sourceRef', 'Source ref')->onlyOnDetail();
    }
}
