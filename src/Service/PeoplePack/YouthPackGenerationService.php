<?php

declare(strict_types=1);

namespace App\Service\PeoplePack;

use App\Entity\Player;
use App\Enum\PlayerPosition;
use App\Enum\RecruitmentSource;
use App\Enum\Tier;
use App\Repository\AgentRepository;
use App\Repository\PoolConfigRepository;
use App\Service\ClubInitializationService;
use App\Service\NameGeneratorService;
use App\Service\PlayerGenerationService;
use App\Service\WorldPackSnapshotBuilder;
use Symfony\Component\Uid\UuidV7;

/**
 * Generates one youth pack: 12-14 year olds, every one the country's nationality (Courtney,
 * 2026-12-04). Replaces the shared-pool draw behind GET /api/players/youth, which topped a short
 * home shelf up with any nationality and handed a China save Scottish and Irish prospects.
 *
 * The payload keeps the exact player shape the youth endpoint served, so the device's ingest
 * (`youthPoolService.ingestYouthDraw`) is unchanged: the canonical player snapshot through
 * `WorldPackSnapshotBuilder` (stored look from the country skin mix and appearance profile, no
 * money), plus `isYouth`, `potentialTier` and `guardians`.
 *
 * Quality spread is the youth draw's: local 55 / regional 28 / national 13 / elite 4 by weight,
 * banded on POTENTIAL with Tier's score ranges, which is what the device matches academies on.
 *
 * Nothing is persisted. Players and guardians exist only as this payload.
 */
class YouthPackGenerationService
{
    public const MIN_AGE = 12;
    public const MAX_AGE = 14;

    private const TIER_WEIGHTS = [
        'local'    => 55,
        'regional' => 28,
        'national' => 13,
        'elite'    => 4,
    ];

    public function __construct(
        private readonly PlayerGenerationService $playerGenerator,
        private readonly WorldPackSnapshotBuilder $snapshotBuilder,
        private readonly NameGeneratorService $nameGenerator,
        private readonly PoolConfigRepository $poolConfigRepository,
        private readonly AgentRepository $agentRepository,
    ) {}

    /** @return list<array<string, mixed>> */
    public function generate(string $country, int $count): array
    {
        $count = max(0, $count);
        if ($count === 0) {
            return [];
        }

        $nationality = ClubInitializationService::countryToNationality($country) ?? $country;
        $poolConfig  = $this->poolConfigRepository->getConfig();
        $agents      = $this->agentRepository->findAll();
        $agentChance = $poolConfig->getPlayerAgentChancePercent();
        $ageRange    = ['min' => self::MIN_AGE, 'max' => self::MAX_AGE];

        $perTier = self::allocate($count);

        $snapshots = [];
        foreach ($perTier as $tierValue => $tierCount) {
            if ($tierCount <= 0) {
                continue;
            }
            [$potMin, $potMax] = Tier::from($tierValue)->scoreRange();
            // Potential 0 is not a player; the generator's own floor would otherwise clamp it.
            $potentialRange = ['min' => max(1, $potMin), 'max' => $potMax];

            $positions = $this->snapshotBuilder->distributeByPosition($tierCount, $poolConfig);
            foreach ($positions as $posValue => $posCount) {
                for ($i = 0; $i < $posCount; $i++) {
                    $player = $this->playerGenerator->generate(
                        PlayerPosition::from($posValue),
                        RecruitmentSource::YOUTH_INTAKE,
                        $nationality,
                        $potentialRange,
                        $ageRange,
                    );

                    if ($agents !== [] && random_int(1, 100) <= $agentChance) {
                        $player->setAgent($agents[array_rand($agents)]);
                    }

                    $snapshot = $this->snapshotBuilder->buildPlayerSnapshot($player);
                    $snapshot['isYouth']   = true;
                    // The band it was generated for. Matches Tier::fromScore(potential) except at
                    // the generator's edges, and the device re-derives it from `potential` anyway.
                    $snapshot['potentialTier'] = Tier::fromScore($player->getPotential())->value;
                    $snapshot['guardians']     = $this->guardiansFor($player);

                    $snapshots[] = $snapshot;
                }
            }
        }

        shuffle($snapshots);

        return $snapshots;
    }

    /**
     * Same rolls as MarketPoolService::finishPoolPlayer: usually two parents, sometimes one,
     * sometimes a same-gender pair; family name shared with the player.
     *
     * @return list<array<string, mixed>>
     */
    private function guardiansFor(Player $player): array
    {
        $nat      = $player->getNationality();
        $lastName = $player->getLastName() !== '' ? $player->getLastName() : $this->nameGenerator->generateLastName($nat);

        $roll = random_int(1, 100);
        if ($roll <= 80) {
            $genders = ['male', 'female'];
        } elseif ($roll <= 90) {
            $genders = [random_int(0, 1) === 0 ? 'male' : 'female'];
        } else {
            $same    = random_int(0, 1) === 0 ? 'male' : 'female';
            $genders = [$same, $same];
        }

        $out = [];
        foreach ($genders as $gender) {
            $age   = random_int(30, 55);
            $dob   = (new \DateTimeImmutable('today'))->setDate((int) date('Y') - $age, random_int(1, 12), random_int(1, 28));
            $out[] = [
                'id'            => (new UuidV7())->toRfc4122(),
                'firstName'     => $this->nameGenerator->generateFirstName($nat),
                'lastName'      => $lastName,
                'dateOfBirth'   => $dob->format('Y-m-d'),
                'gender'        => $gender,
                'demandLevel'   => random_int(1, 10),
                'loyaltyToClub' => random_int(30, 80),
                'contactEmail'  => null,
            ];
        }

        return $out;
    }

    /**
     * Whole players per tier by largest remainder, summing to $count.
     *
     * @return array<string, int>
     */
    public static function allocate(int $count): array
    {
        $total      = array_sum(self::TIER_WEIGHTS);
        $counts     = [];
        $remainders = [];
        foreach (self::TIER_WEIGHTS as $tier => $w) {
            $exact             = $count * $w / $total;
            $counts[$tier]     = (int) floor($exact);
            $remainders[$tier] = $exact - floor($exact);
        }
        $left = $count - array_sum($counts);
        arsort($remainders);
        foreach (array_keys($remainders) as $tier) {
            if ($left <= 0) {
                break;
            }
            $counts[$tier]++;
            $left--;
        }

        return $counts;
    }
}
