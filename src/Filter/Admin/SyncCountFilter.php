<?php

declare(strict_types=1);

namespace App\Filter\Admin;

use App\Entity\SyncRecord;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Filter\FilterInterface;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\FieldDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\FilterDataDto;
use EasyCorp\Bundle\EasyAdminBundle\Filter\FilterTrait;
use EasyCorp\Bundle\EasyAdminBundle\Form\Filter\Type\ChoiceFilterType;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Users by how many syncs their clubs have sent (Courtney, 2026-11-29: "target the
 * most active users").
 *
 * A sync record is one upload from a club's device, so the count across every club a
 * user owns is the closest thing the server has to "how much has this person played".
 * Clubs that were deleted or sold took their sync records with them, so this counts
 * play on the clubs the user owns now.
 *
 * Buckets rather than a range, the same shape as ClubsOwnedFilter, so the rail can
 * show a count beside each one. The property name "syncs" is unmapped on purpose:
 * EasyAdmin passes custom filters an unresolved property through (EntityRepository
 * "needed to support custom filters that use unmapped property names").
 */
final class SyncCountFilter implements FilterInterface
{
    use FilterTrait;

    public const PROPERTY = 'syncs';

    /** label => [min, max|null], inclusive. Key is the checkbox value. */
    public const BUCKETS = [
        '0'      => ['None', 0, 0],
        '1-10'   => ['1 to 10', 1, 10],
        '11-50'  => ['11 to 50', 11, 50],
        '51-200' => ['51 to 200', 51, 200],
        '201+'   => ['Over 200', 201, null],
    ];

    public static function new(
        string $propertyName = self::PROPERTY,
        TranslatableInterface|string|false|null $label = 'Syncs',
    ): self {
        $choices = [];
        foreach (self::BUCKETS as $value => [$name]) {
            $choices[$name] = $value;
        }

        return (new self())
            ->setFilterFqcn(__CLASS__)
            ->setProperty($propertyName)
            ->setLabel($label)
            ->setFormType(ChoiceFilterType::class)
            ->setFormTypeOption('value_type_options', [
                'multiple' => true,
                'choices'  => $choices,
            ]);
    }

    public function apply(QueryBuilder $queryBuilder, FilterDataDto $filterDataDto, ?FieldDto $fieldDto, EntityDto $entityDto): void
    {
        $selected = array_values(array_filter(
            (array) $filterDataDto->getValue(),
            static fn ($v) => \is_string($v) && isset(self::BUCKETS[$v]),
        ));

        if ([] === $selected || \count($selected) >= \count(self::BUCKETS)) {
            return;
        }

        $alias = $filterDataDto->getEntityAlias();
        $or    = $queryBuilder->expr()->orX();

        foreach ($selected as $n => $bucket) {
            [, $min, $max] = self::BUCKETS[$bucket];
            // Fresh aliases per subquery: they all land in one DQL statement.
            // Two comparisons, not BETWEEN: DQL's grammar only allows BETWEEN on an
            // arithmetic expression, and a subquery there is a syntax error (it
            // crashed the 11 to 50 bucket on prod, 2026-11-29).
            $atLeast = \sprintf('(%s) >= %d', self::countSubquery($queryBuilder, $alias, 'bmc_sync_lo_' . $n), $min);
            $or->add(null === $max
                ? $atLeast
                : \sprintf('(%s AND (%s) <= %d)', $atLeast, self::countSubquery($queryBuilder, $alias, 'bmc_sync_hi_' . $n), $max));
        }

        $queryBuilder->andWhere($or);
    }

    /**
     * The bucket each user falls in, for FacetCounter. Each WHEN repeats the count
     * subquery (DQL has no CTE), which the club_id index on sync_record keeps cheap.
     */
    public static function countExpression(QueryBuilder $queryBuilder, string $alias = 'entity'): string
    {
        $whens = [];
        $i     = 0;
        $last  = array_key_last(self::BUCKETS);
        foreach (self::BUCKETS as $value => [, , $max]) {
            if ($value === $last) {
                break;
            }
            $whens[] = \sprintf(
                "WHEN (%s) <= %d THEN '%s'",
                self::countSubquery($queryBuilder, $alias, 'bmc_sync_facet_' . $i++), $max, $value,
            );
        }

        return \sprintf("CASE %s ELSE '%s' END", implode(' ', $whens), $last);
    }

    /** DQL for the number of sync records across every club the user owns. */
    public static function countSubquery(QueryBuilder $queryBuilder, string $alias, string $subAlias): string
    {
        return $queryBuilder->getEntityManager()->createQueryBuilder()
            ->select(\sprintf('COUNT(%s.id)', $subAlias))
            ->from(SyncRecord::class, $subAlias)
            ->join($subAlias . '.club', $subAlias . '_c')
            ->where(\sprintf('%s_c.user = %s', $subAlias, $alias))
            ->getDQL();
    }
}
