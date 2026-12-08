<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\GuideStep;
use App\Enum\GuideAnchor;
use App\Enum\GuideMoment;
use App\Enum\GuideSignal;
use App\Enum\GuideTarget;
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
 * Comms › Getting started (Courtney, 2026-12-06): the PA's first-season guide. Steps unlock by
 * game week and point at one screen; key moments fire once in season 1.
 *
 * Saved lines reach the app with its config (GET /api/game-config `guideSteps`) and are bundled
 * into the offline config at each build or OTA. The whole guide is switched on or off in Game
 * Config (PA GUIDE). Delete is allowed: the app simply stops seeing the line.
 */
class GuideStepCrudController extends AbstractCrudController
{
    public static function getEntityFqcn(): string
    {
        return GuideStep::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Guide line')
            ->setEntityLabelInPlural('Getting started')
            ->setDefaultSort(['kind' => 'DESC', 'position' => 'ASC'])
            ->setSearchFields(['slug', 'title', 'message'])
            ->setHelp(Crud::PAGE_INDEX, 'The Personal Assistant\'s first-season guide, plus the nav tour that runs straight after SHOW ME AROUND and the tournaments tutorial. Steps unlock by game week, each pointing at one screen, and tick when the player opens it (by the PA\'s button or on their own). Key moments are explained once, the first time they happen in season 1. At most one PA pop-up per week advance. Switch the guide on in Game Config › PA GUIDE. Changes reach the app at its next launch.');
    }

    public function configureActions(Actions $actions): Actions
    {
        return $actions->add(Crud::PAGE_INDEX, Action::DETAIL);
    }

    public function configureFields(string $pageName): iterable
    {
        yield ChoiceField::new('kind', 'Kind')
            ->setChoices(['Step' => GuideStep::KIND_STEP, 'Key moment' => GuideStep::KIND_MOMENT, 'Nav tour stop' => GuideStep::KIND_TOUR, 'Tournaments tutorial part' => GuideStep::KIND_TUTORIAL])
            ->setHelp('Step: part of the week-by-week guide. Key moment: explained once, the first time it happens. Nav tour stop: one stop of the menu tour after SHOW ME AROUND. Tournaments tutorial part: one part of the cup walkthrough.');
        yield IntegerField::new('position', 'Order')
            ->setHelp('Lowest first.');
        yield TextField::new('slug')
            ->setHelp('Stable key, e.g. meet-squad. The app stores progress by it and Amplitude reports it as `step`. Cannot be changed after creation.')
            ->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT);
        yield TextField::new('title', 'Checklist name')
            ->setHelp('Short, e.g. "Meet your squad".');
        yield TextareaField::new('message', 'What the PA says')
            ->setNumOfRows(4)
            ->setHelp('Up to ' . GuideStep::MESSAGE_MAX . ' characters. {club} = club name, {owner} = how the PA addresses the owner, {pa} = the PA\'s first name. Tutorial parts can also use {cup}, {firstPrize}, {championPrize} and {fee} (the open cup the player qualifies for); the first-round-won moment uses {amount} and {next}.');
        yield ChoiceField::new('anchor', 'Points at (tour / tutorial)')
            ->setChoices(GuideAnchor::cases())
            ->setRequired(false)
            ->setFormTypeOption('choice_label', static fn (GuideAnchor $a) => $a->label())
            ->formatValue(static fn ($v) => $v instanceof GuideAnchor ? $v->label() : $v)
            ->setHelp('Tour stops: the menu section spotlighted. Tutorial parts: where the part runs. Parts that need an open cup are left out when the player qualifies for none.');
        yield ChoiceField::new('target', 'Button goes to')
            ->setChoices(GuideTarget::cases())
            ->setFormTypeOption('choice_label', static fn (GuideTarget $t) => $t->label())
            ->formatValue(static fn ($v) => $v instanceof GuideTarget ? $v->label() : $v);
        yield BooleanField::new('isActive', 'Active');

        yield FormField::addFieldset('Details')->hideOnIndex();
        yield TextField::new('buttonLabel', 'Button text')
            ->setRequired(false)
            ->setHelp('E.g. "Set your spending". Empty = "Take me there".')
            ->hideOnIndex();
        yield TextareaField::new('screenNote', 'Note on the target screen')
            ->setRequired(false)
            ->setNumOfRows(2)
            ->setHelp('One line the PA says at the top of the target screen while the step is open. Up to ' . GuideStep::NOTE_MAX . ' characters. Empty = none.')
            ->hideOnIndex();
        yield ChoiceField::new('signal', 'Done when (steps)')
            ->setChoices(GuideSignal::cases())
            ->setRequired(false)
            ->setFormTypeOption('choice_label', static fn (GuideSignal $s) => $s->label())
            ->formatValue(static fn ($v) => $v instanceof GuideSignal ? $v->label() : $v)
            ->hideOnIndex();
        yield IntegerField::new('unlockWeek', 'Unlocks at week (steps)')
            ->setRequired(false)
            ->setHelp('Game week of the save, 1 = from the start. The player can still do a step early from the checklist.');
        yield ChoiceField::new('moment', 'Fires when (key moments)')
            ->setChoices(GuideMoment::cases())
            ->setRequired(false)
            ->setFormTypeOption('choice_label', static fn (GuideMoment $m) => $m->label())
            ->formatValue(static fn ($v) => $v instanceof GuideMoment ? $v->label() : $v);

        yield DateTimeField::new('createdAt')->onlyOnDetail();
        yield DateTimeField::new('updatedAt')->onlyOnDetail();
    }
}
