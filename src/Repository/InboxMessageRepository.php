<?php

namespace App\Repository;

use App\Entity\Club;
use App\Entity\InboxMessage;
use App\Enum\MessageSenderType;
use App\Enum\MessageStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<InboxMessage>
 */
class InboxMessageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, InboxMessage::class);
    }

    /** @return InboxMessage[] */
    public function findByClub(Club $club, int $limit = 50): array
    {
        return $this->createQueryBuilder('m')
            ->andWhere('m.club = :club')
            ->andWhere('m.status != :dismissed')
            ->setParameter('club', $club)
            ->setParameter('dismissed', MessageStatus::DISMISSED)
            ->orderBy('m.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Live (not accepted, not dismissed) Cup inbox notes for this club: how many, and the newest
     * one's time. Sent with every sync reply so the device fetches `/api/inbox` only when this
     * changed (no polling, 2026-12-02). Same "live" rule as the app's `isLiveInboxNote`.
     *
     * @return array{live: int, latestAt: ?string}
     */
    public function competitionInboxSummary(Club $club): array
    {
        $row = $this->createQueryBuilder('m')
            ->select('COUNT(m.id) AS live', 'MAX(m.createdAt) AS latestAt')
            ->andWhere('m.club = :club')
            ->andWhere('m.senderType = :sender')
            ->andWhere('m.status NOT IN (:handled)')
            ->setParameter('club', $club)
            ->setParameter('sender', MessageSenderType::COMPETITION)
            ->setParameter('handled', [MessageStatus::ACCEPTED->value, MessageStatus::DISMISSED->value])
            ->getQuery()
            ->getSingleResult();

        $latest = $row['latestAt'] ?? null;
        if ($latest instanceof \DateTimeInterface) {
            $latest = $latest->format(\DateTimeInterface::ATOM);
        } elseif (is_string($latest) && $latest !== '') {
            $latest = (new \DateTimeImmutable($latest))->format(\DateTimeInterface::ATOM);
        } else {
            $latest = null;
        }

        return ['live' => (int) ($row['live'] ?? 0), 'latestAt' => $latest];
    }

    public function countUnread(Club $club): int
    {
        return (int) $this->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->andWhere('m.club = :club')
            ->andWhere('m.status = :status')
            ->setParameter('club', $club)
            ->setParameter('status', MessageStatus::UNREAD)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function findOneByClubAndId(Club $club, string $id): ?InboxMessage
    {
        return $this->createQueryBuilder('m')
            ->andWhere('m.club = :club')
            ->andWhere('m.id = :id')
            ->setParameter('club', $club)
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
