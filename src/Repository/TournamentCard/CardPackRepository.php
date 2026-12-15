<?php

declare(strict_types=1);

namespace App\Repository\TournamentCard;

use App\Entity\TournamentCard\CardPack;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CardPack>
 */
class CardPackRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CardPack::class);
    }
}
