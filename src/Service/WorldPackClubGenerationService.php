<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Agent;
use App\Entity\NpcClub;
use App\Entity\Player;
use App\Entity\PoolConfig;
use App\Entity\Scout;
use App\Entity\Staff;
use App\Enum\PlayerPosition;
use App\Enum\RecruitmentSource;
use App\Enum\StaffRole;

/**
 * Generates every entity one NPC club needs for a world-pack tier build — fresh,
 * in-memory, never persisted — directly from tier config, with no pool-table
 * dependency. The single per-club entry point shared by
 * WorldInitializationService::buildTierPack()'s synchronous loop (used both for
 * admin-triggered warming and InitializeController's on-demand lazy-fill path)
 * and the async per-club Messenger handler.
 */
class WorldPackClubGenerationService
{
    /** Players above the tier minimum every generated NPC squad carries (capped at the max). */
    public const COMPLETE_SQUAD_BUFFER = 2;

    /**
     * The formations an NPC club can be given, with the XI each fields. Must be EXACTLY the
     * app's world-ingest list (`FORMATIONS` in src/stores/worldStore.ts, shapes from
     * FORMATION_CONFIG in src/engine/squadAvailability.ts): the device picks a formation the
     * squad fits from that list, so a shape built for a formation it cannot pick (5-4-1 was
     * here first) left the club one short in its chosen one.
     */
    public const NPC_FORMATIONS = [
        '4-4-2'   => ['GK' => 1, 'DEF' => 4, 'MID' => 4, 'ATT' => 2],
        '4-3-3'   => ['GK' => 1, 'DEF' => 4, 'MID' => 3, 'ATT' => 3],
        '4-2-3-1' => ['GK' => 1, 'DEF' => 4, 'MID' => 5, 'ATT' => 1],
        '3-5-2'   => ['GK' => 1, 'DEF' => 3, 'MID' => 5, 'ATT' => 2],
        '5-3-2'   => ['GK' => 1, 'DEF' => 5, 'MID' => 3, 'ATT' => 2],
        '4-5-1'   => ['GK' => 1, 'DEF' => 4, 'MID' => 5, 'ATT' => 1],
    ];

    /** A random NPC formation key. */
    public static function randomFormation(): string
    {
        $keys = array_keys(self::NPC_FORMATIONS);
        return $keys[random_int(0, count($keys) - 1)];
    }

    /**
     * A formation's squad shape at `$total` players — the app's `distributeAcrossPositions`:
     * the XI, then the surplus split in proportion to it (largest remainder), at most two
     * keepers with any spare going to the widest outfield row.
     *
     * @param array<string, int> $xi
     * @return array<string, int>
     */
    public static function formationShape(array $xi, int $total): array
    {
        $pos     = ['GK', 'DEF', 'MID', 'ATT'];
        $xiTotal = array_sum($xi);
        $out     = $xi;
        $surplus = max(0, $total - $xiTotal);
        $exact   = [];
        $given   = 0;
        foreach ($pos as $p) {
            $exact[$p] = $xiTotal > 0 ? $surplus * $xi[$p] / $xiTotal : 0;
            $out[$p]  += (int) floor($exact[$p]);
            $given    += (int) floor($exact[$p]);
        }
        $order = $pos;
        usort($order, fn ($a, $b) => ($exact[$b] - floor($exact[$b])) <=> ($exact[$a] - floor($exact[$a])));
        for ($i = 0, $left = $surplus - $given; $left > 0; $i++, $left--) {
            $out[$order[$i % 4]]++;
        }
        if ($out['GK'] > 2) {
            $spare     = $out['GK'] - 2;
            $out['GK'] = 2;
            $widest    = 'DEF';
            foreach (['DEF', 'MID', 'ATT'] as $p) {
                if ($xi[$p] > $xi[$widest]) {
                    $widest = $p;
                }
            }
            $out[$widest] += $spare;
        }
        return $out;
    }

    public function __construct(
        private readonly PlayerGenerationService $playerGen,
        private readonly StaffGenerationService $staffGen,
        private readonly ScoutGenerationService $scoutGen,
        private readonly WorldPackSnapshotBuilder $snapshotBuilder,
        private readonly NameGeneratorService $nameGenerator,
    ) {}

