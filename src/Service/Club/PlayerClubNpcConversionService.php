<?php

declare(strict_types=1);

namespace App\Service\Club;

use App\Entity\Club\ClubSale;
use App\Entity\Location\LandPlot;
use App\Entity\Location\Location;
use App\Entity\NpcClub;
use App\Enum\Formation;
use App\Repository\NpcClubRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A sold player club joins the NPC club list (Courtney, 2026-12-01: "I want to try something").
 *
 * The club, as the player sold it (name, kit and badge, reputation, balance, facilities, stadium,
 * squad), REPLACES an existing NPC club in the same division: same country, same tier. The NPC
 * row is overwritten in place rather than deleted and re-created, so its league, its tier and
 * every row pointing at it (world pack runs) stay intact. What the row was before is kept in
 * `player_origin.replaced`.
 *
 * The new NPC club stands where the player built it: on the player's plot in the player's town,
 * which the sale released (the club's price includes its land). With no plot on record it keeps
 * the replaced club's ground.
 *
 * Which NPC club goes: a random NPC-generated club in the division; when every club there is
 * already player-built, the one sold longest ago. No club in the division at all: nothing is
 * replaced, and the sale still completes (the player was paid; the outcome is logged and
 * recorded on the sale).
 *
 * Idempotent on the sale id (`player_origin.saleId`), so a retried sale never replaces twice.
 *
 * The squad is stored in `player_origin.squad` in world-pack shape and used by world pack
 * generation in place of a generated squad (WorldPackClubGenerationService::buildSnapshot).
 */
final class PlayerClubNpcConversionService
{
    /** `club_sale.working_json.source` for a sale the player made from the app. */
    public const SOURCE_PLAYER = 'player';

    private const PLAYING_STYLES = ['POSSESSION', 'DIRECT', 'COUNTER', 'HIGH_PRESS'];

    public function __construct(
        private readonly NpcClubRepository      $npcClubRepository,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface        $logger,
    ) {}

    public static function isPlayerSale(ClubSale $sale): bool
    {
        return ($sale->getWorkingJson()['source'] ?? null) === self::SOURCE_PLAYER;
    }

    /**
     * @return array{npc_club_replaced: ?string, npc_club_replaced_name?: ?string, reason?: string}
     */
    public function apply(ClubSale $sale): array
    {
        $saleId = (string) $sale->getId();
        $conn   = $this->em->getConnection();

        $done = $conn->fetchOne("SELECT id FROM npc_club WHERE player_origin->>'saleId' = :id LIMIT 1", ['id' => $saleId]);
        if ($done !== false && $done !== null) {
            return ['npc_club_replaced' => (string) $done, 'reason' => 'already_converted'];
        }

        $w       = $sale->getWorkingJson();
        $club    = is_array($w['club'] ?? null) ? $w['club'] : [];
        $country = strtoupper((string) ($club['country'] ?? ''));
        $tier    = (int) ($club['tier'] ?? 0);

        $targetId = $conn->fetchOne(
            'SELECT id FROM npc_club WHERE country = :c AND tier = :t AND created_by_player = false ORDER BY random() LIMIT 1',
            ['c' => $country, 't' => $tier],
        );
        if ($targetId === false || $targetId === null) {
            $targetId = $conn->fetchOne(
                "SELECT id FROM npc_club WHERE country = :c AND tier = :t ORDER BY player_origin->>'soldAt' ASC NULLS FIRST LIMIT 1",
                ['c' => $country, 't' => $tier],
            );
        }

        $target = ($targetId === false || $targetId === null) ? null : $this->npcClubRepository->find(Uuid::fromString((string) $targetId));
        if (!$target instanceof NpcClub) {
            $this->logger->warning('[club-sale] no NPC club in the division to replace', [
                'saleId' => $saleId, 'country' => $country, 'tier' => $tier,
            ]);

            return ['npc_club_replaced' => null, 'reason' => 'no_npc_club_in_division'];
        }

        $replaced = $this->describe($target);

        // ── Identity ─────────────────────────────────────────────────────────────────────
        $name = trim((string) ($club['name'] ?? $sale->getClubName()));
        $target->setName(mb_substr($name !== '' ? $name : $sale->getClubName(), 0, 100));
        $abbr = is_string($club['abbreviation'] ?? null) ? strtoupper(mb_substr($club['abbreviation'], 0, 5)) : null;
        $target->setAbbreviation($abbr !== '' ? $abbr : null);
        $target->setReputation(max(0, min(100, (int) round((float) ($club['reputation'] ?? $target->getReputation())))));

        if (is_string($club['primaryColor'] ?? null) && preg_match('/^#[0-9a-fA-F]{6}$/', $club['primaryColor'])) {
            $target->setPrimaryColor($club['primaryColor']);
        }
        if (is_string($club['secondaryColor'] ?? null) && preg_match('/^#[0-9a-fA-F]{6}$/', $club['secondaryColor'])) {
            $target->setSecondaryColor($club['secondaryColor']);
        }
        if (is_array($club['identity'] ?? null) && isset($club['identity']['home'], $club['identity']['away'])) {
            $target->setIdentity($club['identity']); // also keeps primary/secondary in step with the home kit
        }

        $stadium = is_string($club['stadiumName'] ?? null) ? trim($club['stadiumName']) : '';
        $target->setStadiumName($stadium !== '' ? mb_substr($stadium, 0, 100) : null);

        // ── State ────────────────────────────────────────────────────────────────────────
        if (isset($club['balancePence']) && is_numeric($club['balancePence'])) {
            $target->setBalance((int) $club['balancePence']);
        }
        if (is_array($club['facilities'] ?? null)) {
            $levels = [];
            foreach ($club['facilities'] as $slug => $level) {
                if (is_string($slug) && is_numeric($level)) {
                    $levels[$slug] = max(0, (int) $level);
                }
            }
            if ($levels !== []) {
                $target->setFacilities($levels);
            }
        }
        if (is_string($club['formation'] ?? null) && ($f = Formation::tryFrom($club['formation'])) !== null) {
            $target->setFormation($f);
        }
        if (is_string($club['playingStyle'] ?? null) && in_array($club['playingStyle'], self::PLAYING_STYLES, true)) {
            $target->setPlayingStyle($club['playingStyle']);
        }

        // ── Ground: the player's own plot, when there is one and nobody else sits on it ─────
        $ground = is_array($w['ground'] ?? null) ? $w['ground'] : null;
        $seated = false;
        if ($ground !== null && is_string($ground['plotId'] ?? null) && Uuid::isValid($ground['plotId'])) {
            $plot     = $this->em->find(LandPlot::class, Uuid::fromString($ground['plotId']));
            $location = is_string($ground['locationId'] ?? null) && Uuid::isValid($ground['locationId'])
                ? $this->em->find(Location::class, Uuid::fromString($ground['locationId']))
                : null;
            $occupant = $plot !== null ? $this->npcClubRepository->findOneBy(['landPlot' => $plot]) : null;

            if ($plot !== null && $location !== null && ($occupant === null || $occupant === $target)) {
                $target->setLocation($location);
                $target->setLandPlot($plot);
                $target->setRegion($location->getRegion());
                $target->setCitySize($location->getCitySize());
                $target->setPopulationSize((int) ($location->getPopulation() ?? $target->getPopulationSize()));
                $target->setIsCapital($location->isCapital());
                $seated = true;
            }
        }

        // ── The two new properties ───────────────────────────────────────────────────────
        $target->setCreatedByPlayer(true);
        $target->setPlayerOrigin([
            'saleId'        => $saleId,
            'owner'         => $w['owner'] ?? null,
            'clubCreatedAt' => $club['createdAt'] ?? ($club['serverCreatedAt'] ?? null),
            'foundedWeek'   => $club['foundedWeek'] ?? null,
            'seasonsPlayed' => $club['seasonsPlayed'] ?? null,
            'season'        => $club['season'] ?? null,
            'weekNumber'    => $club['weekNumber'] ?? null,
            'soldAt'        => $w['soldAt'] ?? (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'pricePence'    => $w['pricePence'] ?? $sale->getAgreedPence(),
            'breakdown'     => $w['breakdown'] ?? null,
            'serverClubId'  => $club['serverClubId'] ?? $sale->getClubId(),
            'ground'        => $ground === null ? null : $ground + ['seated' => $seated],
            'trophies'      => $club['trophies'] ?? [],
            'cupTrophies'   => $club['cupTrophies'] ?? [],
            'replaced'      => $replaced,
            'squad'         => is_array($w['squad'] ?? null) ? $w['squad'] : ['players' => [], 'staff' => [], 'scouts' => []],
        ]);

        $this->em->flush();

        $this->logger->info('[club-sale] player club joined the NPC list', [
            'saleId'   => $saleId,
            'npcClub'  => (string) $target->getId(),
            'replaced' => $replaced['name'],
            'seated'   => $seated,
        ]);

        return ['npc_club_replaced' => (string) $target->getId(), 'npc_club_replaced_name' => $replaced['name']];
    }

    /** What the NPC row was before it was overwritten. */
    private function describe(NpcClub $c): array
    {
        return [
            'id'             => (string) $c->getId(),
            'name'           => $c->getName(),
            'abbreviation'   => $c->getAbbreviation(),
            'reputation'     => $c->getReputation(),
            'balance'        => $c->getBalance(),
            'primaryColor'   => $c->getPrimaryColor(),
            'secondaryColor' => $c->getSecondaryColor(),
            'identity'       => $c->getIdentity(),
            'stadiumName'    => $c->getStadiumName(),
            'facilities'     => $c->getFacilities(),
            'formation'      => $c->getFormation()->value,
            'playingStyle'   => $c->getPlayingStyle(),
            'locationId'     => $c->getLocation() !== null ? (string) $c->getLocation()->getId() : null,
            'town'           => $c->getLocation()?->getTown(),
            'landPlotId'     => $c->getLandPlot() !== null ? (string) $c->getLandPlot()->getId() : null,
            'region'         => $c->getRegion(),
            'citySize'       => $c->getCitySize()->value,
            'populationSize' => $c->getPopulationSize(),
            'isCapital'      => $c->isCapital(),
            'wasPlayerBuilt' => $c->isCreatedByPlayer(),
        ];
    }
}
