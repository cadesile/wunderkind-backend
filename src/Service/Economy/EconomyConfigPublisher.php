<?php

declare(strict_types=1);

namespace App\Service\Economy;

use App\Entity\GameConfig;
use App\Repository\GameConfigRepository;

/**
 * Builds the economy blocks the client reads, in ONE place, for all three surfaces.
 *
 * ── WHY THIS IS A SERVICE AND NOT THREE INLINE ARRAYS ─────────────────────────────────────
 *
 * The economy has to reach the app through three places at once: the `gameConfig` block of the
 * sync response, `GET /api/game-config`, and — for the country-agnostic half — the public
 * `GET /api/starter-config`. The sync block is itself a TERNARY with two hand-written branches
 * (the entity read and a literal fallback for "no GameConfig row at all"), and the hard rule on
 * this work is that **both branches must carry an identical key set**.
 *
 * Three hand-maintained copies of a six-key block is a drift machine. Worse, the drift is
 * silent in the direction that matters: a key present on one branch and missing on the other
 * means a client reading it gets `undefined` only in the rare no-config case, which is exactly
 * the case nobody tests by hand. So the block is built once here and spread into all three.
 *
 * ── THE FALLBACK IS `new GameConfig()`, NOT RESTATED LITERALS ──────────────────────────────
 *
 * `clientBlock()` takes a nullable config and falls back to a fresh entity, so the defaults are
 * the column defaults by construction and cannot be restated wrongly. That is the lesson
 * `youthScholarshipWagePence` is commented with in SyncService: the client's guard is
 * `?? fallback` rather than a falsiness check, so a restated `0` sails straight past it and
 * silently becomes the live value. Reading the entity means there is one figure to change.
 *
 * ── WHAT THE APP GETS, AND WHAT IT DELIBERATELY DOES NOT ──────────────────────────────────
 *
 * `economyTierBaseline` carries **resolved absolutes for one country** — turnover and wage
 * scale per tier — and NOT the country factor that produced them. The app must never need to
 * know a country factor: it is a backend concept for composing figures, and publishing it
 * would invite the client to apply it a second time to something already scaled. Everything in
 * the table is base-year; the app applies inflation from `inflationRatePerSeasonBp`.
 *
 * The block is self-sufficient on purpose — it carries the curve exponent, the reputation
 * spread, the weeks and the scale unit alongside the per-tier rows. There is some overlap with
 * the public `economy` block on starter-config, and that is the right trade: a client should be
 * able to price a wage from one response rather than joining two endpoints, and these are a
 * handful of integers.
 *
 * ── TIER INDEX EQUALS ROW INDEX ───────────────────────────────────────────────────────────
 *
 * `tiers` has exactly `tierCount` rows and row i is tier i+1. A 4-tier country gets four rows
 * and is not stretched across eight; see EconomyScaleResolver on why that convention won.
 */
final class EconomyConfigPublisher
{
    public function __construct(
        private readonly GameConfigRepository $gameConfigRepository,
        private readonly EconomyScaleResolver $resolver,
        private readonly WageModelResolver    $wageModel,
        private readonly SponsorBandResolver  $sponsorBands,
        private readonly TicketPriceResolver  $ticketPrices,
    ) {}

    /**
     * The six additive keys for the sync `gameConfig` block and `GET /api/game-config`.
     *
     * IDENTICAL KEY SET WHATEVER THE ARGUMENTS. Pass null for either and the shape is the same;
     * only the values change. `SyncServiceGameConfigParityTest` asserts the two sync branches
     * agree, and they can only disagree if somebody stops calling this.
     *
     * @param  GameConfig|null $config  Null means "no row" — falls back to column defaults.
     * @param  string|null     $country Null means no country context, which resolves at parity.
     * @return array<string, mixed>
     */
    public function clientBlock(?GameConfig $config, ?string $country): array
    {
        $config ??= new GameConfig();

        return [
            'economyTierBaseline'       => $this->tierBaseline($config, $country),
            'inflationRatePerSeasonBp'  => $config->getInflationRatePerSeasonBp(),
            'matchdayFoodUptakePercent' => $config->getMatchdayFoodUptakePercent(),
            'npcSolvencyThresholds'     => $config->getNpcSolvencyThresholds(),
            'dofWageBillThresholdPct'   => $config->getDofWageBillThresholdPct(),
            'sponsorWeeklyPence'        => $config->getSponsorWeeklyPence(),
            // NULL UNTIL AN OPERATOR AUTHORS ONE, and null is the answer rather than a gap:
            // the app carries this ladder as a constant, so null means "use yours". A `[]`
            // cannot reach here — the setter collapses it to null — because an empty ladder
            // would read as a real one and switch the mechanic off while looking configured.
            'bankruptcyDeductionWeeks'  => $config->getBankruptcyDeductionWeeks(),
        ];
    }

