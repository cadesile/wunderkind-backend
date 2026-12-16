<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\FeatureTip;
use App\Enum\FeatureTipScreen;
use App\Enum\FeatureTipTarget;
use App\Enum\FeatureTipTrigger;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

/**
 * Comms › Feature tips (Courtney, 2026-12-03): the lines the owner's Personal Assistant says in
 * its own pop-up to point players at features they may not have tried.
 *
 * Saved tips reach the app with its config at the next launch (GET /api/game-config
 * `featureTips`). The app shows each tip once per player, at most one per app session, after
 * a week advance when the trigger fits. Delete is allowed: the app simply stops seeing the tip.
 */
class FeatureTipCrudController extends AbstractCrudController
{
    public static function getEntityFqcn(): string
    {
        return FeatureTip::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Feature tip')
            ->setEntityLabelInPlural('Feature tips')
            ->setDefaultSort(['isActive' => 'DESC', 'priority' => 'DESC'])
            ->setSearchFields(['slug', 'message'])
            ->setHelp(Crud::PAGE_INDEX, 'Short lines the player\'s Personal Assistant says in a pop-up. After-advance tips point players at a feature: each player sees each one once, at most one per app session. Screen tips (When a screen opens) explain a screen each time it is opened, until the player presses DON\'T SHOW AGAIN. Changes reach the app at its next launch.');
    }

    public function configureActions(Actions $actions): Actions
    {
        return $actions->add(Crud::PAGE_INDEX, Action::DETAIL);
    }

    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('slug')
            ->setHelp('Stable key, e.g. try-tournaments. The app remembers it as "seen" and Amplitude reports it as `tip`. Cannot be changed after creation (that would show the tip to everyone again).')
            ->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT);
        yield TextareaField::new('message', 'What the PA says')
            ->setNumOfRows(4)
            ->setHelp('Plain text in the PA\'s voice, up to ' . FeatureTip::MESSAGE_MAX . ' characters. {club} becomes the club name and {pa} the PA\'s name.');
        yield ChoiceField::new('target', 'Feature')
            ->setChoices(FeatureTipTarget::cases())
            ->setFormTypeOption('choice_label', static fn (FeatureTipTarget $t) => $t->label())
            ->formatValue(static fn ($v) => $v instanceof FeatureTipTarget ? $v->label() : $v)
            ->setHelp('The feature this tip promotes. Used for "only if not used yet", the "Take me there" button and Amplitude.');
        yield ChoiceField::new('trigger', 'When')
            ->setChoices(FeatureTipTrigger::cases())
            ->setFormTypeOption('choice_label', static fn (FeatureTipTrigger $t) => $t->label())
            ->formatValue(static fn ($v) => $v instanceof FeatureTipTrigger ? $v->label() : $v)
            ->setHelp('Checked on the device after each week advance, from the save\'s own data. "When a screen opens" is different: the tip pops up on the screen picked below, once per app session, until the player presses DON\'T SHOW AGAIN (remembered on their account, across saves).');
        yield ChoiceField::new('screen', 'Screen')
            ->setChoices(FeatureTipScreen::cases())
            ->setFormTypeOption('choice_label', static fn (FeatureTipScreen $s) => $s->label())
            ->formatValue(static fn ($v) => $v instanceof FeatureTipScreen ? $v->label() : ($v ?? ''))
            ->setRequired(false)
            ->setHelp('Only for "When a screen opens". If several active tips share a screen, the highest priority shows first; the next one shows after the player dismisses it for good. Week, country and tier filters and "Only if not used yet" are ignored for screen tips (they can open outside a save).');
        yield IntegerField::new('priority')
            ->setHelp('1 to 100. When several tips fit at once, the highest is shown.');
        yield BooleanField::new('isActive', 'Active');

        yield FormField::addFieldset('Who and when')->hideOnIndex();
        yield BooleanField::new('onlyIfUnused', 'Only if not used yet')
            ->renderAsSwitch(false)
            ->setHelp('Skip players who have already opened this feature on their device. Ignored for "General".')
            ->hideOnIndex();
        yield IntegerField::new('minWeek', 'From game week')
            ->setRequired(false)
            ->setHelp('Earliest week of the save: week 1 is the club\'s first week, and it keeps counting across seasons, so 3 means "not in the first two weeks". Empty = any week.')
            ->hideOnIndex();
        yield TextField::new('countriesText', 'Countries')
            ->setRequired(false)
            ->setHelp('Country codes, comma separated, e.g. EN, ES. Empty = every country.')
            ->hideOnIndex();
        yield IntegerField::new('minTier', 'Top tier')
            ->setRequired(false)
            ->setHelp('Highest league the club may be in (1 = top league). Empty = no limit.')
            ->hideOnIndex();
        yield IntegerField::new('maxTier', 'Bottom tier')
            ->setRequired(false)
            ->setHelp('Lowest league the club may be in. Empty = no limit.')
            ->hideOnIndex();
        yield DateTimeField::new('startsAt', 'Starts')
            ->setRequired(false)
            ->setHelp('Empty = straight away.')
            ->hideOnIndex();
        yield DateTimeField::new('endsAt', 'Ends')
            ->setRequired(false)
            ->setHelp('Empty = no end.');
        yield BooleanField::new('showLink', '"Take me there" button')
            ->renderAsSwitch(false)
            ->setHelp('Adds a button that opens the feature. Off = text only (the trial setting).')
            ->hideOnIndex();

        yield DateTimeField::new('createdAt')->onlyOnDetail();
        yield DateTimeField::new('updatedAt')->onlyOnDetail();
    }
}
