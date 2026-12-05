<?php

declare(strict_types=1);

namespace App\Service\PeoplePack;

use App\Entity\Club;
use App\Entity\CountryPeoplePack;
use App\Enum\PeoplePackKind;
use App\Repository\CountryPeoplePackRepository;
use App\Repository\Location\CountryProfileRepository;
use App\Repository\StarterConfigRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Youth and staff packs (Courtney, 2026-12-04): build, keep in stock, claim.
 *
 * Works like world pack sets. Each live country keeps `StarterConfig::$peoplePackTarget` READY
 * packs of each kind; a device claims one whole; the hourly `app:worldpack:maintain` sweep tops
 * the stock back up and clears served payloads after a grace, so a claimed pack lives on the
 * device only.
 *
 * A claim never fails on supply: with no ready pack the pack is generated on the spot (slower
 * for that one device, which is the world pack's rule too).
 */
class PeoplePackService
{
    /**
     * Bump when a payload's shape changes. Ready packs from an older version are never handed
     * out and are deleted by the next sweep.
     */
    public const PAYLOAD_VERSION = 1;

    /** How long a served payload is kept so a retried claim replays it. */
    public const SERVED_GRACE = '1 hour';

    /** Packs one sweep builds per country per kind, so the first run after deploy stays bounded. */
    public const MAX_BUILDS_PER_SWEEP = 2;

    public function __construct(
        private readonly CountryPeoplePackRepository $packs,
        private readonly CountryProfileRepository $countryProfiles,
        private readonly StarterConfigRepository $starterConfig,
        private readonly YouthPackGenerationService $youthGenerator,
        private readonly StaffPackGenerationService $staffGenerator,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
    ) {}

    public function target(): int
    {
        return $this->starterConfig->getConfig()->getPeoplePackTarget();
    }

    /**
     * Claims a pack of $kind for $club's country and returns it.
     *
     * Same $claimKey from the same club and kind = the same pack again (a retried request after a
     * lost response). Returns null only when the club has no country.
     */
    /**
     * @param string|null $country The save's country when the device sends one (a new game asks
     *                             for its market before the server club for it exists, so the
     *                             resolved club can still be the previous save's). Falls back to
     *                             the club's own country.
     */
    public function claim(Club $club, PeoplePackKind $kind, ?string $claimKey, ?string $country = null): ?CountryPeoplePack
    {
        $country ??= $club->getCountry();
        if ($country === null || $country === '') {
            return null;
        }

        if ($claimKey !== null) {
            $existing = $this->packs->findClaim($club, $kind, $claimKey);
            if ($existing !== null && $existing->getPayload() !== null && $existing->getCountry() === $country) {
                return $existing;
            }
            if ($existing !== null) {
                // Served and cleared after the grace (a key this old is a new request in all but
                // name), or the same key for another country (a new save on the same club before
                // its own club existed). Free the key so the fresh claim below can take it.
                $this->em->getConnection()->executeStatement(
                    'UPDATE country_people_pack SET claim_key = NULL WHERE id = :id',
                    ['id' => (string) $existing->getId()],
                );
            }
        }

        foreach ($this->packs->readyIds($country, $kind, self::PAYLOAD_VERSION) as $id) {
            if ($this->packs->tryClaim($id, $club, $claimKey)) {
                $pack = $this->packs->find($id);
                if ($pack !== null) {
                    $this->em->refresh($pack);

                    return $pack;
                }
            }
        }

        // Nothing ready: build one now and hand it straight over.
        $pack = $this->build($country, $kind);
        $pack->markClaimed($club, $claimKey);
        $this->em->persist($pack);
        $this->em->flush();

        $this->logger->info('people_pack.claim.generated_live', ['country' => $country, 'kind' => $kind->value]);

        return $pack;
    }

    /** Generates one pack (not persisted). */
    public function build(string $country, PeoplePackKind $kind): CountryPeoplePack
    {
        $cfg = $this->starterConfig->getConfig();

        if ($kind === PeoplePackKind::YOUTH) {
            $players = $this->youthGenerator->generate($country, $cfg->getYouthPackSize());
            $payload = ['players' => $players];
            $count   = count($players);
        } else {
            $payload = $this->staffGenerator->generate($country, $cfg->getStaffPackCoachCount(), $cfg->getStaffPackScoutCount());
            $count   = count($payload['coaches']) + count($payload['scouts']);
        }

        return new CountryPeoplePack($country, $kind, self::PAYLOAD_VERSION, $payload, $count);
    }

    /**
     * Builds up to $max ready packs of $kind for $country, never past the target. Returns the
     * number built.
     */
    public function topUp(string $country, PeoplePackKind $kind, int $max = self::MAX_BUILDS_PER_SWEEP): int
    {
        $deficit = $this->target() - $this->packs->countReady($country, $kind, self::PAYLOAD_VERSION);
        $n       = max(0, min($deficit, $max));

        for ($i = 0; $i < $n; $i++) {
            $pack = $this->build($country, $kind);
            $this->em->persist($pack);
            $this->em->flush();
            $this->em->detach($pack);
        }

        return $n;
    }

    /**
     * The hourly sweep: drop stale-version ready packs, clear payloads served more than the
     * grace ago, and top every live country up.
     *
     * @return array{stale: int, cleared: int, built: array<string, array<string, int>>}
     */
    public function maintain(): array
    {
        $stale   = $this->packs->deleteStaleReady(self::PAYLOAD_VERSION);
        $cleared = $this->packs->clearPayloadsClaimedBefore(new \DateTimeImmutable('-' . self::SERVED_GRACE));

        $built = [];
        foreach ($this->countryProfiles->liveCountryCodes() as $country) {
            foreach (PeoplePackKind::cases() as $kind) {
                try {
                    $built[$country][$kind->value] = $this->topUp($country, $kind);
                } catch (\Throwable $e) {
                    // One country's failure must not stop the others, nor the world pack sweep.
                    $this->logger->error('people_pack.top_up.failed', [
                        'country' => $country,
                        'kind'    => $kind->value,
                        'error'   => $e->getMessage(),
                    ]);
                    $built[$country][$kind->value] = 0;
                }
            }
        }

        return ['stale' => $stale, 'cleared' => $cleared, 'built' => $built];
    }
}