    /**
     * The `economy` block on the PUBLIC `GET /api/starter-config`.
     *
     * BASELINE VALUES AND FACTOR TABLES ONLY, because this endpoint is unauthenticated and
     * country-agnostic — there is no club to resolve a country from, the same reason
     * `userStartingBalanceMin/MaxPence` publishes a range here rather than a resolved figure.
     * A client that needs its own country's resolved table reads it off sync or
     * `/api/game-config?country=`.
     *
     * `tierFactorsBp` is published even though the app never has to apply a factor: this is the
     * authoring view, and the landing page and operator tooling read it. The resolved table is
     * what a running game uses.
     *
     * @return array<string, mixed>
     */
    public function publicBlock(): array
    {
        $config = $this->gameConfigRepository->getConfig();

        return [
            'wageModel'              => $config->getEconomyWageModel()->value,
            'weeksPerSeason'         => $config->getEconomyWeeksPerSeason(),
            'wageToTurnoverRatioBp'  => $config->getEconomyWageToTurnoverRatioBp(),
            'wageCurveExponentBp'    => $config->getEconomyWageCurveExponentBp(),
            'staffWageShareBp'       => $config->getEconomyStaffWageShareBp(),
            'reputationSpreadBp'     => $config->getEconomyReputationSpreadBp(),
            'wageScaleUnit'          => EconomyScaleResolver::WAGE_SCALE_UNIT,
            'tierFactorsBp'          => $config->getEconomyTierFactorsBp(),
            'baselineTurnoverPence'  => $config->getEconomyBaselineTurnoverPence(),
            'inflationRatePerSeasonBp' => $config->getInflationRatePerSeasonBp(),
            // ── THE TWO RATIO TABLES, AND ONLY THE TABLES ────────────────────────────────
            //
            // Country-independent authoring figures, which is the whole admission criterion
            // for this endpoint: it is unauthenticated and has no club to resolve a country
            // from. The RESOLVED per-tier sponsor bands and ticket prices are deliberately
            // NOT here — they are country-scaled, so they belong on
            // `/api/game-config?country=` and on sync, where a country is in hand.
            //
            // Published for the same reason `tierFactorsBp` is: this is the authoring view,
            // and the landing page and operator tooling read it. A running game reads the
            // resolved table.
            //
            // ADDITIVE, INSIDE `economy`.
            // `LegacyNewGameFlowTest::testTheEconomyBlockOnlyADDSToStarterConfig` pins the
            // top-level key diff on starter-config, so a key that escaped this block would
            // fail that test rather than quietly widening a public contract.
            'sponsorTierRatioBp'     => $config->getEconomySponsorTierRatioBp(),
            'ticketPriceTierRatioBp' => $config->getEconomyTicketPriceTierRatioBp(),
            // PARTS PER MILLION, NOT BASIS POINTS — and the two units sit side by side here, so
            // the key names carry the unit. 1000000 is parity on these two; 10000 is parity on
            // the two above. A client dividing either by the wrong constant is out by 100x,
            // which is why `docs/api/economy-config.md` states the unit per key rather than
            // once for the block. The prize ladder needs the finer unit because tier 8 is
            // 4.24 bp, where one integer bp step would be 23.6% of the figure.
            //
            // The RESOLVED prize and pot are not here, for the reason given above: they are
            // country-scaled, so they arrive on the per-league payload where a country is in
            // hand. These two are the authoring view.
            'prizeTierRatioPpm'       => $config->getEconomyPrizeTierRatioPpm(),
            'positionPotTierRatioPpm' => $config->getEconomyPositionPotTierRatioPpm(),
        ];
    }

