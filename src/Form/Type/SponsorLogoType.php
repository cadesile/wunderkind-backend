<?php

declare(strict_types=1);

namespace App\Form\Type;

use App\Enum\Appearance\KitColor;
use App\Service\SponsorLogoFactory;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Compound form for a Sponsor's `logo` — the sponsor16 sprite's 5-key config
 * {mark, fill, accent, colour, initials}, stored verbatim in a json column.
 * Sibling of TrophyConfigType, rendered by templates/admin/field/sponsor_logo.html.twig.
 *
 * Unlike a trophy there is no "none" state: every sponsor has a logo, so a null
 * stored value maps to the logo the sponsor already shows (generated from its id),
 * and saving the form stores it. Everything goes through SponsorLogoFactory::validate(),
 * so a tampered POST falls back per key instead of storing something the sprite can't draw.
 *
 * The form's data is the sponsor's stored logo; the entity is read from the parent form
 * only to seed the null case, so an untouched page stores exactly what was on screen.
 */
final class SponsorLogoType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('mark', ChoiceType::class, ['choices' => self::choices(SponsorLogoFactory::MARKS)])
            ->add('fill', ChoiceType::class, ['choices' => self::choices(SponsorLogoFactory::FILLS)])
            ->add('accent', ChoiceType::class, ['choices' => self::choices(SponsorLogoFactory::ACCENTS)])
            ->add('colour', ChoiceType::class, ['choices' => self::colourChoices()])
            ->add('initials', TextType::class, ['required' => false, 'attr' => ['maxlength' => 3]])
            // A mapper per form rather than the shared type instance, so the fallback can never
            // leak from one sponsor's form to another's.
            ->setDataMapper(new SponsorLogoDataMapper($options['fallback_logo']));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null, 'fallback_logo' => null]);
        $resolver->setAllowedTypes('fallback_logo', ['null', 'array']);

        // Same EasyAdmin CollectionType-injection tolerance as TrophyConfigType: `logo` is a
        // Doctrine json column, so EasyAdmin auto-configures it as a collection and injects these.
        $resolver->setDefined(['allow_add', 'allow_delete', 'delete_empty', 'entry_options', 'entry_type']);
    }

    /**
     * @param list<string> $values
     * @return array<string,string> label => value
     */
    private static function choices(array $values): array
    {
        $out = [];
        foreach ($values as $v) {
            $out[ucfirst($v)] = $v;
        }

        return $out;
    }

    /** @return array<string,string> label => hex (the shared 12-colour kit palette) */
    private static function colourChoices(): array
    {
        $out = [];
        foreach (KitColor::cases() as $case) {
            $out[ucwords(strtolower(str_replace('_', ' ', $case->name)))] = $case->value;
        }

        return $out;
    }
}
