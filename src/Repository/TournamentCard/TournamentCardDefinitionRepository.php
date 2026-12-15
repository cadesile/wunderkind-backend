<?php

declare(strict_types=1);

namespace App\Repository\TournamentCard;

use App\Entity\TournamentCard\TournamentCardDefinition;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TournamentCardDefinition>
 */
class TournamentCardDefinitionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TournamentCardDefinition::class);
    }
}
