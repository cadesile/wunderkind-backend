<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Club;
use App\Entity\CountryPeoplePack;
use App\Enum\PeoplePackKind;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CountryPeoplePack>
 */
class CountryPeoplePackRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CountryPeoplePack::class);
    }

    public function countReady(string $country, PeoplePackKind $kind, int $version): int
    {
        return (int) $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->where('p.country = :c AND p.kind = :k AND p.status = :s AND p.payloadVersion = :v')
            ->setParameter('c', $country)
            ->setParameter('k', $kind)
            ->setParameter('s', CountryPeoplePack::STATUS_READY)
            ->setParameter('v', $version)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** Ids of ready packs, oldest first — the claim order. @return list<string> */
    public function readyIds(string $country, PeoplePackKind $kind, int $version, int $limit = 5): array
    {
        $rows = $this->createQueryBuilder('p')
            ->select('p.id')
            ->where('p.country = :c AND p.kind = :k AND p.status = :s AND p.payloadVersion = :v')
            ->setParameter('c', $country)
            ->setParameter('k', $kind)
            ->setParameter('s', CountryPeoplePack::STATUS_READY)
            ->setParameter('v', $version)
            ->orderBy('p.generatedAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getScalarResult();

        return array_map(static fn (array $r): string => (string) $r['id'], $rows);
    }

    public function findClaim(Club $club, PeoplePackKind $kind, string $claimKey): ?CountryPeoplePack
    {
        return $this->findOneBy(['claimedByClub' => $club, 'kind' => $kind, 'claimKey' => $claimKey]);
    }

    /**
     * Ready / claimed counts per country and kind, for the admin page.
     *
     * @return array<string, array<string, array{ready: int, stale: int, claimed: int}>>
     */
    public function stockByCountry(int $version): array
    {
        $rows = $this->createQueryBuilder('p')
            ->select('p.country AS country, p.kind AS kind, p.status AS status, (CASE WHEN p.payloadVersion = :v THEN 1 ELSE 0 END) AS fresh, COUNT(p.id) AS n')
            ->setParameter('v', $version)
            ->groupBy('p.country, p.kind, p.status, fresh')
            ->getQuery()
            ->getArrayResult();

        $out = [];
        foreach ($rows as $r) {
            $kind = $r['kind'] instanceof PeoplePackKind ? $r['kind']->value : (string) $r['kind'];
            $cell = $out[$r['country']][$kind] ?? ['ready' => 0, 'stale' => 0, 'claimed' => 0];
            if ($r['status'] === CountryPeoplePack::STATUS_CLAIMED) {
                $cell['claimed'] += (int) $r['n'];
            } elseif ((int) $r['fresh'] === 1) {
                $cell['ready'] += (int) $r['n'];
            } else {
                $cell['stale'] += (int) $r['n'];
            }
            $out[$r['country']][$kind] = $cell;
        }

        return $out;
    }

    /** Clears served payloads claimed before $before. Rows stay for the claim replay record. */
    public function clearPayloadsClaimedBefore(\DateTimeImmutable $before): int
    {
        return $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE country_people_pack SET payload = NULL WHERE status = :s AND claimed_at < :b AND payload IS NOT NULL',
            ['s' => CountryPeoplePack::STATUS_CLAIMED, 'b' => $before->format('Y-m-d H:i:s')],
        );
    }

    /** Deletes ready packs built at an older payload version. */
    public function deleteStaleReady(int $version): int
    {
        return $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM country_people_pack WHERE status = :s AND payload_version <> :v',
            ['s' => CountryPeoplePack::STATUS_READY, 'v' => $version],
        );
    }

    /** Deletes a country's unclaimed packs (admin, and the country delete). */
    public function deleteUnclaimedForCountry(string $country): int
    {
        return $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM country_people_pack WHERE country = :c AND status = :s',
            ['c' => $country, 's' => CountryPeoplePack::STATUS_READY],
        );
    }

    /**
     * Atomically moves one READY pack to CLAIMED. False when another claim got there first.
     */
    public function tryClaim(string $id, Club $club, ?string $claimKey): bool
    {
        return $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE country_people_pack SET status = :claimed, claimed_by_club_id = :club, claim_key = :key, claimed_at = NOW() '
            . 'WHERE id = :id AND status = :ready',
            [
                'claimed' => CountryPeoplePack::STATUS_CLAIMED,
                'club'    => (string) $club->getId(),
                'key'     => $claimKey,
                'id'      => $id,
                'ready'   => CountryPeoplePack::STATUS_READY,
            ],
        ) === 1;
    }
}
