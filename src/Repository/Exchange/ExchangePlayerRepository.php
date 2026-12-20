<?php

declare(strict_types=1);

namespace App\Repository\Exchange;

use App\Entity\Exchange\ExchangePlayer;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ExchangePlayer>
 */
class ExchangePlayerRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ExchangePlayer::class);
    }

    /**
     * Most active players for the website: most sales first, then most listings, then most bids.
     *
     * @return list<ExchangePlayer>
     */
    public function findMostActive(int $limit = 50): array
    {
        return $this->createQueryBuilder('p')
            ->where('p.timesListed > 0')
            ->orderBy('p.timesSold', 'DESC')
            ->addOrderBy('p.timesListed', 'DESC')
            ->addOrderBy('p.totalBids', 'DESC')
            ->addOrderBy('p.updatedAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
