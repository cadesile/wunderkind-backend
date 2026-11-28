<?php

declare(strict_types=1);

namespace App\Tests\Service\Economy;

use App\Entity\GameConfig;
use App\Entity\League;
use App\Entity\Location\CountryProfile;
use App\Entity\StarterConfig;
use App\Enum\EconomyLadderAnchoring;
use App\Repository\GameConfigRepository;
use App\Repository\Location\CountryProfileRepository;
use App\Repository\StarterConfigRepository;
use App\Service\Economy\EconomyConfigPublisher;
use App\Service\Economy\EconomyScaleResolver;
use App\Service\Economy\LeaguePayoutResolver;
use App\Service\Economy\SponsorBandResolver;
use App\Service\Economy\TicketPriceResolver;
use App\Tests\Support\ReferenceSquadDoubles;
use PHPUnit\Framework\TestCase;

/**
 * Per-country economy ladder anchoring (Courtney, 2026-11-28).
 *
 * The property that matters most is the one the 12 Nov removal of `scaleTierToEight()` was
 * about: every money ladder in a division reads the SAME row. So beyond the mapping itself,
 * each resolver is checked to read the anchored row, and quality (ability bands) is checked
 * to keep the real tier.
 */
class EconomyLadderAnchoringTest extends TestCase
{
    /** England's live turnover ladder as captured on dev 2026-11-20, in pence. */
    private const TURNOVER = [33100000000, 11400000000, 3460000000, 2070000000, 732000000, 269000000, 68600000, 21500000];

    // ── The mapping ───────────────────────────────────────────────────────

    public function testTopIsTodaysRowEqualsTier(): void
    {
        foreach ([1, 4, 6, 8] as $n) {
            for ($t = 1; $t <= $n; $t++) {
                self::assertSame($t, EconomyLadderAnchoring::TOP->rowFor($t, $n), "N={$n} t={$t}");
            }
        }
    }

    public function testBottomEndsEveryCountryAtRowEight(): void
    {
        self::assertSame([3, 4, 5, 6, 7, 8], $this->rows(EconomyLadderAnchoring::BOTTOM, 6));
        self::assertSame([5, 6, 7, 8], $this->rows(EconomyLadderAnchoring::BOTTOM, 4));
        self::assertSame([1, 2, 3, 4, 5, 6, 7, 8], $this->rows(EconomyLadderAnchoring::BOTTOM, 8));
        self::assertSame([8], $this->rows(EconomyLadderAnchoring::BOTTOM, 1));
    }

    public function testStretchRunsTopToRowOneAndBottomToRowEight(): void
    {
        // The 6 Nov scaleTierToEight() rule, now applied to every ladder at once.
        self::assertSame([1, 2, 4, 5, 7, 8], $this->rows(EconomyLadderAnchoring::STRETCH, 6));
        self::assertSame([1, 3, 6, 8], $this->rows(EconomyLadderAnchoring::STRETCH, 4));
        self::assertSame([1], $this->rows(EconomyLadderAnchoring::STRETCH, 1));
    }

    public function testCustomReadsTypedRowsAndFallsBackToTheTier(): void
    {
        self::assertSame([2, 2, 5, 4, 8, 8], $this->rows(EconomyLadderAnchoring::CUSTOM, 6, [2, null, 5, 99, 8, 8]));
        self::assertSame([1, 2, 3, 4], $this->rows(EconomyLadderAnchoring::CUSTOM, 4, null));
    }

    public function testATierBeyondTheCountrysDepthIsClampedFirst(): void
    {
        self::assertSame(8, EconomyLadderAnchoring::BOTTOM->rowFor(9, 6));
        self::assertSame(3, EconomyLadderAnchoring::BOTTOM->rowFor(0, 6));
    }

    public function testTheProfileNormalisesTypedRows(): void
    {
        $p = $this->profile('IT', tierCount: 6);
        $p->setEconomyLadderRows(['1', ' 3', 'x', '9', '', 8]);
        self::assertSame([1, 3, null, null, null, 8, null, null], $p->getEconomyLadderRows());

        $p->setEconomyLadderRows(['', 'x']);
        self::assertNull($p->getEconomyLadderRows(), 'nothing typed has one representation');
    }

    // ── The resolver: money reads the row, quality reads the tier ─────────

    public function testTopAnchoringChangesNoFigure(): void
    {
        $resolver = $this->resolver(['EN' => $this->profile('EN', isBaseline: true), 'IT' => $this->profile('IT', 6000, tierCount: 6)]);

        for ($t = 1; $t <= 6; $t++) {
            $scale = $resolver->resolve('IT', $t);
            self::assertSame($t, $scale->row);
            self::assertSame(self::TURNOVER[$t - 1], $scale->baselineTurnoverPence);
        }
    }

