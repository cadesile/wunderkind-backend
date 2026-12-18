<?php

declare(strict_types=1);

namespace App\Form\Type;

use App\Service\TournamentLogoFactory;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Compound form for a Tournament's `logo` — the tournament16 sprite's 5-key config
 * {mark, fill, accent, colour, initials}, stored verbatim in a json column.
 * Sibling of TrophyConfigType, rendered by templates/admin/field/tournament_logo.html.twig.
 *
 * Unlike a trophy there is no "none" state: every tournament has a logo, so a null
 * stored value maps to the logo the tournament already shows (generated from its id),
 * and saving the form stores it. Everything goes through TournamentLogoFactory::validate(),
 * so a tampered POST falls back per key instead of storing something the sprite can't draw.
 *
 * The form's data is the tournament's stored logo; the entity is read from the parent form
 * only to seed the null case, so an untouched page stores exactly what was on screen.
 */
final class TournamentLogoType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('mark', ChoiceType::class, ['choices' => self::choices(TournamentLogoFactory::MARKS)])
            ->add('fill', ChoiceType::class, ['choices' => self::choices(TournamentLogoFactory::FILLS)])
            ->add('accent', ChoiceType::class, ['choices' => self::choices(TournamentLogoFactory::ACCENTS)])
            // Free #rrggbb (not the sponsor builder's 12-swatch choice), so the logo can take the template's
            // primary brand colour. The swatches are still offered by the widget; the factory validates.
            ->add('colour', TextType::class, ['attr' => ['maxlength' => 7]])
            ->add('initials', TextType::class, ['required' => false, 'attr' => ['maxlength' => 3]])
            // A mapper per form rather than the shared type instance, so the fallback can never
            // leak from one tournament's form to another's.
            ->setDataMapper(new TournamentLogoDataMapper($options['fallback_logo']));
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
}
