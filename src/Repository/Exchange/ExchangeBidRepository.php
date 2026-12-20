<?php

declare(strict_types=1);

namespace App\Repository\Exchange;

use App\Entity\Exchange\ExchangeBid;
use App\Entity\Exchange\ExchangeListing;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ExchangeBid>
 */
class ExchangeBidRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ExchangeBid::class);
    }

    public function findTopBid(ExchangeListing $listing): ?ExchangeBid
    {
        return $this->createQueryBuilder('b')
            ->where('b.listing = :l')
            ->setParameter('l', $listing)
            ->orderBy('b.amountPence', 'DESC')
            ->addOrderBy('b.placedAt', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** @return list<ExchangeBid> highest first */
    public function findForListing(ExchangeListing $listing, int $limit = 50): array
    {
        return $this->createQueryBuilder('b')
            ->where('b.listing = :l')
            ->setParameter('l', $listing)
            ->orderBy('b.amountPence', 'DESC')
            ->addOrderBy('b.placedAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function findByKey(ExchangeListing $listing, string $key): ?ExchangeBid
    {
        return $this->findOneBy(['listing' => $listing, 'idempotencyKey' => $key]);
    }

    /**
     * Every user who bid on a listing, for pushes.
     *
     * @return list<string> user ids
     */
    public function findBidderIds(ExchangeListing $listing): array
    {
        $rows = $this->createQueryBuilder('b')
            ->select('DISTINCT IDENTITY(b.bidder) AS id')
            ->where('b.listing = :l')
            ->setParameter('l', $listing)
            ->getQuery()
            ->getScalarResult();
        return array_values(array_map(static fn (array $r) => (string) $r['id'], $rows));
    }

    /**
     * Distinct bidding clubs per listing, best bid first — for the website's live cards.
     *
     * @param list<string> $listingIds
     * @return array<string, list<array{clubName: string, ownerName: ?string, ownerId: string, country: ?string, amountPence: int}>>
     */
    public function findBiddersByListing(array $listingIds): array
    {
        if ($listingIds === []) {
            return [];
        }
        $conn = $this->getEntityManager()->getConnection();
        $rows = $conn->fetchAllAssociative(
            'SELECT listing_id, bidder_id, bidder_club_id, MAX(amount_pence) AS amount,
                    MAX(bidder_club_name) AS club_name, MAX(bidder_owner_name) AS owner_name, MAX(bidder_club_country) AS country
               FROM exchange_bid
              WHERE listing_id IN (?)
           GROUP BY listing_id, bidder_id, bidder_club_id
           ORDER BY listing_id, amount DESC',
            [$listingIds],
            [\Doctrine\DBAL\ArrayParameterType::STRING],
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r['listing_id']][] = [
                'clubName'    => (string) $r['club_name'],
                'ownerName'   => $r['owner_name'] === null ? null : (string) $r['owner_name'],
                'ownerId'     => (string) $r['bidder_id'],
                'country'     => $r['country'] === null ? null : (string) $r['country'],
                'amountPence' => (int) $r['amount'],
            ];
        }
        return $out;
    }

    /** @return list<string> listing ids this user has bid on */
    public function findListingIdsForBidder(User $user, \DateTimeImmutable $since): array
    {
        $rows = $this->createQueryBuilder('b')
            ->select('DISTINCT IDENTITY(b.listing) AS id')
            ->join('b.listing', 'l')
            ->where('b.bidder = :u')
            ->andWhere('l.endsAt >= :since OR l.status = :live')
            ->setParameter('u', $user)
            ->setParameter('since', $since)
            ->setParameter('live', 'live')
            ->getQuery()
            ->getScalarResult();
        return array_values(array_map(static fn (array $r) => (string) $r['id'], $rows));
    }

    /**
     * This user's best bid on each listing.
     *
     * @param list<string> $listingIds
     * @return array<string, int>
     */
    public function findMyBestBids(User $user, array $listingIds): array
    {
        if ($listingIds === []) {
            return [];
        }
        $rows = $this->createQueryBuilder('b')
            ->select('IDENTITY(b.listing) AS id, MAX(b.amountPence) AS amount')
            ->where('b.bidder = :u')
            ->andWhere('b.listing IN (:ids)')
            ->setParameter('u', $user)
            ->setParameter('ids', $listingIds)
            ->groupBy('b.listing')
            ->getQuery()
            ->getScalarResult();
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r['id']] = (int) $r['amount'];
        }
        return $out;
    }
}