    public function testBottomAnchoredItalyReadsRowsThreeToEight(): void
    {
        $it = $this->profile('IT', 6000, tierCount: 6);
        $it->setEconomyLadderAnchoring(EconomyLadderAnchoring::BOTTOM);
        $resolver = $this->resolver(['EN' => $this->profile('EN', isBaseline: true), 'IT' => $it]);

        $top = $resolver->resolve('IT', 1);
        self::assertSame(1, $top->tier, 'the tier itself is untouched');
        self::assertSame(3, $top->row);
        self::assertSame(self::TURNOVER[2], $top->baselineTurnoverPence);
        self::assertSame(intdiv(self::TURNOVER[2] * 6000, 10000), $top->turnoverPence, 'country factor still applies on top');

        self::assertSame(self::TURNOVER[7], $resolver->resolve('IT', 6)->baselineTurnoverPence, 'bottom reads England\'s floor');
    }

    public function testAbilityBandsKeepTheRealTier(): void
    {
        $it = $this->profile('IT', 6000, tierCount: 6);
        $it->setEconomyLadderAnchoring(EconomyLadderAnchoring::BOTTOM);
        $starter = new StarterConfig();
        $starter->setLeagueAbilityRanges(['IT' => ['1' => ['min' => 70, 'max' => 90], '3' => ['min' => 40, 'max' => 55]]]);
        $resolver = $this->resolver(['EN' => $this->profile('EN', isBaseline: true), 'IT' => $it], $starter);

        self::assertSame(['min' => 70, 'max' => 90], $resolver->abilityBand('IT', 1));
    }

    public function testTheWageScaleFollowsTheRowsTurnover(): void
    {
        // Same squad (tier 1's band), row-3 money: the scale is exactly the turnover ratio
        // smaller, because the wage budget is linear in turnover.
        $top = $this->profile('IT', 10000, tierCount: 6);
        $bottom = $this->profile('IX', 10000, tierCount: 6);
        $bottom->setEconomyLadderAnchoring(EconomyLadderAnchoring::BOTTOM);
        $resolver = $this->resolver(['EN' => $this->profile('EN', isBaseline: true), 'IT' => $top, 'IX' => $bottom]);

        $a = $resolver->resolve('IT', 1)->wageScaleMicroPence;
        $b = $resolver->resolve('IX', 1)->wageScaleMicroPence;

        self::assertGreaterThan(0, $a);
        self::assertEqualsWithDelta($a * self::TURNOVER[2] / self::TURNOVER[0], $b, max(2.0, $a * 1e-6));
    }

    public function testTheOwnerInvestmentShareReadsTheRow(): void
    {
        $it = $this->profile('IT', 10000, tierCount: 6);
        $it->setEconomyLadderAnchoring(EconomyLadderAnchoring::BOTTOM);
        $resolver = $this->resolver(['EN' => $this->profile('EN', isBaseline: true), 'IT' => $it]);

        self::assertSame(
            intdiv(self::TURNOVER[2] * 1_000_000, self::TURNOVER[0]),
            $resolver->seasonInvestmentTierSharePpm('IT', 1),
        );
    }

    // ── Every sibling resolver reads the same row ─────────────────────────

    public function testTicketsSponsorsAndPrizesReadTheRow(): void
    {
        $it = $this->profile('IT', 10000, tierCount: 6);
        $it->setEconomyLadderAnchoring(EconomyLadderAnchoring::BOTTOM);

        $config = $this->config();
        $config->setEconomyTicketPriceTier1Pence(10000);
        $config->setEconomyTicketPriceTierRatioBp([10000, 9000, 8000, 7000, 6000, 5000, 4000, 3000]);
        $config->setEconomySponsorTierRatioBp([10000, 9000, 8000, 7000, 6000, 5000, 4000, 3000]);
        $config->setLargeSponsorMin(100000);
        $config->setLargeSponsorMax(200000);
        $config->setEconomyLeaguePrizeTier1Pence(1_000_000);
        $config->setEconomyPrizeTierRatioPpm([1000000, 900000, 800000, 700000, 600000, 500000, 400000, 300000]);

        $repo     = $this->gameConfigRepo($config);
        $resolver = $this->resolver(['EN' => $this->profile('EN', isBaseline: true), 'IT' => $it], null, $config);

        self::assertSame(8000, (new TicketPriceResolver($repo, $resolver))->priceFor(1, 'IT', $config));
        self::assertSame(10000, (new TicketPriceResolver($repo, $resolver))->priceFor(1, 'EN', $config));

        $sponsors = new SponsorBandResolver($repo, $resolver);
        $flat     = $sponsors->bandFor(\App\Enum\CompanySize::LARGE, 'EN', $config, 3);
        self::assertSame([80000, 160000], $flat);
        self::assertSame($flat, $sponsors->bandFor(\App\Enum\CompanySize::LARGE, 'IT', $config, 1));

        $payouts = new LeaguePayoutResolver($repo, $resolver);
        self::assertSame(800_000, $payouts->prizeFor(new League('IT', 1, 'Serie'), $config));
    }

