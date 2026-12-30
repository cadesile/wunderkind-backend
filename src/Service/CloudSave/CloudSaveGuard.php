<?php

declare(strict_types=1);

namespace App\Service\CloudSave;

use App\Entity\Club;
use App\Entity\CloudSave;
use App\Repository\CloudSaveRepository;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * One phone plays a club at a time (Courtney, 2026-12-30).
 *
 * The phone playing a club is the one that last pushed it or pulled it. Weeks sent by any other
 * phone are refused, so two copies of a club cannot both move it on. The rule starts with a
 * club's first cloud save; a club that has never been pushed can only be on one phone.
 *
 * Builds from before cloud saves send no device id. They cannot pull a save either, so they are
 * let through as before.
 */
class CloudSaveGuard
{
    public const DEVICE_ID_HEADER = 'X-Device-Id';
    public const REFUSAL = 'cloud_save_held_elsewhere';

    public function __construct(
        private readonly CloudSaveRepository $saves,
        private readonly RequestStack        $requestStack,
    ) {}

    /** The save another phone holds, or null when this request may write to the club. */
    public function heldElsewhere(Club $club): ?CloudSave
    {
        $deviceId = trim((string) $this->requestStack->getCurrentRequest()?->headers->get(self::DEVICE_ID_HEADER));
        if ($deviceId === '') {
            return null;
        }
        $save = $this->saves->findByClub($club);

        return $save?->isHeldElsewhere($deviceId) ? $save : null;
    }
}
