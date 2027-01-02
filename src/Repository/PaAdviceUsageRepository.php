<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PaAdviceUsage;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\UuidV7;

/**
 * @extends ServiceEntityRepository<PaAdviceUsage>
 */
class PaAdviceUsageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PaAdviceUsage::class);
    }

    /**
     * Spend one of the account's requests for `$day`, unless `$limit` has been reached.
     *
     * ONE statement, so it is atomic: the row is created at 1, or incremented only while it is
     * under the limit. Returns the count after spending, or null when nothing was spent because
     * the account is already at (or over) the limit.
     */
    public function consume(User $user, \DateTimeImmutable $day, int $limit): ?int
    {
        if ($limit <= 0) {
            return null;
        }

        $count = $this->getEntityManager()->getConnection()->fetchOne(
            <<<'SQL'
                INSERT INTO pa_advice_usage (id, user_id, usage_date, requests)
                VALUES (:id, :user, :day, 1)
                ON CONFLICT (user_id, usage_date) DO UPDATE
                    SET requests = pa_advice_usage.requests + 1
                    WHERE pa_advice_usage.requests < :limit
                RETURNING requests
                SQL,
            [
                'id'    => (new UuidV7())->toRfc4122(),
                'user'  => $user->getId()->toRfc4122(),
                'day'   => $day->format('Y-m-d'),
                'limit' => $limit,
            ],
        );

        return $count === false ? null : (int) $count;
    }

    /**
     * Give back one request spent by consume() for `$day`, because the owner got no answer for it.
     *
     * Pass the same `$day` that was spent, so a call that fails just after midnight is returned
     * to the day it came from. Never goes below zero.
     */
    public function refund(User $user, \DateTimeImmutable $day): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE pa_advice_usage SET requests = requests - 1 WHERE user_id = :user AND usage_date = :day AND requests > 0',
            ['user' => $user->getId()->toRfc4122(), 'day' => $day->format('Y-m-d')],
        );
    }

    /** How many requests the account has made on `$day`. */
    public function used(User $user, \DateTimeImmutable $day): int
    {
        $count = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT requests FROM pa_advice_usage WHERE user_id = :user AND usage_date = :day',
            ['user' => $user->getId()->toRfc4122(), 'day' => $day->format('Y-m-d')],
        );

        return $count === false ? 0 : (int) $count;
    }
}
