<?php

declare(strict_types=1);

namespace App\Form\Type;

use App\Service\SponsorLogoFactory;
use Symfony\Component\Form\DataMapperInterface;
use Symfony\Component\Form\FormInterface;

/** @internal Maps the logo config to SponsorLogoType's five fields and back, through the factory. */
final class SponsorLogoDataMapper implements DataMapperInterface
{
    public function __construct(private readonly ?array $fallback = null) {}

    public function mapDataToForms(mixed $viewData, \Traversable $forms): void
    {
        /** @var FormInterface[] $forms */
        $forms = iterator_to_array($forms);
        $config = SponsorLogoFactory::validate(is_array($viewData) ? $viewData : ($this->fallback ?? []));

        foreach (['mark', 'fill', 'accent', 'colour', 'initials'] as $key) {
            $forms[$key]->setData($config[$key]);
        }
    }

    public function mapFormsToData(\Traversable $forms, mixed &$viewData): void
    {
        /** @var FormInterface[] $forms */
        $forms = iterator_to_array($forms);

        $viewData = SponsorLogoFactory::validate([
            'mark'     => $forms['mark']->getData(),
            'fill'     => $forms['fill']->getData(),
            'accent'   => $forms['accent']->getData(),
            'colour'   => $forms['colour']->getData(),
            'initials' => (string) ($forms['initials']->getData() ?? ''),
        ]);
    }
}
