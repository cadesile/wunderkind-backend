<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Club;
use App\Entity\CloudSave;
use App\Entity\CloudSaveRevision;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CloudSave> */
class CloudSaveRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CloudSave::class);
    }

    public function findByClub(Club $club): ?CloudSave
    {
        return $this->findOneBy(['club' => $club]);
    }

    /**
     * The account's cloud saves with something uploaded, newest first. A liquidated club is left
     * out: pulling it would bring back a club the owner has lost.
     *
     * @return list<array{0: CloudSave, 1: CloudSaveRevision}>
     */
    public function findUploadedByUser(User $user): array
    {
        /** @var CloudSaveRevision[] $revisions */
        $revisions = $this->getEntityManager()->createQueryBuilder()
            ->select('r', 's', 'c')
            ->from(CloudSaveRevision::class, 'r')
            ->join('r.cloudSave', 's')
            ->join('s.club', 'c')
            ->where('c.user = :user')
            ->andWhere('c.liquidatedAt IS NULL')
            ->andWhere('r.revision = s.currentRevision')
            ->orderBy('r.completedAt', 'DESC')
            ->setParameter('user', $user)
            ->getQuery()
            ->getResult();

        return array_map(static fn (CloudSaveRevision $r): array => [$r->getCloudSave(), $r], $revisions);
    }

    public function findCurrentRevision(CloudSave $save): ?CloudSaveRevision
    {
        return $save->getCurrentRevision() === 0 ? null : $this->getEntityManager()
            ->getRepository(CloudSaveRevision::class)
            ->findOneBy(['cloudSave' => $save, 'revision' => $save->getCurrentRevision()]);
    }
}
