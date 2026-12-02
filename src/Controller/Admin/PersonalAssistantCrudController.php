<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\PersonalAssistant;
use App\Enum\Appearance\HairColor;
use App\Enum\Appearance\KitColor;
use App\Enum\Appearance\LipColor;
use App\Enum\PersonalAssistantTone;
use App\Form\Type\AppearanceType;
use App\Service\PersonalAssistant\PaAppearance;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\CodeEditorField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

/**
 * World › Personal assistants: the PA roster owners choose from (Courtney, 2026-11-27).
 *
 * Create, edit and activate/deactivate. DELETE IS HIDDEN: a PA can be the stored choice of any
 * number of owners, and switching it off already removes it from the app (owners fall back to
 * the first active PA). The slug is locked after creation for the same reason.
 */
class PersonalAssistantCrudController extends AbstractCrudController
{
    public static function getEntityFqcn(): string
    {
        return PersonalAssistant::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Personal assistant')
            ->setEntityLabelInPlural('Personal assistants')
            ->setDefaultSort(['sortOrder' => 'ASC', 'slug' => 'ASC'])
            ->addFormTheme('admin/form/appearance_theme.html.twig')
            // The edit page adds the "Test advice" panel below the form (PersonalAssistantTestController).
            ->overrideTemplate('crud/edit', 'admin/personal_assistant_edit.html.twig')
            ->setHelp(Crud::PAGE_INDEX, 'The PAs owners can choose in the app. Switch one off rather than deleting it; owners who chose it fall back to the first active PA.');
    }

    public function configureActions(Actions $actions): Actions
    {
        return $actions
            ->disable(Action::DELETE, Action::BATCH_DELETE)
            ->add(Crud::PAGE_INDEX, Action::DETAIL);
    }

    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('slug')
            ->setHelp('Stable key the app stores as the owner\'s choice, e.g. pa-marcus. Lowercase letters, digits and hyphens. Cannot be changed after creation.')
            ->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT);
        yield TextField::new('name')
            ->setHelp('Display name shown in the app.');
        yield ChoiceField::new('gender')
            ->setChoices(['Male' => 'male', 'Female' => 'female']);
        yield ChoiceField::new('pronoun')
            ->setChoices(['He' => 'he', 'She' => 'she', 'They' => 'they'])
            ->setHelp('Used in the app\'s template text.')
            ->hideOnIndex();
        yield ChoiceField::new('tone')
            ->setChoices(PersonalAssistantTone::cases())
            ->setFormTypeOption('choice_label', fn (PersonalAssistantTone $t) => ucfirst($t->value))
            ->formatValue(fn ($v) => $v instanceof PersonalAssistantTone ? ucfirst($v->value) : $v)
            ->setHelp('Which family of offline template text the app uses for this PA. A new tone needs app template keys; until then the app uses its neutral wording.');
        yield TextareaField::new('description')
            ->setHelp('Player-facing, shown in the PA picker. 1 to 2 sentences, up to 300 characters.')
            ->hideOnIndex();
        yield TextareaField::new('personalityPrompt', 'Personality prompt')
            ->setNumOfRows(10)
            ->setHelp('Sent to the AI with every advice call for this PA, as the voice brief. Describe who they are and how they talk. The safety rules (use only the game\'s figures, keep it short, no real-world advice) live in code and always apply. Never shown to players. Up to ' . PersonalAssistant::PERSONALITY_PROMPT_MAX . ' characters.')
            ->hideOnIndex();
        yield TextField::new('outOfOfficeMessage', 'Out-of-office line')
            ->setRequired(false)
            ->setHelp('Short in-character line shown when the AI wording is unavailable. Up to 200 characters.')
            ->hideOnIndex();
        yield IntegerField::new('sortOrder', 'Sort order')
            ->setHelp('Picker order; the lowest active one is the default for owners who have not chosen.');
        yield BooleanField::new('isActive', 'Active');

        // ── Avatar (2026-12-01) ───────────────────────────────────────────────────────────────
        // Kept last so the editor is the big block at the bottom, and BEFORE the seed field so an
        // untouched editor is compared against the PA's current seed (see setAppearanceEditor()).
        yield FormField::addFieldset('Avatar', 'fa fa-user-circle')
            ->setHelp('Every part of the pixel avatar the app draws for this PA. The app shows exactly this look; devices that are offline keep the last look they downloaded.')
            ->hideOnIndex();
        yield Field::new('appearanceEditor', 'Look')
            ->setFormType(AppearanceType::class)
            ->setFormTypeOptions([
                'person_type'  => 'staff',
                'free_colours' => true,
                'with_build'   => true,
                'palettes'     => self::palettes(),
            ])
            ->onlyOnForms();
        yield TextField::new('appearanceSeed', 'Appearance seed')
            ->setHelp('The generated look the editor starts from. It only shows in the app while no custom look is saved: change it (and leave the editor alone) to roll a new face, or tick "Go back to the seeded look" below.')
            ->hideOnIndex();
        yield BooleanField::new('useSeededLook', 'Go back to the seeded look')
            ->renderAsSwitch(false)
            ->setHelp('Throws away the saved look on save, so the app draws the seed again.')
            ->onlyOnForms();
        yield CodeEditorField::new('appearanceOverridesJson', 'Legacy appearance overrides')
            ->setLanguage('js')
            ->setHelp('Old partial overrides on top of the seed. Only used while no custom look is saved.')
            ->onlyOnDetail();
        yield DateTimeField::new('updatedAt')->onlyOnDetail();
    }

    /**
     * Suggested swatches for the avatar's free colours. Any hex is allowed (there is a colour
     * picker too); these are the app's own palettes, executive suit and tie tones first.
     *
     * @return array<string, list<string>>
     */
    private static function palettes(): array
    {
        $kit = array_map(static fn (KitColor $c): string => $c->value, KitColor::cases());
        $clothes = array_values(array_unique([...PaAppearance::SUIT_COLOURS, ...PaAppearance::TIE_COLOURS, ...$kit]));

        return [
            'hairColor' => [...array_map(static fn (HairColor $c): string => $c->value, HairColor::cases()), '#2b2b2b', '#7a7d85', '#a3324f', '#d46aa0', '#3f6fd1'],
            'lip'       => array_map(static fn (LipColor $c): string => $c->value, LipColor::cases()),
            'primary'   => $clothes,
            'secondary' => $clothes,
        ];
    }
}
