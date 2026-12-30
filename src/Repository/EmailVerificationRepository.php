<?php

namespace App\Repository;

use App\Entity\EmailVerification;
use App\Entity\User;
use App\Enum\VerificationPurpose;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class EmailVerificationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EmailVerification::class);
    }

    /**
     * Returns the most recent unverified, unexpired record for a user and purpose.
     */
    public function findActiveForUser(User $user, VerificationPurpose $purpose = VerificationPurpose::REGISTRATION): ?EmailVerification
    {
        return $this->createQueryBuilder('ev')
            ->where('ev.user = :user')
            ->andWhere('ev.purpose = :purpose')
            ->andWhere('ev.verifiedAt IS NULL')
            ->andWhere('ev.expiresAt > :now')
            ->setParameter('user', $user)
            ->setParameter('purpose', $purpose)
            ->setParameter('now', new \DateTimeImmutable())
            ->orderBy('ev.createdAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Returns the most recent unverified record regardless of expiry — used for
     * fallback error classification (expired vs locked-out).
     */
    public function findLatestUnverifiedForUser(User $user, VerificationPurpose $purpose = VerificationPurpose::REGISTRATION): ?EmailVerification
    {
        return $this->createQueryBuilder('ev')
            ->where('ev.user = :user')
            ->andWhere('ev.purpose = :purpose')
            ->andWhere('ev.verifiedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('purpose', $purpose)
            ->orderBy('ev.createdAt', 'DESC')
            ->addOrderBy('ev.id', 'DESC') // created_at holds whole seconds; ids are time-ordered
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** How many codes were issued to a user for one purpose since a moment, used or not. */
    public function countIssuedSince(User $user, VerificationPurpose $purpose, \DateTimeImmutable $since): int
    {
        return (int) $this->createQueryBuilder('ev')
            ->select('COUNT(ev.id)')
            ->where('ev.user = :user')
            ->andWhere('ev.purpose = :purpose')
            ->andWhere('ev.createdAt > :since')
            ->setParameter('user', $user)
            ->setParameter('purpose', $purpose)
            ->setParameter('since', $since)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** True when this code is the one that put the account on its current email address. */
    public function wasEmailChangedWith(User $user, string $code): bool
    {
        $last = $this->createQueryBuilder('ev')
            ->where('ev.user = :user')
            ->andWhere('ev.purpose = :purpose')
            ->andWhere('ev.verifiedAt IS NOT NULL')
            ->setParameter('user', $user)
            ->setParameter('purpose', VerificationPurpose::EMAIL_CHANGE)
            ->orderBy('ev.verifiedAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $last instanceof EmailVerification
            && $last->getCode() === $code
            && $last->getPendingEmail() === $user->getEmail();
    }
}
