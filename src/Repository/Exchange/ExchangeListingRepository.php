<?php

declare(strict_types=1);

namespace App\Repository\Exchange;

use App\Entity\Exchange\ExchangeListing;
use App\Entity\Exchange\ExchangePlayer;
use App\Entity\User;
use App\Enum\Exchange\ExchangeListingStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ExchangeListing>
 */
class ExchangeListingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ExchangeListing::class);
    }

    public function countLiveForClub(string $clubId): int
    {
        return (int) $this->createQueryBuilder('l')
            ->select('COUNT(l.id)')
            ->where('l.sellerClubId = :c')
            ->andWhere('l.status = :live')
            ->setParameter('c', $clubId)
            ->setParameter('live', ExchangeListingStatus::LIVE)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function findLiveForPlayer(ExchangePlayer $player): ?ExchangeListing
    {
        return $this->findOneBy(['exchangePlayer' => $player, 'status' => ExchangeListingStatus::LIVE]);
    }

    public function findLiveForSellerPlayer(string $clubId, string $localPlayerId): ?ExchangeListing
    {
        return $this->findOneBy([
            'sellerClubId'        => $clubId,
            'sellerPlayerLocalId' => $localPlayerId,
            'status'              => ExchangeListingStatus::LIVE,
        ]);
    }

    public function findBySellerKey(User $seller, string $key): ?ExchangeListing
    {
        return $this->findOneBy(['seller' => $seller, 'idempotencyKey' => $key]);
    }

    /**
     * Live listings whose clock has run out, oldest first.
     *
     * @return list<ExchangeListing>
     */
    public function findDueToClose(\DateTimeImmutable $now, int $limit = 200): array
    {
        return $this->createQueryBuilder('l')
            ->where('l.status = :live')
            ->andWhere('l.endsAt <= :now')
            ->setParameter('live', ExchangeListingStatus::LIVE)
            ->setParameter('now', $now)
            ->orderBy('l.endsAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Live listings for the app's BROWSE tab and the website, filtered on what the server can see.
     * Ability is never a server filter: stars are relative to each viewer and done on the device.
     *
     * @param array{position?: ?string, minAge?: ?int, maxAge?: ?int, maxPricePence?: ?int, sort?: ?string, excludeSellerId?: ?string} $f
     * @return list<ExchangeListing>
     */
    public function findLive(array $f, \DateTimeImmutable $now, int $limit = 100, int $offset = 0): array
    {
        $qb = $this->createQueryBuilder('l')
            ->where('l.status = :live')
            ->andWhere('l.endsAt > :now')
            ->setParameter('live', ExchangeListingStatus::LIVE)
            ->setParameter('now', $now);

        if (!empty($f['position'])) {
            $qb->andWhere('l.position = :pos')->setParameter('pos', $f['position']);
        }
        if (isset($f['minAge'])) {
            $qb->andWhere('l.ageAtListing >= :minAge')->setParameter('minAge', $f['minAge']);
        }
        if (isset($f['maxAge'])) {
            $qb->andWhere('l.ageAtListing <= :maxAge')->setParameter('maxAge', $f['maxAge']);
        }
        if (isset($f['maxPricePence'])) {
            // The price an owner would pay now: the current bid, or the starting bid before any.
            $qb->andWhere('COALESCE(l.currentBidPence, l.startingBidPence) <= :maxPrice')
               ->setParameter('maxPrice', $f['maxPricePence']);
        }

        switch ($f['sort'] ?? 'ending') {
            case 'newest':
                $qb->orderBy('l.startsAt', 'DESC');
                break;
            case 'price':
                $qb->orderBy('COALESCE(l.currentBidPence, l.startingBidPence)', 'ASC');
                break;
            case 'bids':
                $qb->orderBy('l.bidCount', 'DESC')->addOrderBy('l.endsAt', 'ASC');
                break;
            default:
                $qb->orderBy('l.endsAt', 'ASC');
        }

        return $qb->setFirstResult($offset)->setMaxResults($limit)->getQuery()->getResult();
    }

    public function countLive(\DateTimeImmutable $now): int
    {
        return (int) $this->createQueryBuilder('l')
            ->select('COUNT(l.id)')
            ->where('l.status = :live')
            ->andWhere('l.endsAt > :now')
            ->setParameter('live', ExchangeListingStatus::LIVE)
            ->setParameter('now', $now)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countSold(): int
    {
        return (int) $this->createQueryBuilder('l')
            ->select('COUNT(l.id)')
            ->where('l.status = :sold')
            ->setParameter('sold', ExchangeListingStatus::SOLD)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Completed sales for the website's history, newest first, with a simple text search over
     * the player, the clubs and the owners.
     *
     * @return list<ExchangeListing>
     */
    public function findSoldHistory(?string $query, ?string $position, int $limit, int $offset): array
    {
        $qb = $this->soldHistoryQuery($query, $position)
            ->orderBy('l.endedAt', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit);
        return $qb->getQuery()->getResult();
    }

    public function countSoldHistory(?string $query, ?string $position): int
    {
        return (int) $this->soldHistoryQuery($query, $position)
            ->select('COUNT(l.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function soldHistoryQuery(?string $query, ?string $position): \Doctrine\ORM\QueryBuilder
    {
        $qb = $this->createQueryBuilder('l')
            ->where('l.status = :sold')
            ->setParameter('sold', ExchangeListingStatus::SOLD);
        $query = $query === null ? '' : trim($query);
        if ($query !== '') {
            $qb->andWhere('LOWER(l.playerName) LIKE :q OR LOWER(l.sellerClubName) LIKE :q OR LOWER(l.winnerClubName) LIKE :q
                           OR LOWER(l.sellerOwnerName) LIKE :q OR LOWER(l.winnerOwnerName) LIKE :q')
               ->setParameter('q', '%' . addcslashes(mb_strtolower(mb_substr($query, 0, 60)), '%_\\') . '%');
        }
        if ($position !== null && $position !== '') {
            $qb->andWhere('l.position = :pos')->setParameter('pos', $position);
        }
        return $qb;
    }

    /** @return list<ExchangeListing> every listing of one player, oldest first */
    public function findForPlayer(ExchangePlayer $player): array
    {
        return $this->createQueryBuilder('l')
            ->where('l.exchangePlayer = :p')
            ->setParameter('p', $player)
            ->orderBy('l.startsAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * The seller's own listings the device still needs to see: live ones, and ended ones the
     * seller's device has not collected (paid in, or taken the player back), plus the last 30 days.
     *
     * @return list<ExchangeListing>
     */
    public function findForSeller(User $seller, \DateTimeImmutable $since): array
    {
        return $this->createQueryBuilder('l')
            ->where('l.seller = :u')
            ->andWhere('l.status = :live OR l.sellerCollectedAt IS NULL OR l.endedAt >= :since')
            ->setParameter('u', $seller)
            ->setParameter('live', ExchangeListingStatus::LIVE)
            ->setParameter('since', $since)
            ->orderBy('l.startsAt', 'DESC')
            ->setMaxResults(100)
            ->getQuery()
            ->getResult();
    }

    /**
     * Won listings the buyer has not collected yet, plus the given ids (listings bid on).
     *
     * @param list<string> $ids
     * @return list<ExchangeListing>
     */
    public function findForBuyer(User $buyer, array $ids): array
    {
        $qb = $this->createQueryBuilder('l')
            ->where('l.winner = :u AND l.buyerCollectedAt IS NULL')
            ->setParameter('u', $buyer);
        if ($ids !== []) {
            $qb->orWhere('l.id IN (:ids)')->setParameter('ids', $ids);
        }
        return $qb->orderBy('l.endsAt', 'ASC')->setMaxResults(200)->getQuery()->getResult();
    }
}