    /**
     * @param array<string, mixed> $tierConf StarterConfig::getNpcSquadConfig()[tierKey] shape
     * @param array{min: int, max: int} $abilityRange
     * @param Agent[] $agents bounded agent pool for this tier (same subset for every
     *                        club in the tier, so an agent can represent multiple clubs)
     * @return Player[]
     */
    /**
     * ⚠️ NO `$country`, `$tier` OR `$clubReputation` SINCE v11. All three were here for one
     * reason — pricing the squad at generation — and nothing prices at generation any more.
     * They are not "available if needed": accepting them is what would let a price quietly
     * return to a cached payload. The device prices from the tier it is initialising into.
     * `generateStaff()` below still takes country and tier, because the backend goes on
     * writing `staff.weekly_salary` for its NON-pack consumers.
     */
    public function generatePlayers(
        array $tierConf,
        array $abilityRange,
        string $nationality,
        PoolConfig $poolConfig,
        array $agents,
        ?string $formation = null,
    ): array {
        // COMPLETE SQUADS (Courtney, 2026-12-08): an NPC club must start a season able to play
        // without signing anyone, so the roll never lands below the tier minimum plus a small
        // buffer (capped at the tier maximum). The device's NPC clubs then have no positional
        // gaps to fill in the opening transfer window. Callers that pin min = max (starter
        // packs, free agents) are unaffected.
        $playerMin    = (int) $tierConf['playerMin'];
        $playerMax    = max($playerMin, (int) $tierConf['playerMax']);
        $floor        = min($playerMax, $playerMin + self::COMPLETE_SQUAD_BUFFER);
        $totalPlayers = max($floor, random_int($playerMin, $playerMax));
        $foreignPct   = (int) $tierConf['foreignPercent'];
        // FILL THE FORMATION (Courtney, 2026-12-08): with a formation, the squad first gets that
        // formation's full shape at the tier minimum (the depth the app checks an NPC squad
        // against), and only the players above the minimum follow the pool's position weights.
        // Without one (starter packs, free agents) the whole squad follows the weights, as before.
        if ($formation !== null && isset(self::NPC_FORMATIONS[$formation]) && $totalPlayers >= $playerMin) {
            $posCounts = self::formationShape(self::NPC_FORMATIONS[$formation], $playerMin);
            $extra     = $totalPlayers - array_sum($posCounts);
            if ($extra > 0) {
                foreach ($this->snapshotBuilder->distributeByPosition($extra, $poolConfig) as $p => $n) {
                    $posCounts[$p] = ($posCounts[$p] ?? 0) + $n;
                }
            }
        } else {
            $posCounts = $this->snapshotBuilder->distributeByPosition($totalPlayers, $poolConfig);
        }

        // An NPC side is a FIRST TEAM, so it generates inside the first-team age band
        // rather than PoolConfig's pool-wide range. That range has to span youth ages for
        // the pool to supply GET /api/players/youth, and without this every NPC club in
        // the pyramid was generated as children — the same bug as the starter pack, just
        // on the generation path rather than the draw.
        $ageRange = $poolConfig->firstTeamAgeRange();

        $players = [];
        foreach ($posCounts as $posValue => $posTotal) {
            $position      = PlayerPosition::from($posValue);
            $foreignCount  = (int) round($posTotal * $foreignPct / 100);
            $domesticCount = $posTotal - $foreignCount;

            for ($i = 0; $i < $domesticCount; $i++) {
                $players[] = $this->buildPlayer($position, $nationality, $abilityRange, $ageRange);
            }
            for ($i = 0; $i < $foreignCount; $i++) {
                $players[] = $this->buildPlayer($position, $this->foreignNationality($nationality), $abilityRange, $ageRange);
            }
        }

        $this->snapshotBuilder->assignAgents($players, $agents);

        return $players;
    }

    /**
     * Manager/Coach/Chairman are unfiltered by nationality (long-standing NPC-club
     * precedent); DOF/Facility Manager use the club's own nationality, matching
     * StarterPackService's pattern for the player's own club.
     *
     * ⚠️ **NO `$abilityRange` SINCE A25, 2026-11-20 (owner ruling).** This method used to take
     * the club's PLAYER band and hand it to every staff member — the same array the squad was
     * generated from, which is a POTENTIAL figure against a staff ability that has no
     * current/potential split. `$country` and `$tier` are now the whole of what staff banding
     * needs: `StaffGenerationService` resolves the authored per-country/per-tier staff table
     * from them. The parameter is REMOVED rather than ignored, so a caller cannot put the
     * player band back without changing this signature. See StaffAbilityRangeService.
     *
     * @param array<string, mixed> $tierConf
     * @return Staff[]
     */
    public function generateStaff(
        array $tierConf,
        string $nationality,
        string $country = '',
        int $tier = 0,
        bool $matchNationality = false,
    ): array {
        $staff = [];
        // A founder's club (starter pack) matches the pack nationality for EVERY role, so a
        // lower-tier setup never shows an out-of-place nationality (Courtney, 2026-11-27).
        // NPC clubs keep the long-standing unfiltered precedent.
        $openNationality = $matchNationality ? $nationality : null;

        for ($i = 0; $i < (int) $tierConf['managerCount']; $i++) {
            $staff[] = $this->staffGen->build(StaffRole::MANAGER, $openNationality, $country, $tier);
        }
        for ($i = 0; $i < (int) $tierConf['coachCount']; $i++) {
            $staff[] = $this->staffGen->build(StaffRole::COACH, $openNationality, $country, $tier);
        }
        for ($i = 0; $i < (int) $tierConf['chairmanCount']; $i++) {
            $staff[] = $this->staffGen->build(StaffRole::CHAIRMAN, $openNationality, $country, $tier);
        }
        for ($i = 0; $i < (int) ($tierConf['directorOfFootballCount'] ?? 0); $i++) {
            $staff[] = $this->staffGen->build(StaffRole::DIRECTOR_OF_FOOTBALL, $nationality, $country, $tier);
        }
        for ($i = 0; $i < (int) ($tierConf['facilityManagerCount'] ?? 0); $i++) {
            $staff[] = $this->staffGen->build(StaffRole::FACILITY_MANAGER, $nationality, $country, $tier);
        }

        return $staff;
    }

