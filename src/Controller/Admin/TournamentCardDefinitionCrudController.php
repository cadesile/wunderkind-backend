<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\TournamentCard\TournamentCardDefinition;
use App\Enum\TournamentCard\CardBand;
use App\Enum\TournamentCard\CardDuration;
use App\Enum\TournamentCard\CardEffectType;
use App\Form\Type\CardArtType;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\BooleanFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;

/**
 * The tournament card catalogue: each effect at each band, with its duration, optional name and
 * description (shown instead of the app's default words), pack weight and sprite art.
 *
 * Retire a card with Active rather than deleting it: owner cards point at their definition, so a
 * definition that was ever rolled cannot be deleted (RESTRICT), and played ties keep their own
 * frozen copy regardless.
 */
final class TournamentCardDefinitionCrudController extends AbstractCrudController
{
    public static function getEntityFqcn(): string
    {
        return TournamentCardDefinition::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Tournament card')
            ->setEntityLabelInPlural('Tournament cards')
            ->setDefaultSort(['effectType' => 'ASC', 'band' => 'ASC'])
            ->setPaginatorPageSize(50)
            ->addFormTheme('admin/form/card_art_theme.html.twig')
            ->setSearchFields(['slug', 'name']);
    }

    public function configureActions(Actions $actions): Actions
    {
        return $actions->disable(Action::DELETE);
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(ChoiceFilter::new('effectType', 'Effect')->setChoices(self::enumChoices(CardEffectType::cases())))
            ->add(ChoiceFilter::new('band', 'Band')->setChoices(self::enumChoices(CardBand::cases())))
            ->add(BooleanFilter::new('active', 'Active'));
    }

    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('slug')->setHelp('Unique, e.g. fresh_legs-high.');
        yield ChoiceField::new('effectType', 'Effect')
            ->setFormType(\Symfony\Component\Form\Extension\Core\Type\EnumType::class)
            ->setFormTypeOptions(['class' => CardEffectType::class, 'choice_label' => static fn (CardEffectType $c) => $c->label()])
            ->formatValue(static fn ($v) => $v?->label())
            ->setHelp('What the card does. Boosts lift the side in the match, money cards pay out, counters cancel an opposing card of their band or lower (Clean Sheet Pact: every opposing Low card).');
        yield ChoiceField::new('band')
            ->setFormType(\Symfony\Component\Form\Extension\Core\Type\EnumType::class)
            ->setFormTypeOptions(['class' => CardBand::class, 'choice_label' => static fn (CardBand $c) => $c->label()])
            ->formatValue(static fn ($v) => $v?->label())
            ->setHelp('Strength: Low, Mid or High. Players only ever see these words, never a figure.');
        yield ChoiceField::new('duration')
            ->setFormType(\Symfony\Component\Form\Extension\Core\Type\EnumType::class)
            ->setFormTypeOptions(['class' => CardDuration::class, 'choice_label' => static fn (CardDuration $c) => $c->value])
            ->formatValue(static fn ($v) => $v?->value)
            ->setHelp('Match = the next tie only. Cup = every tie of the run.');
        yield TextField::new('name')->setRequired(false)->setHelp('Optional. Blank = the app\'s default name for the effect.');
        yield TextField::new('description')->setRequired(false)->hideOnIndex()->setHelp('Optional one-liner. Blank = the app\'s default.');
        yield IntegerField::new('weight', 'Pack weight')->setHelp('How often a pack rolls this card among its band\'s active cards. 0 = never.');
        yield BooleanField::new('active')->renderAsSwitch(true);
        yield Field::new('art', 'Card art')
            ->setFormType(CardArtType::class)
            ->setFormTypeOption('default_for', 'effect')
            ->setRequired(false)
            ->hideOnIndex()
            ->setHelp('The sprite on the card. Any key left on Default uses the effect\'s own default picture.');
    }

    /**
     * @param list<\BackedEnum> $cases
     * @return array<string, string|int>
     */
    private static function enumChoices(array $cases): array
    {
        $out = [];
        foreach ($cases as $case) {
            $out[method_exists($case, 'label') ? $case->label() : $case->value] = $case->value;
        }

        return $out;
    }
}
