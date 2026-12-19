<?php

declare(strict_types=1);

namespace App\Repository\Share;

use App\Entity\Share\ShareVisit;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ShareVisit> */
class ShareVisitRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ShareVisit::class);
    }

    /** Paid visits for this owner since a moment (the start of the UTC day, for the cap). */
    public function countPaidForOwnerSince(User $user, \DateTimeImmutable $since): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM share_visit WHERE owner_id = :owner AND created_at >= :since AND reward_pence > 0',
            ['owner' => (string) $user->getId(), 'since' => $since->format('Y-m-d H:i:s')],
        );
    }
}