    /**
     * `leaguePlayerAbilityRanges`, served from the table that actually prices players.
     *
     * ── WHAT CHANGED AND WHY ──────────────────────────────────────────────────────────────
     *
     * This key used to be read straight off `game_config.league_player_ability_ranges`, a
     * third ability table with **no server-side consumer at all** — no generator, no wage
     * code, no admin preview. Meanwhile `starter_config.league_ability_ranges` priced and
     * generated every player. The two disagreed at every England tier, and the app had nine
     * readers keying off the published one for recruiting, squad thinning, culling and
     * contract renewal. Squads were generated against one table and judged against the other.
     *
     * The key name, type and row shape are unchanged — only the source is. A consumer that was
     * already reading it keeps reading it, and now gets the figures the players were built
     * from.
     *
     * ── TWO THINGS A CONSUMER MUST BE READY FOR ───────────────────────────────────────────
     *
     * **More countries.** The old column held 8; the authored table holds 26. Eighteen
     * countries that previously appeared nowhere in this key now appear, so a client that fell
     * through to its own defaults for them will stop doing so.
     *
     * **Short countries.** Scotland has **four** tiers, not eight. Every entry this key has
     * ever carried had eight, so anything indexing tiers 1-8 directly will find nothing at 5-8.
     * The tier numbers are published explicitly on each row for exactly this reason — read
     * them, do not assume a count.
     *
     * `game_config.league_player_ability_ranges` is **gone** (`Version20261113160000`). Leaving
     * it would have left a second place that looks authoritative — a JSON column exported and
     * re-imported with every config backup — and the next person to find it would reasonably
     * assume editing it does something. One table, one place to author a band.
     *
     * @return list<array{country: string, leagues: list<array{tier: int, min: int, max: int}>}>
     */
    public function leaguePlayerAbilityRanges(): array
    {
        $out = [];

        foreach ($this->resolver->allAbilityBands() as $country => $tiers) {
            $leagues = [];

            foreach ($tiers as $tier => $band) {
                $leagues[] = ['tier' => $tier, 'min' => $band['min'], 'max' => $band['max']];
            }

            if ($leagues !== []) {
                $out[] = ['country' => $country, 'leagues' => $leagues];
            }
        }

        return $out;
    }

