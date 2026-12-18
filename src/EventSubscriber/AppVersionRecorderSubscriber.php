<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use App\Service\AppVersion;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Records which app release each account uses (Courtney, 2026-12-18), so admin notices can be
 * targeted by release ("everyone on 1.3.1: please update to 1.3.2").
 *
 * Every app request from 1.3.2 on sends `X-App-Version` and `X-App-Platform`. After the
 * response has gone (kernel.terminate, so the player never waits on it), an authenticated
 * /api/ request copies them onto the user row. The user entity is already loaded by the JWT
 * firewall, so an unchanged version seen within the last hour costs no query at all; otherwise
 * it is one UPDATE by primary key through DBAL, which never flushes anything else the request
 * left in the entity manager.
 *
 * Login itself carries no user token yet; the first authenticated call after it records.
 */
final class AppVersionRecorderSubscriber implements EventSubscriberInterface
{
    private const REFRESH_SECONDS = 3600;

    public function __construct(
        private readonly Security $security,
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::TERMINATE => 'onKernelTerminate'];
    }

    public function onKernelTerminate(TerminateEvent $event): void
    {
        $request = $event->getRequest();
        if (!str_starts_with($request->getPathInfo(), '/api/') || $event->getResponse()->getStatusCode() >= 500) {
            return;
        }

        $version = AppVersion::normalise($request->headers->get(AppVersion::HEADER));
        if ($version === null) {
            return;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return;
        }

        $platform = AppVersion::normalisePlatform($request->headers->get(AppVersion::PLATFORM_HEADER));
        $now      = new \DateTimeImmutable();
        $seenAt   = $user->getLastAppVersionAt();

        if ($user->getLastAppVersion() === $version
            && $user->getLastAppPlatform() === $platform
            && $seenAt !== null
            && $now->getTimestamp() - $seenAt->getTimestamp() < self::REFRESH_SECONDS) {
            return;
        }

        try {
            $this->connection->executeStatement(
                'UPDATE "user" SET last_app_version = ?, last_app_platform = ?, last_app_version_at = ? WHERE id = ?',
                [$version, $platform, $now->format('Y-m-d H:i:sP'), (string) $user->getId()],
            );
            $user->setLastAppVersion($version);
            $user->setLastAppPlatform($platform);
            $user->setLastAppVersionAt($now);
        } catch (\Throwable $e) {
            // Bookkeeping only: never let it break a request that has already been answered.
            $this->logger->warning('Could not record app version', ['error' => $e->getMessage()]);
        }
    }
}
