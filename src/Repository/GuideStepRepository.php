<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\GuideStep;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<GuideStep> */
class GuideStepRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GuideStep::class);
    }

    /**
     * Active steps and moments in guide order (steps by position, then moments).
     *
     * @return GuideStep[]
     */
    public function findActiveOrdered(): array
    {
        return $this->createQueryBuilder('g')
            ->where('g.isActive = true')
            ->orderBy('g.kind', 'DESC') // 'step' before 'moment'
            ->addOrderBy('g.position', 'ASC')
            ->addOrderBy('g.slug', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
