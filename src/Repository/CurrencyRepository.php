<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Currency;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Currency>
 */
class CurrencyRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Currency::class);
    }

    /** @return Currency[] enabled rows in picker order */
    public function findEnabled(): array
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.isEnabled = true')
            ->orderBy('c.sortOrder', 'ASC')
            ->addOrderBy('c.code', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findByCode(string $code): ?Currency
    {
        return $this->findOneBy(['code' => strtoupper(trim($code))]);
    }

    /**
     * Picker choices for admin forms: label => code, enabled rows only.
     *
     * @return array<string, string>
     */
    public function choices(): array
    {
        $out = [];
        foreach ($this->findEnabled() as $c) {
            $out[self::label($c)] = $c->getCode();
        }

        return $out;
    }

    /**
     * How a currency reads in every admin picker (Courtney, 2026-11-28: show the symbol and
     * the rate against £), e.g. "EUR · Euro · € · £1 = €1.17".
     */
    public static function label(Currency $c): string
    {
        return sprintf('%s · %s · %s · £1 = %s', $c->getCode(), $c->getName(), $c->getSymbol(), self::rateText($c));
    }

    /** "€1.15" or "13.40 kr": the value of £1 in this currency. Mirrors rateText() in location_dashboard.html.twig. */
    public static function rateText(Currency $c): string
    {
        $rate = (float) ($c->isBase() ? 1 : $c->getPerGbp());
        $num  = number_format($rate, $rate >= 100 ? 0 : 2, '.', ',');

        return $c->getSymbolPosition() === Currency::POSITION_SUFFIX
            ? $num . ' ' . $c->getSymbol()
            : $c->getSymbol() . $num;
    }
}