    /**
     * The resolved per-tier table for one country.
     *
     * @return array<string, mixed>
     */
    private function tierBaseline(GameConfig $config, ?string $country): array
    {
        // An empty country resolves at parity: findByCode('') finds nothing, so no factor
        // applies and tierCountFor() falls back to eight. That is what makes `?country=`
        // optional on a public endpoint without a second code path.
        $code      = ($country !== null && trim($country) !== '') ? strtoupper(trim($country)) : null;
        $tierCount = $this->resolver->tierCountFor((string) $code);

        $countryFactorBp = $code === null ? 10_000 : $this->resolver->countryFactorBp($code);
        $npcBalances     = $config->getResolvedClientTuning()['npcStartingBalanceByTier'] ?? [];

        $tiers = [];
        for ($tier = 1; $tier <= $tierCount; $tier++) {
            $scale = $this->resolver->resolve((string) $code, $tier);

            $tiers[] = [
                'tier'                => $tier,
                // THE ECONOMY LADDER ROW THIS TIER READS (Courtney, 2026-11-28): the country's
                // anchoring choice. Every money figure in this row was resolved at it; quality
                // (ability bands, squad sizes) still keys off `tier`. Equal to `tier` under the
                // default TOP anchoring.
                'ladderRow'           => $scale->row,
                // ── LADDERS THE APP USED TO WORK OUT ITSELF (stage 2, 2026-11-28) ──────────
                //
                // The device reacts to the backend's ladder and no longer indexes its own
                // tables by tier where these are present. Older builds ignore them.
                //
                // An NPC club's opening balance for this division: the `npcStartingBalanceByTier`
                // client-tuning ladder at the LADDER ROW, times the country factor. ALREADY
                // COUNTRY-SCALED, so the app must not scale it again.
                'npcStartingBalancePence' => self::npcStartingBalancePence($npcBalances, $scale->row, $countryFactorBp),
                // Which commercial band keys `maxSponsorsByTier` / `maxInvestorsByTier` for an
                // NPC here — the app's old tier buckets, applied to the ladder row.
                'commercialBand'      => self::commercialBandForRow($scale->row),
                'turnoverPence'       => $scale->turnoverPence,
                'wageScaleMicroPence' => $scale->wageScaleMicroPence,
                // So a client can tell "the operator has not authored this tier yet" from
                // "this tier is genuinely worth nothing", which a bare 0 cannot express.
                'resolvable'          => $scale->isResolvable,
                // THE PER-TIER SCHOLARSHIP, and the reason it is here rather than only at the
                // top level: the flat `youthScholarshipWagePence` is right at the upper tiers
                // and absurd at the lower ones, where the turnover model makes an average
                // first-team wage smaller than it. A client should prefer this figure and keep
                // the flat key as its fallback — which is exactly what an older build already
                // does by not knowing about this one.
                'youthScholarshipPence' => $this->wageModel->youthScholarshipPence((string) $code, $tier, $config),
                // PER-TIER SPONSOR BANDS, country-scaled like everything else here. The
                // country-level `sponsorBandsPence` below stays and still resolves from the
                // six flat columns, so a build that only knows about that one is unaffected;
                // a tier with no authored row returns the same figures either way.
                'sponsorBandsPence'     => $this->sponsorBands->bandsFor((string) $code, $config, $tier),
                // THE RESOLVED PRICE, country-scaled, not the raw authored column.
                //
                // 0 still means "the operator has not authored this division's ticket price,
                // so use your own" — there is no flat predecessor to fall back to, which is
                // why the zero has to mean something. What changed is that the figure now
                // comes through `TicketPriceResolver`, so an unauthored division that the
                // ratio table and tier-1 base DO cover gets a price instead of a zero.
                //
                // WHEN THIS IS GREATER THAN 0 IT IS THE ADVISED PRICE, which is the contract
                // the app's elasticity measures against (`docs/api/economy-config.md`). That
                // is the point of publishing it: a club started at a price the backend itself
                // calls advised cannot be mispriced by the act of publishing one.
                'ticketPricePence'      => $this->ticketPrices->priceFor($tier, (string) $code, $config),
            ];
        }

        return [
            'country'             => $code,
            // ── WHY A READ HAS TO SAY WHERE IT CAME FROM ──────────────────────────────────
            //
            // `?country=` is optional, and a request without it does NOT return England — it
            // resolves at the const fallback, because findByCode('') finds no profile and
            // every factor lands at parity. The two reads look alike and are not: tier-1
            // `wageScaleMicroPence` comes back as 217,517,151 with no country against
            // England's 390,404,650.
            //
            // That is not hypothetical. The app's release gate was built on the no-country
            // read, concluded every tier was solvent, and the conclusion had to be withdrawn.
            // `country` was already published and was already null in that case, but null is
            // easy to read as "country-agnostic, therefore fine" rather than "these are not
            // anybody's figures". This says it in a word the consumer can refuse on, and the
            // app's gate and sync intake do refuse `fallback`.
            //
            // Additive and always present, so it cannot be mistaken for a key that appears
            // only when something is wrong.
            'source'              => $code === null ? 'fallback' : 'country',
            'tierCount'           => $tierCount,
            'ladderAnchoring'     => $this->resolver->ladderAnchoringFor((string) $code)->value,
            // THE COUNTRY'S OWN FACTOR, normalised against the baseline country (England =
            // 10000), for the money the app still prices from flat app-side ladders — NPC
            // starting balances and the like (owner, 2026-11-22: "everything economic scales").
            // Every figure above already carries it; a client must apply it ONLY to a flat
            // figure that came from nowhere in this block, never to one of these. 10000 for a
            // no-country read, which is also what `source: 'fallback'` says.
            'countryFactorBp'     => $code === null ? 10_000 : $this->resolver->countryFactorBp($code),
            // COUNTRY-LEVEL, NOT PER-TIER, and deliberately narrower than the wage chain: a
            // league's tier variation is already expressed by how many sponsors it has and
            // which size bands they draw from, so applying the tier factor here too would
            // re-tier an already-tiered mechanic. Resolved so a client rolling its own sponsor
            // offers agrees with the `sponsorPot` the server rolled — the six flat
            // `smallSponsorMin`-style keys are untouched and remain the fallback.
            'sponsorBandsPence'   => $this->sponsorBands->bandsFor((string) $code, $config),
            'wageModel'           => $config->getEconomyWageModel()->value,
            'weeksPerSeason'      => $config->getEconomyWeeksPerSeason(),
            // THE TWO SHARES THE WAGE SCALE WAS SOLVED FROM (2027-01-02). The app shows the
            // player the ideal wage bill for their division (turnover x ratio, then the staff
            // share), so it must read the operator's figures rather than a copy of them.
            // Display only: every `wageScaleMicroPence` above already carries both.
            'wageToTurnoverRatioBp' => $config->getEconomyWageToTurnoverRatioBp(),
            'staffWageShareBp'    => $config->getEconomyStaffWageShareBp(),
            'wageCurveExponentBp' => $config->getEconomyWageCurveExponentBp(),
            'reputationSpreadBp'  => $config->getEconomyReputationSpreadBp(),
            'wageScaleUnit'       => EconomyScaleResolver::WAGE_SCALE_UNIT,
            'tiers'               => $tiers,
        ];
    }

    /**
     * `npcStartingBalanceByTier[row]` x country factor. Falls back the way the app always did
     * (tier 4's figure, then £300,000) so an unauthored row cannot publish a zero balance.
     *
     * @param array<int|string, mixed> $ladder
     */
    public static function npcStartingBalancePence(array $ladder, int $row, int $countryFactorBp): int
    {
        $base = $ladder[(string) $row] ?? $ladder[$row] ?? $ladder['4'] ?? $ladder[4] ?? 30_000_000;

        return intdiv(max(0, (int) $base) * $countryFactorBp, 10_000);
    }

    /** The app's `npcTierToCommercialRepString()` buckets, keyed by ladder row. */
    public static function commercialBandForRow(int $row): string
    {
        return match (true) {
            $row <= 2 => 'elite',
            $row <= 4 => 'national',
            $row <= 6 => 'regional',
            default   => 'local',
        };
    }
}
