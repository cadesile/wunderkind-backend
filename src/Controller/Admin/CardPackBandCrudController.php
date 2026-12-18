<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\TournamentCard\CardPackBand;
use App\Enum\TournamentCard\CardBand;
use App\Form\Type\CardArtType;
use App\Service\TournamentCard\CardArt;
use App\Service\TournamentCard\CardPackPricing;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

/**
 * The Low / Mid / High pack bands: price range (the shop rolls a whole-pound price inside it
 * each week, the same for everyone), pack frame colour and face art, cards per pack, and the
 * band odds of each card inside. The app pulls all of it at game boot.
 */
final class CardPackBandCrudController extends AbstractCrudController
{
    public static function getEntityFqcn(): string
    {
        return CardPackBand::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Card pack')
            ->setEntityLabelInPlural('Card packs')
            ->setDefaultSort(['band' => 'ASC'])
            ->addFormTheme('admin/form/card_art_theme.html.twig');
    }

    public function configureActions(Actions $actions): Actions
    {
        return $actions->disable(Action::DELETE);
    }

    public function configureFields(string $pageName): iterable
    {
        yield ChoiceField::new('band')
            ->setFormType(\Symfony\Component\Form\Extension\Core\Type\EnumType::class)
            ->setFormTypeOptions(['class' => CardBand::class, 'choice_label' => static fn (CardBand $c) => $c->label()])
            ->formatValue(static fn ($v) => $v?->label());
        yield TextField::new('name')->setRequired(false)->setHelp('Optional. Blank = "Low pack" / "Mid pack" / "High pack".');
        yield IntegerField::new('priceMinPence', 'Price from (pence)')->setHelp('Owner money. 5000000 = £50,000.');
        yield IntegerField::new('priceMaxPence', 'Price to (pence)')->setHelp('The shop rolls a whole-pound price between the two each ISO week.');
        yield Field::new('thisWeek', 'This week')
            ->onlyOnIndex()
            ->formatValue(static fn ($v, CardPackBand $b) => '£' . number_format(intdiv(CardPackPricing::priceFor($b, new \DateTimeImmutable()), 100)));
        yield ChoiceField::new('colour', 'Pack colour')
            ->setChoices(['Band default' => ''] + CardArt::colourChoices())
            ->setRequired(false)
            ->setHelp('Frame and header colour of the pack. Band default = grey / blue / gold.');
        yield IntegerField::new('cardsPerPack', 'Cards per pack')->setFormTypeOption('attr', ['min' => 1, 'max' => 10]);
        yield IntegerField::new('oddsLow', 'Odds: Low')->setHelp('Relative weights for each card\'s band, e.g. 80 / 18 / 2.');
        yield IntegerField::new('oddsMid', 'Odds: Mid');
        yield IntegerField::new('oddsHigh', 'Odds: High');
        yield BooleanField::new('onSale', 'On sale')->renderAsSwitch(true)->setHelp('Off = not in the shop. Rewards can still grant it.');
        yield Field::new('art', 'Pack art')
            ->setFormType(CardArtType::class)
            ->setFormTypeOption('default_for', 'band')
            ->setRequired(false)
            ->hideOnIndex()
            ->setHelp('The sprite on the pack face, the same sprite as the cards. Default = the band\'s own picture.');
    }
}