    /**
     * The starter pack's hire candidates: $perRole of each setup role (manager, DoF, chairman,
     * facility manager), all of the pack nationality, banded on the club's staff table.
     *
     * @return array<string, Staff[]> keyed by StaffRole value
     */
    public function generateStaffOptions(string $nationality, string $country, int $tier, int $perRole = 3): array
    {
        $options = [];
        foreach ([StaffRole::MANAGER, StaffRole::DIRECTOR_OF_FOOTBALL, StaffRole::CHAIRMAN, StaffRole::FACILITY_MANAGER] as $role) {
            $options[$role->value] = [];
            for ($i = 0; $i < $perRole; $i++) {
                $options[$role->value][] = $this->staffGen->build($role, $nationality, $country, $tier);
            }
        }

        return $options;
    }

    /**
     * `$country` and `$tier` are the club's own, and they band its scouts off the SAME
     * authored staff table as its coaches — see generateStaff() above for why the
     * `$abilityRange` parameter both methods used to take is gone (A25, 2026-11-20).
     *
     * Scouts were missed when staff ability was first banded, because a Scout is its own
     * entity and never goes through `staffWeeklyPence()`. The result was a rating-33 scout in
     * a tier-8 squad of rating-2-7 coaches, which the app's proportional wage split then paid
     * £2,230/wk. The banded figure lands on `experience`; `PoolConfig::$scoutExperienceMin/Max`
     * remains the untiered window and was left alone by ruling.
     *
     * @param array<string, mixed> $tierConf
     * @return Scout[]
     */
    public function generateScouts(array $tierConf, string $nationality, string $country = '', int $tier = 0): array
    {
        $scouts = [];
        for ($i = 0; $i < (int) ($tierConf['scoutCount'] ?? 0); $i++) {
            $scouts[] = $this->scoutGen->build($nationality, $country, $tier);
        }
        return $scouts;
    }

    /**
     * @param Player[] $players
     * @param Staff[]  $staff
     * @param Scout[]  $scouts
     */
    public function buildSnapshot(NpcClub $club, array $players, array $staff, array $scouts): array
    {
        return $this->snapshotBuilder->buildClubSnapshot($club, $players, $staff, $scouts);
    }

    /**
     * ── NOTHING IS PRICED HERE ANY MORE (v11, 2026-11-18) ────────────────────────────────
     *
     * This used to set a contract value through `WageModelResolver::playerWeeklyPence()`, with
     * the country, tier and club reputation that made a world-pack club "the priced
     * population". It does not, because the pack no longer carries `contractValue` at all —
     * `WorldPackSnapshotBuilder::buildPlayerSnapshot()` strips it, and the device prices every
     * ingested player from the published tier scale at initialisation.
     *
     * So `PlayerGenerationService::generate()` leaves `contractValue` at its 0 default and
     * that 0 is now CORRECT and unread: it is never serialised into a pack, and nothing
     * downstream of generation looks at it. Do not "fix" it by pricing here — a price computed
     * at generation is a price frozen into a cached payload, which is the entire defect v11
     * removes. Re-authoring a turnover figure must reach a new save with no version bump.
     *
     * The shared pool is the other half of the old two-sided rule and is unchanged:
     * `MarketPoolService` still stores a legacy figure and `Economy\ServeTimePlayerPricer`
     * still prices it at serve time. Only the generated-and-stored side has gone away.
     */
    /** @param array{min: int, max: int} $abilityRange */
    /**
     * @param array{min: int, max: int}      $abilityRange
     * @param array{min: int, max: int}|null $ageRange First-team band; null keeps PoolConfig's
     *                                       pool-wide range (callers that are not squads).
     */
    private function buildPlayer(
        PlayerPosition $position,
        string $nationality,
        array $abilityRange,
        ?array $ageRange = null,
    ): Player {
        return $this->playerGen->generate($position, RecruitmentSource::YOUTH_INTAKE, $nationality, $abilityRange, $ageRange);
    }

    /** Picks a random nationality different from $exclude where possible (bounded retries). */
    private function foreignNationality(string $exclude): string
    {
        for ($i = 0; $i < 5; $i++) {
            $candidate = $this->nameGenerator->getRandomNationality();
            if ($candidate !== $exclude) {
                return $candidate;
            }
        }
        return $this->nameGenerator->getRandomNationality();
    }
}
