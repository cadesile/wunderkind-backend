<?php

declare(strict_types=1);

namespace App\Repository\TournamentCard;

use App\Entity\TournamentCard\CardPackBand;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CardPackBand>
 */
class CardPackBandRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CardPackBand::class);
    }
}
