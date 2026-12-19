<?php

declare(strict_types=1);

namespace App\Repository\Share;

use App\Entity\Share\ShareLink;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ShareLink> */
class ShareLinkRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ShareLink::class);
    }

    public function findOneByCode(string $code): ?ShareLink
    {
        return $this->findOneBy(['code' => $code]);
    }

    /** The owner's latest share that was paid the flat reward, for the cooldown. */
    public function findLatestRewarded(User $user): ?ShareLink
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.user = :user')
            ->andWhere('s.rewardPence > 0')
            ->setParameter('user', $user)
            ->orderBy('s.createdAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** @return list<ShareLink> newest first */
    public function findRecentForUser(User $user, int $limit): array
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.user = :user')
            ->setParameter('user', $user)
            ->orderBy('s.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /** @return array{links: int, visits: int, earnedPence: int} */
    public function totalsForUser(User $user): array
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT COUNT(*) AS links, COALESCE(SUM(visit_count), 0) AS visits,
                    COALESCE(SUM(reward_pence + visit_reward_pence), 0) AS earned
               FROM share_link WHERE user_id = :user',
            ['user' => (string) $user->getId()],
        ) ?: [];

        return [
            'links'       => (int) ($row['links'] ?? 0),
            'visits'      => (int) ($row['visits'] ?? 0),
            'earnedPence' => (int) ($row['earned'] ?? 0),
        ];
    }
}
