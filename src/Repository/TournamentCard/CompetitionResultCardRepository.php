<?php

declare(strict_types=1);

namespace App\Repository\TournamentCard;

use App\Entity\TournamentCard\CompetitionResultCard;
use App\Enum\TournamentCard\CardVerdict;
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

    /**
     * Played cards revealed since $since with one of $verdicts, newest first, with the result,
     * fixture, round, competition and template fetched in the same query (the landing page's
     * telemetry feed reads every one of them per row).
     *
     * Every row here belongs to a SETTLED result: a CompetitionResultCard is only written when
     * the tie resolves, which is the moment both sides' cards become public. Cards still waiting
     * on a draw or a result live on OwnerTournamentCard / the entry and are never read here.
     *
     * @param list<CardVerdict> $verdicts
     * @return list<CompetitionResultCard>
     */
    public function findRevealedSince(\DateTimeImmutable $since, array $verdicts, int $limit): array
    {
        return $this->createQueryBuilder('c')
            ->addSelect('r', 'f', 'rd', 'ac', 't')
            ->join('c.result', 'r')
            ->join('r.fixture', 'f')
            ->join('f.round', 'rd')
            ->join('rd.activeCompetition', 'ac')
            ->join('ac.template', 't')
            ->where('c.createdAt >= :since')
            ->andWhere('c.verdict IN (:verdicts)')
            ->setParameter('since', $since)
            ->setParameter('verdicts', $verdicts)
            ->orderBy('c.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /** How many played cards were revealed since $since (every verdict). */
    public function countRevealedSince(\DateTimeImmutable $since): int
    {
        return (int) $this->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->where('c.createdAt >= :since')
            ->setParameter('since', $since)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
