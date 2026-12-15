<?php

declare(strict_types=1);

namespace App\Repository\TournamentCard;

use App\Entity\TournamentCard\CompetitionResultCard;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CompetitionResultCard>
 */
class CompetitionResultCardRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CompetitionResultCard::class);
    }
}
