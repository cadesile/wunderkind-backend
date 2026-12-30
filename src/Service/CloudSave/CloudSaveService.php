<?php

declare(strict_types=1);

namespace App\Service\CloudSave;

use App\Entity\Club;
use App\Entity\CloudSave;
use App\Entity\CloudSaveRevision;
use App\Entity\User;
use App\Repository\CloudSaveRepository;
use App\Repository\GameConfigRepository;
use App\Service\ClubWriteLock;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Pushing a club's save file to the cloud and pulling it onto another phone.
 * The API is described in docs/api/cloud-saves.md.
 *
 * Pushing needs the account's cloud saves switch. Pulling, moving to another phone and deleting
 * do not: a player whose access has ended can still get their club back.
 */
class CloudSaveService
{
    /** Copies kept per club: the current one and two to fall back on. */
    public const KEEP_REVISIONS = 3;
    /** A mature save is about 40 MB (device figure, October 2026). */
    public const MAX_BYTES = 200 * 1024 * 1024;
    private const LINK_LIFETIME = '+30 minutes';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CloudSaveRepository    $saves,
        private readonly CloudSaveStorage       $storage,
        private readonly GameConfigRepository   $gameConfig,
        private readonly ClubWriteLock          $lock,
        private readonly LoggerInterface        $logger,
    ) {}

    /** @return array<string, mixed> */
    public function overview(User $user): array
    {
        return [
            'enabled'    => $user->hasCloudSaves(),
            'until'      => $user->getCloudSavesUntil()?->format(\DateTimeInterface::ATOM),
            'available'  => $this->storage->isConfigured(),
            'registered' => !User::isGuestEmail($user->getEmail()),
            'limit'      => $this->limit(),
            'saves'      => array_map(
                fn (array $row): array => $this->describe(...$row),
                $this->saves->findUploadedByUser($user),
            ),
        ];
    }

    /**
     * Ask to push. Answers with the link to send the file to; nothing changes until complete().
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public function beginPush(
        User $user,
        Club $club,
        string $deviceId,
        string $deviceName,
        int $baseRevision,
        bool $takeOver,
        int $sizeBytes,
        string $md5,
        int $dbVersion,
        string $appVersion,
        array $meta,
    ): array {
        $this->assertMayPush($user, $club);
        if ($sizeBytes > self::MAX_BYTES) {
            throw new CloudSaveException('too_large', 422);
        }

        return $this->lock->run($club, function () use (
            $user, $club, $deviceId, $deviceName, $baseRevision, $takeOver, $sizeBytes, $md5, $dbVersion, $appVersion, $meta,
        ): array {
            $save = $this->saves->findByClub($club);
            if ($save === null) {
                $save = new CloudSave($club);
                $this->em->persist($save);
            }
            $this->assertRoom($user, $save);
            $this->assertInOrder($save, $deviceId, $baseRevision, $takeOver);

            $upload = new CloudSaveRevision(
                $save, $baseRevision, $takeOver, $sizeBytes, $md5, $dbVersion, $appVersion, $meta, $deviceId, $deviceName,
            );
            $this->em->persist($upload);
            $this->em->flush();

            return [
                'uploadId'  => (string) $upload->getId(),
                'uploadUrl' => $this->storage->uploadUrl($upload->getObjectKey(), new \DateTimeImmutable(self::LINK_LIFETIME)),
            ];
        });
    }

    /**
     * The file has been sent. Checks that all of it arrived, then makes it the current copy and
     * this phone the one playing the club. Safe to send again if the answer was lost.
     *
     * @return array<string, mixed> the save
     */
    public function completePush(User $user, Club $club, string $uploadId): array
    {
        return $this->lock->run($club, function () use ($user, $club, $uploadId): array {
            $upload = Uuid::isValid($uploadId) ? $this->em->find(CloudSaveRevision::class, Uuid::fromString($uploadId)) : null;
            if ($upload === null || !$upload->getCloudSave()->getClub()->getId()->equals($club->getId())) {
                throw new CloudSaveException('upload_not_found', 404);
            }
            $save = $upload->getCloudSave();
            if ($upload->getRevision() !== null) {
                return $this->describe($save, $this->saves->findCurrentRevision($save) ?? $upload);
            }

            // Again, because the switch, the limit or the phone may have changed during the upload.
            $this->assertMayPush($user, $club);
            $this->em->refresh($save);
            $this->assertRoom($user, $save);
            $this->assertInOrder($save, $upload->getDeviceId(), $upload->getBaseRevision(), $upload->isTakeOver());

            $file = $this->storage->stat($upload->getObjectKey());
            if ($file === null || $file['size'] !== $upload->getSizeBytes() || $file['md5'] !== $upload->getMd5()) {
                throw new CloudSaveException('upload_incomplete', 409);
            }

            $upload->complete($save->advanceRevision());
            $save->holdBy($upload->getDeviceId(), $upload->getDeviceName());
            $this->em->flush();
            $this->dropOldRevisions($save);

            return $this->describe($save, $upload);
        });
    }

    /** @return array{url: string, save: array<string, mixed>} a link to the current copy */
    public function pull(Club $club): array
    {
        $this->assertStorage();
        [$save, $revision] = $this->current($club);

        return [
            'url'  => $this->storage->downloadUrl($revision->getObjectKey(), new \DateTimeImmutable(self::LINK_LIFETIME)),
            'save' => $this->describe($save, $revision),
        ];
    }

    /**
     * The pulled copy is installed on this phone, so this phone plays the club from here on.
     * Refused when a newer copy was pushed meanwhile: this phone has the wrong one.
     *
     * @return array<string, mixed> the save
     */
    public function claim(Club $club, string $deviceId, string $deviceName, int $revision): array
    {
        return $this->lock->run($club, function () use ($club, $deviceId, $deviceName, $revision): array {
            [$save, $current] = $this->current($club);
            if ($revision !== $save->getCurrentRevision()) {
                throw new CloudSaveException('conflict', 409, $save);
            }
            $save->holdBy($deviceId, $deviceName);
            $this->em->flush();

            return $this->describe($save, $current);
        });
    }

    /** Remove the club from the cloud. Whatever is on the player's phones stays, and any may play it. */
    public function delete(Club $club): void
    {
        $this->lock->run($club, function () use ($club): void {
            $save = $this->saves->findByClub($club);
            if ($save === null) {
                return;
            }
            $revisions = $this->em->getRepository(CloudSaveRevision::class)->findBy(['cloudSave' => $save]);
            foreach ($revisions as $revision) {
                $this->em->remove($revision);
            }
            $this->em->remove($save);
            $this->em->flush();
            foreach ($revisions as $revision) {
                $this->deleteFile($revision->getObjectKey());
            }
        });
    }

    /**
     * Delete stored files that no save points to: uploads that were never finished, and the files
     * of deleted clubs and accounts. A day's grace covers an upload in progress.
     *
     * @return int files deleted
     */
    public function sweep(): int
    {
        if (!$this->storage->isConfigured()) {
            return 0;
        }
        $cutoff = new \DateTimeImmutable('-1 day');
        $this->em->createQuery(
            'DELETE FROM ' . CloudSaveRevision::class . ' r WHERE r.revision IS NULL AND r.createdAt < :cutoff',
        )->execute(['cutoff' => $cutoff]);

        $known = array_flip($this->em->getConnection()->fetchFirstColumn('SELECT object_key FROM cloud_save_revision'));
        $count = 0;
        foreach ($this->storage->all() as $key => $writtenAt) {
            if (!isset($known[$key]) && $writtenAt < $cutoff) {
                $this->storage->delete($key);
                ++$count;
            }
        }

        return $count;
    }

    /** @return array<string, mixed> */
    public function describe(CloudSave $save, ?CloudSaveRevision $revision = null): array
    {
        $revision ??= $this->saves->findCurrentRevision($save);

        return [
            'clubId'     => (string) $save->getClub()->getId(),
            'clubName'   => $save->getClub()->getName(),
            'revision'   => $save->getCurrentRevision(),
            'savedAt'    => $revision?->getCompletedAt()?->format(\DateTimeInterface::ATOM),
            'sizeBytes'  => $revision?->getSizeBytes(),
            'md5'        => $revision?->getMd5(),
            'dbVersion'  => $revision?->getDbVersion(),
            'appVersion' => $revision?->getAppVersion(),
            'meta'       => (object) ($revision?->getMeta() ?? []),
            'holder'     => $save->getHolderDeviceId() === null ? null : [
                'deviceId'   => $save->getHolderDeviceId(),
                'deviceName' => $save->getHolderDeviceName(),
                'since'      => $save->getHeldSince()?->format(\DateTimeInterface::ATOM),
            ],
        ];
    }

    private function limit(): int
    {
        return max(0, (int) ($this->gameConfig->getConfig()->getResolvedClientTuning()['cloudSaveLimit'] ?? 2));
    }

    private function assertStorage(): void
    {
        if (!$this->storage->isConfigured()) {
            throw new CloudSaveException('unavailable', 503);
        }
    }

    private function assertMayPush(User $user, Club $club): void
    {
        $this->assertStorage();
        if (!$user->hasCloudSaves()) {
            throw new CloudSaveException('cloud_saves_off', 402);
        }
        if (User::isGuestEmail($user->getEmail())) {
            throw new CloudSaveException('register_first', 409);
        }
        if ($club->isLiquidated()) {
            throw new CloudSaveException('club_closed', 409);
        }
    }

    /** A club already in the cloud can always be pushed again, even if the limit was lowered since. */
    private function assertRoom(User $user, CloudSave $save): void
    {
        if ($save->getCurrentRevision() === 0 && \count($this->saves->findUploadedByUser($user)) >= $this->limit()) {
            throw new CloudSaveException('limit_reached', 409);
        }
    }

    /**
     * Only the phone playing the club may push, and only on top of the copy it last pushed or
     * pulled. Otherwise one phone's weeks would silently replace the other's, so the player is
     * asked; `takeOver` is their answer.
     */
    private function assertInOrder(CloudSave $save, string $deviceId, int $baseRevision, bool $takeOver): void
    {
        if ($takeOver) {
            return;
        }
        if ($save->isHeldElsewhere($deviceId)) {
            throw new CloudSaveException('held_elsewhere', 409, $save);
        }
        // 0: the cloud copy was deleted, so there is nothing to replace.
        if ($save->getCurrentRevision() !== 0 && $baseRevision !== $save->getCurrentRevision()) {
            throw new CloudSaveException('conflict', 409, $save);
        }
    }

    /** @return array{0: CloudSave, 1: CloudSaveRevision} */
    private function current(Club $club): array
    {
        $save     = $club->isLiquidated() ? null : $this->saves->findByClub($club);
        $revision = $save === null ? null : $this->saves->findCurrentRevision($save);
        if ($save === null || $revision === null) {
            throw new CloudSaveException('not_found', 404);
        }

        return [$save, $revision];
    }

    private function dropOldRevisions(CloudSave $save): void
    {
        $old = $this->em->createQueryBuilder()
            ->select('r')->from(CloudSaveRevision::class, 'r')
            ->where('r.cloudSave = :save')
            ->andWhere('r.revision <= :last')
            ->setParameter('save', $save)
            ->setParameter('last', $save->getCurrentRevision() - self::KEEP_REVISIONS)
            ->getQuery()->getResult();
        foreach ($old as $revision) {
            $this->em->remove($revision);
        }
        $this->em->flush();
        foreach ($old as $revision) {
            $this->deleteFile($revision->getObjectKey());
        }
    }

    /** Best effort: whatever is left behind goes in the daily sweep. */
    private function deleteFile(string $key): void
    {
        if (!$this->storage->isConfigured()) {
            return;
        }
        try {
            $this->storage->delete($key);
        } catch (\Throwable $e) {
            $this->logger->info('cloud_save.delete_failed', ['key' => $key, 'exception' => $e]);
        }
    }
}
