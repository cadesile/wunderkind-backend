<?php

declare(strict_types=1);

namespace App\Form\Type;

use App\Service\TournamentCard\CardArt;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\DataMapperInterface;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Compound form for a tournament card's or pack band's `art`: the card16 sprite's six keys,
 * each optional ("Default" = keep the card's own default picture for that key). Rendered by
 * templates/admin/field/card_art.html.twig with the card art builder (card-art-widget.js over
 * card-compositor.js, the app's card16.ts bundled), so the preview is what the device draws.
 *
 * `default_for` tells the widget which default picture to lay the stored keys over:
 * 'effect' reads the form's effectType select, 'band' reads its band select.
 */
final class CardArtType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        foreach (CardArt::options() as $key => $values) {
            $choices = ['Default' => ''];
            foreach ($values as $v) {
                $choices[ucfirst($v)] = $v;
            }
            $builder->add($key, ChoiceType::class, ['choices' => $choices, 'required' => false, 'placeholder' => false]);
        }
        foreach (['colour', 'ground'] as $key) {
            $builder->add($key, ChoiceType::class, ['choices' => ['Default' => ''] + CardArt::colourChoices(), 'required' => false, 'placeholder' => false]);
        }

        $builder->setDataMapper(new class () implements DataMapperInterface {
            public function mapDataToForms(mixed $viewData, \Traversable $forms): void
            {
                $config = CardArt::validate(is_array($viewData) ? $viewData : null) ?? [];
                foreach (iterator_to_array($forms) as $key => $form) {
                    $form->setData($config[$key] ?? '');
                }
            }

            public function mapFormsToData(\Traversable $forms, mixed &$viewData): void
            {
                $raw = [];
                foreach (iterator_to_array($forms) as $key => $form) {
                    $raw[$key] = (string) ($form->getData() ?? '');
                }
                $viewData = CardArt::validate($raw);
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null, 'required' => false, 'default_for' => 'effect']);
        $resolver->setAllowedValues('default_for', ['effect', 'band']);
        // `art` is a Doctrine json column, so EasyAdmin auto-configures it as a collection and
        // injects these; same tolerance as SponsorLogoType.
        $resolver->setDefined(['allow_add', 'allow_delete', 'delete_empty', 'entry_options', 'entry_type']);
    }

    public function buildView(\Symfony\Component\Form\FormView $view, \Symfony\Component\Form\FormInterface $form, array $options): void
    {
        $view->vars['default_for'] = $options['default_for'];
    }

    public function getBlockPrefix(): string
    {
        return 'card_art';
    }
}
