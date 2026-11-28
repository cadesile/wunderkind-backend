<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Currency;
use App\Repository\CurrencyRepository;
use App\Repository\Location\CountryProfileRepository;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\NumberField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

/**
 * Display currencies and their fixed game rates against GBP (Courtney, 2026-11-28).
 *
 * Money is GBP pence everywhere. These rows only change how the app SHOWS it: the app reads
 * them from GET /api/game-config `currencies` (and its bundled offline copy), so an edit here
 * reaches devices on their next config fetch, and the offline copy at the next build or OTA.
 *
 * GBP is the base and is pinned (rate 1, always enabled, not deletable): it is the fallback
 * the app renders in whenever a save's currency is missing.
 */
class CurrencyCrudController extends AbstractCrudController
{
    public function __construct(
        private readonly CountryProfileRepository $countryProfileRepository,
    ) {}

    public static function getEntityFqcn(): string
    {
        return Currency::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Currency')
            ->setEntityLabelInPlural('Currencies')
            ->setDefaultSort(['sortOrder' => 'ASC', 'code' => 'ASC'])
            ->setPaginatorPageSize(100)
            ->setHelp('index', 'Display currencies. Every value in the game stays in GBP pence; the app multiplies by "Per £1" only when it draws a number. Rates are fixed game rates, not live. Each country picks its currency on Locations &gt; Dashboard.');
    }

    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('code')
            ->setHelp('ISO 4217, e.g. EUR. Fixed once saved: countries and player saves reference it.')
            ->setDisabled($pageName === Crud::PAGE_EDIT);

        yield TextField::new('name');

        yield TextField::new('symbol')->setHelp('Shown beside the amount, e.g. €, US$, kr.');

        yield ChoiceField::new('symbolPosition', 'Symbol position')
            ->setChoices(['Before (€1,200)' => Currency::POSITION_PREFIX, 'After (1,200 kr)' => Currency::POSITION_SUFFIX])
            ->hideOnIndex();

        yield NumberField::new('perGbp', 'Per £1')
            ->setNumDecimals(6)
            ->setStoredAsString()
            ->setHelp('How many units of this currency £1 is worth, e.g. 1.15 for EUR. GBP is always 1.')
            ->hideOnIndex();

        // Index column: the rate read the way the country picker shows it.
        yield TextField::new('rateLabel', '£1 =')
            ->onlyOnIndex()
            ->formatValue(static fn (mixed $v, Currency $c): string => CurrencyRepository::rateText($c));

        yield IntegerField::new('decimals')
            ->setHelp('Decimal places when a value is shown with pence/cents. 0 for JPY, KRW and similar.')
            ->hideOnIndex();

        yield TextField::new('decimalSeparator', 'Decimal separator')->hideOnIndex();
        yield TextField::new('groupSeparator', 'Thousands separator')
            ->setHelp('Usually "," — leave empty for no grouping.')
            ->hideOnIndex();
        yield TextField::new('thousandSuffix', 'Thousands suffix')->setHelp('Compact amounts, e.g. k in €12k.')->hideOnIndex();
        yield TextField::new('millionSuffix', 'Millions suffix')->setHelp('e.g. m in €1.2m.')->hideOnIndex();

        yield TextField::new('countryList', 'Countries')
            ->onlyOnIndex()
            ->formatValue(fn (mixed $v, Currency $c): string => $this->countriesUsing($c) ?: '—');

        yield BooleanField::new('isEnabled', 'Enabled')
            ->setHelp('Disabled currencies are not sent to the app and cannot be picked for a country.');

        yield IntegerField::new('sortOrder', 'Sort')->hideOnIndex();

        yield DateTimeField::new('updatedAt')->onlyOnIndex();
    }

    public function persistEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        if ($entityInstance instanceof Currency) {
            $this->pinBase($entityInstance);
        }
        parent::persistEntity($entityManager, $entityInstance);
    }

    public function updateEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        if ($entityInstance instanceof Currency) {
            $this->pinBase($entityInstance);
        }
        parent::updateEntity($entityManager, $entityInstance);
    }

    public function deleteEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        if ($entityInstance instanceof Currency) {
            if ($entityInstance->isBase()) {
                $this->addFlash('danger', 'GBP is the base currency and cannot be deleted.');

                return;
            }
            $used = $this->countriesUsing($entityInstance);
            if ($used !== '') {
                $this->addFlash('danger', sprintf('%s is used by %s. Pick another currency for those countries first, or disable it instead.', $entityInstance->getCode(), $used));

                return;
            }
        }
        parent::deleteEntity($entityManager, $entityInstance);
    }

    private function pinBase(Currency $currency): void
    {
        if (!$currency->isBase()) {
            return;
        }
        $currency->setPerGbp('1');
        $currency->setIsEnabled(true);
    }

    private function countriesUsing(Currency $currency): string
    {
        $codes = array_map(
            static fn ($p): string => $p->getCode(),
            $this->countryProfileRepository->findBy(['currencyCode' => $currency->getCode()], ['code' => 'ASC']),
        );

        return implode(', ', $codes);
    }
}
