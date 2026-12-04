<?php

declare(strict_types=1);

namespace App\Service\PeoplePack;

use App\Entity\Agent;
use App\Enum\StaffRole;
use App\Enum\Tier;
use App\Repository\AgentRepository;
use App\Repository\LeagueRepository;
use App\Service\ClubInitializationService;
use App\Service\ScoutGenerationService;
use App\Service\StaffGenerationService;
use App\Service\StarterPackService;
use App\Service\WorldPackSnapshotBuilder;

/**
 * Generates one staff pack for the hire market (Courtney, 2026-12-04): coaches of every role,
 * scouts and agents. Replaces the coaches/scouts/agents of GET /api/market/data, which served
 * the shared staff pool with no nationality filter, so a China save was offered staff from
 * anywhere.
 *
 *  - Coaches and scouts are all the country's nationality, spread evenly across the country's
 *    league tiers and banded by the authored per-country/per-tier staff table, so the market
 *    holds people for every level of the pyramid.
 *  - Snapshots go through WorldPackSnapshotBuilder: stored looks from the country's skin mix
 *    and appearance profile, NO wages. The device prices a hire as it does every pack person.
 *  - Agents are not hired staff; they are the shared agent list the market data call served
 *    (shape unchanged), carried here so that call can be retired.
 *
 * The payload keys match GET /api/market/data's (`coaches`, `scouts`, `agents`), so the device
 * keeps one transform for both.
 */
class StaffPackGenerationService
{
    /** Share of the coach count per role. Coaches are the bulk of any backroom market. */
    private const ROLE_WEIGHTS = [
        'coach'                => 50,
        'manager'              => 14,
        'director_of_football' => 12,
        'facility_manager'     => 12,
        'chairman'             => 12,
    ];

    public const AGENT_LIMIT = 100;

    public function __construct(
        private readonly StaffGenerationService $staffGenerator,
        private readonly ScoutGenerationService $scoutGenerator,
        private readonly WorldPackSnapshotBuilder $snapshotBuilder,
        private readonly LeagueRepository $leagueRepository,
        private readonly AgentRepository $agentRepository,
    ) {}

    /**
     * @return array{coaches: list<array<string, mixed>>, scouts: list<array<string, mixed>>, agents: list<array<string, mixed>>}
     */
    public function generate(string $country, int $coachCount, int $scoutCount): array
    {
        $nationality = ClubInitializationService::countryToNationality($country) ?? $country;
        $tiers       = $this->tiersFor($country);

        $coaches = [];
        $i       = 0;
        foreach (self::allocate(max(0, $coachCount)) as $roleValue => $n) {
            $role = StaffRole::from($roleValue);
            for ($k = 0; $k < $n; $k++, $i++) {
                $tier      = $tiers[$i % count($tiers)];
                $staff     = $this->staffGenerator->build($role, $nationality, $country, $tier);
                $coaches[] = $this->snapshotBuilder->buildStaffSnapshot($staff);
            }
        }

        $scouts = [];
        for ($k = 0; $k < max(0, $scoutCount); $k++) {
            $tier     = $tiers[$k % count($tiers)];
            $scout    = $this->scoutGenerator->build($nationality, $country, $tier);
            $scouts[] = $this->snapshotBuilder->buildScoutSnapshot($scout);
        }

        $agents = array_map(
            static fn (Agent $a): array => [
                'id'             => $a->getId()->toRfc4122(),
                'name'           => $a->getName(),
                'nationality'    => $a->getNationality(),
                'experience'     => $a->getExperience(),
                'rating'         => $a->getRating(),
                'tier'           => Tier::fromScore($a->getRating())->value,
                'commissionRate' => $a->getCommissionRate(),
                'appearance'     => $a->getAppearance(),
            ],
            $this->agentRepository->findInPool(self::AGENT_LIMIT),
        );

        shuffle($coaches);
        shuffle($scouts);

        return ['coaches' => $coaches, 'scouts' => $scouts, 'agents' => $agents];
    }

    /** The country's league tiers, 1 = top. A country with no leagues gets the starter tier. @return list<int> */
    private function tiersFor(string $country): array
    {
        $tiers = array_values(array_unique(array_map(
            static fn ($league): int => (int) $league->getTier(),
            $this->leagueRepository->findByCountry($country),
        )));
        sort($tiers);

        return $tiers !== [] ? $tiers : [StarterPackService::DEFAULT_STARTER_TIER];
    }

    /** @return array<string, int> role => count, summing to $count */
    public static function allocate(int $count): array
    {
        $total      = array_sum(self::ROLE_WEIGHTS);
        $counts     = [];
        $remainders = [];
        foreach (self::ROLE_WEIGHTS as $role => $w) {
            $exact             = $count * $w / $total;
            $counts[$role]     = (int) floor($exact);
            $remainders[$role] = $exact - floor($exact);
        }
        $left = $count - array_sum($counts);
        arsort($remainders);
        foreach (array_keys($remainders) as $role) {
            if ($left <= 0) {
                break;
            }
            $counts[$role]++;
            $left--;
        }

        return $counts;
    }
}
