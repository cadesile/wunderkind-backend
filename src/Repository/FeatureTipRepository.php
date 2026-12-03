<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\FeatureTip;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<FeatureTip> */
class FeatureTipRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FeatureTip::class);
    }

    /**
     * Active tips that have not ended yet, highest priority first. Tips that have not STARTED
     * are included on purpose: the app keeps this list offline and checks the start date on
     * the device, so a scheduled tip still appears on time for a player who is offline then.
     *
     * @return FeatureTip[]
     */
    public function findServable(\DateTimeImmutable $now): array
    {
        return $this->createQueryBuilder('t')
            ->where('t.isActive = true')
            ->andWhere('t.endsAt IS NULL OR t.endsAt > :now')
            ->setParameter('now', $now)
            ->orderBy('t.priority', 'DESC')
            ->addOrderBy('t.slug', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