    public function testTvReadsTheBaselineCountrysLeagueAtTheRow(): void
    {
        $it = $this->profile('IT', 6000, tierCount: 6);
        $it->setEconomyLadderAnchoring(EconomyLadderAnchoring::BOTTOM);
        $resolver = $this->resolver(['EN' => $this->profile('EN', isBaseline: true), 'IT' => $it, 'IY' => $this->profile('IY', tierCount: 6)]);

        $en3 = new League('EN', 3, 'League 3');
        $en3->setTvPoolPence(500_000_000);
        $leagues = new class ($en3) extends \App\Repository\LeagueRepository {
            public function __construct(private readonly League $en3) {}

            public function findByCountryAndTier(string $country, int $tier): ?League
            {
                return $country === 'EN' && $tier === 3 ? $this->en3 : null;
            }
        };
        $npcs = new class extends \App\Repository\NpcClubRepository {
            public function __construct() {}
        };
        $sizes = new \App\Service\Economy\LeagueSizeResolver($npcs, $leagues, $resolver);

        $serieA = new League('IT', 1, 'Serie A');
        $serieA->setTvPoolPence(9_900_000_000);
        self::assertSame(300_000_000, $sizes->tvPoolPenceFor($serieA), 'England tier 3 pool x 0.6');

        $top = new League('IY', 1, 'Top');
        $top->setTvPoolPence(9_900_000_000);
        self::assertSame(9_900_000_000, $sizes->tvPoolPenceFor($top), 'TOP anchoring keeps the league\'s own pool');
    }

    // ── What the app is handed ────────────────────────────────────────────

    public function testTheNpcLaddersArePublishedAtTheRow(): void
    {
        $ladder = ['1' => 500000000, '3' => 80000000, '4' => 30000000, '8' => 2000000];

        self::assertSame(48000000, EconomyConfigPublisher::npcStartingBalancePence($ladder, 3, 6000));
        self::assertSame(30000000, EconomyConfigPublisher::npcStartingBalancePence($ladder, 6, 10000), 'unauthored row falls back to tier 4');
        self::assertSame('national', EconomyConfigPublisher::commercialBandForRow(3));
        self::assertSame('local', EconomyConfigPublisher::commercialBandForRow(8));
        self::assertSame('elite', EconomyConfigPublisher::commercialBandForRow(1));
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    /** @return list<int> */
    private function rows(EconomyLadderAnchoring $a, int $n, ?array $custom = null): array
    {
        $out = [];
        for ($t = 1; $t <= $n; $t++) {
            $out[] = $a->rowFor($t, $n, $custom);
        }

        return $out;
    }

    private function config(): GameConfig
    {
        $config = new GameConfig();
        $config->setEconomyBaselineTurnoverPence(self::TURNOVER);

        return $config;
    }

    /** @param array<string, CountryProfile> $profiles */
    private function resolver(array $profiles, ?StarterConfig $starter = null, ?GameConfig $config = null): EconomyScaleResolver
    {
        $repo = $this->createStub(CountryProfileRepository::class);
        $repo->method('findByCode')->willReturnCallback(
            static fn (string $code) => $profiles[strtoupper(trim($code))] ?? null,
        );
        $repo->method('findEconomyBaseline')->willReturnCallback(
            static function () use ($profiles) {
                foreach ($profiles as $profile) {
                    if ($profile->isEconomyBaseline()) {
                        return $profile;
                    }
                }

                return null;
            },
        );

        $starterRepo = $this->createStub(StarterConfigRepository::class);
        $starterRepo->method('getConfig')->willReturn($starter ?? new StarterConfig());

        return new EconomyScaleResolver(
            $this->gameConfigRepo($config ?? $this->config()),
            $starterRepo,
            $repo,
            ReferenceSquadDoubles::poolConfigRepository(),
            ReferenceSquadDoubles::playerGeneration(),
        );
    }

    private function gameConfigRepo(GameConfig $config): GameConfigRepository
    {
        $repo = $this->createStub(GameConfigRepository::class);
        $repo->method('getConfig')->willReturn($config);

        return $repo;
    }

    private function profile(string $code, int $factorBp = 10000, bool $isBaseline = false, int $tierCount = 8): CountryProfile
    {
        $profile = new CountryProfile($code, $code);
        $profile->setEconomyFactorBp($factorBp);
        $profile->setIsEconomyBaseline($isBaseline);
        $profile->setLeagueTierCount($tierCount);

        return $profile;
    }
}
