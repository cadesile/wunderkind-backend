<?php

namespace App\Controller\Api;

use App\Enum\Country;
use App\Repository\LeagueRepository;
use App\Repository\Location\CountryProfileRepository;
use App\Repository\NpcClubRepository;
use App\Repository\StarterConfigRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public endpoint — no JWT required.
 * Called by the client before the user has credentials,
 * to know how to initialise a fresh club.
 *
 * The `tutorial` block's contract, validation and admin workflow:
 * docs/api/setup-tutorial.md.
 */
#[Route('/api')]
class StarterConfigController extends AbstractController
{
    public function __construct(
        private readonly StarterConfigRepository  $starterConfigRepository,
        private readonly CountryProfileRepository $countryProfileRepository,
        private readonly \App\Service\Economy\EconomyConfigPublisher $economyConfigPublisher,
        private readonly LeagueRepository         $leagueRepository,
        private readonly NpcClubRepository        $npcClubRepository,
    ) {}

    #[Route('/starter-config', name: 'api_starter_config', methods: ['GET'])]
    public function index(): JsonResponse
    {
        $config = $this->starterConfigRepository->getConfig();

        // THE SOURCE CHANGED, THE CONTRACT DID NOT. Both keys below are unchanged in name and
        // shape; what feeds them is now every country whose profile is LIVE, rather than a
        // hand-ticked list on the starter config that could disagree with it. Clients that read
        // `enabledCountries` or `enabledCountryOptions` need no change — which matters, because
        // this endpoint is public and the app ships behind the backend.
        $enabledCountries = $this->countryProfileRepository->liveCountryCodes();

        // Resolve each enabled code to its display label via the Country enum
        // (the single source of truth for codes/labels — see its class docblock)
        // so the client's country picker never needs its own hardcoded copy of
        // this list to stay in sync with what admins enable.
        //
        // ADDITIVE, 2026-12-01, for the new-game country picker's continent map: each option also
        // carries its `continent` (the country profile's UN continent name, e.g. "Europe", or
        // null when the profile has none), `tiers` (league tiers in the world, counted from the
        // leagues table) and `clubs` (clubs in the world pool). One grouped query each, not one
        // per country. Older builds read only `code` and `label`.
        $continents = $this->countryProfileRepository->continentMap();
        $tiers      = $this->leagueRepository->countTiersByCountry();
        $clubs      = array_map('array_sum', $this->npcClubRepository->getCountsByCountryAndTier());

        $enabledCountryOptions = [];
        foreach ($enabledCountries as $code) {
            $country = Country::tryFrom($code);
            if ($country !== null) {
                $enabledCountryOptions[] = [
                    'code'      => $country->value,
                    'label'     => $country->label(),
                    'continent' => $continents[$country->value] ?? null,
                    'tiers'     => $tiers[$country->value] ?? 0,
                    'clubs'     => $clubs[$country->value] ?? 0,
                ];
            }
        }

        return $this->json([
            // The club kitty setting was removed (2026-11-27): a club opens with what its owner
            // funds at the FUND step. Still sent, as 0, because older builds read it by name.
            'startingBalance'    => 0,
            // The ACCOUNT's opening credit range, in pence — what land and stadiums are charged
            // against, and what the owner funds a new club from.
            // The range is served (not the resolved figure) because this endpoint is PUBLIC and
            // unauthenticated: there is no account to resolve for. The actual grant arrives on
            // the ledger when the owner avatar is created; read it from GET /api/account/ledger.
            'userStartingBalanceMinPence' => $config->getUserStartingBalanceMinPence(),
            'userStartingBalanceMaxPence' => $config->getUserStartingBalanceMaxPence(),
            // The CEILING only. An account's spend against it is per-account and therefore
            // cannot live on this shared, cached read — see GET /api/account/enrichment-quota,
            // which returns both. 0 means unlimited.
            'maxEnrichmentRequestsPerUser' => $config->getMaxEnrichmentRequestsPerUser(),
            // ADDITIVE, 2026-11-05, for the setup flow's BUILD and FUND steps.
            //
            // `quizBonusMultiplier` is published so the quiz screen can SAY what a perfect
            // score is worth as a multiple ("double your grant"), not so the client can compute
            // the amount — it cannot, because the grant is a per-account figure resolved from
            // the range above. The paid figure always comes from the ledger. 0 means the bonus
            // is switched off.
            'quizBonusMultiplier'        => $config->getQuizBonusMultiplier(),
            // The stake floor. **0 means no minimum**, which is the default and the agreed
            // behaviour: the player may stake any part of their balance, up to all of it.
            'clubFundingMinimumPence'    => $config->getClubFundingMinimumPence(),
            // How many weeks the funding screen should project running costs over. The CLIENT
            // does that projection: the server has no roster to read wages from (hired staff
            // and players are deleted from the pool on assign), so it sums staff and scout
            // `weeklySalary` from GET /api/market/data itself. POST /api/club/fund returns the
            // one running cost the server does hold, facility upkeep.
            'clubFundingProjectionWeeks' => $config->getClubFundingProjectionWeeks(),
            // FUND's ceiling as a multiple of the app's minimum (hundredths, 200 = 2x; 0 = no
            // ceiling). The app applies it: only the device can price the minimum.
            'clubFundingMaxMultipleBp'   => $config->getClubFundingMaxMultipleBp(),
            'starterPlayerCount' => $config->getStarterPlayerCount(),
            'starterManagerCount'             => $config->getStarterManagerCount(),
            'starterCoachCount'               => $config->getStarterCoachCount(),
            'starterScoutCount'               => $config->getStarterScoutCount(),
            'starterDirectorOfFootballCount'  => $config->getStarterDirectorOfFootballCount(),
            'starterFacilityManagerCount'     => $config->getStarterFacilityManagerCount(),
            'starterChairmanCount'            => $config->getStarterChairmanCount(),
            'starterSponsorTier' => $config->getStarterSponsorTier(),
            'starterClubTier'    => $config->getStarterClubTier(),
            'enabledCountries'   => $enabledCountries,
            'enabledCountryOptions' => $enabledCountryOptions,
            'leagueAbilityRanges' => $config->getLeagueAbilityRanges(),
            'defaultFacilities'   => $config->getDefaultFacilities(),
            'fanBaseRanges'              => $config->getFanBaseRanges(),
            // ADDITIVE, 2026-11-19. The per-tier SHARE of a club's catchment that supports it,
            // as whole percentages. ⚠️ NOT a replacement for `fanBaseRanges` directly above and
            // NOT in the same unit — that key is an absolute headcount and stays exactly as it
            // is, because it is the client's fallback whenever this ladder or a club's
            // catchment population is missing (`wunderkind-app/src/economy/fanBase.ts`). Read
            // as a share, `fanBaseRanges`' live tier-1 value of 700,000 would mean 700,000% of
            // the catchment, which is why these are two keys and not one.
            'fanBaseSharePercent'        => $config->getFanBaseSharePercent(),
            // ADDITIVE, 2026-12-01. Per-tier ceiling band (absolute headcount): a catchment-share
            // draw above max is anchored to a random value in min-max. Missing tier / max 0 = no ceiling. See StarterConfig::$fanBaseCeiling.
            'fanBaseCeiling'             => $config->getFanBaseCeiling(),
            'fanBasePromotionIncrease'   => $config->getFanBasePromotionIncrease(),
            'fanBaseRelegationDecrease'  => $config->getFanBaseRelegationDecrease(),
            // Optional first-run guidance for the app's new-game setup flow. Served
            // verbatim: the client's `parseTutorial` validates it item by item and never
            // throws, dropping anything it does not like, so a malformed block degrades to
            // "no tutorial" rather than blocking the one route a new account cannot skip.
            // An empty array is that state. Copy keys are `ngs.tut.*`.
            // See docs/api/setup-tutorial.md.
            'tutorial'                   => $config->getSetupTutorialConfig(),
            // ADDITIVE, 2026-11-12. Baseline values and factor tables only — no resolved
            // per-country figures, because this endpoint is PUBLIC and country-agnostic and
            // there is no club to resolve against. Same reasoning as the
            // `userStartingBalanceMin/MaxPence` pair above, which publishes a range rather than
            // the resolved grant for exactly that reason. A running game reads its own
            // country's resolved table off the sync response or
            // GET /api/game-config?country=.
            //
            // Every figure here is BASE-YEAR. `inflationRatePerSeasonBp` is the rate and only
            // the rate; the app compounds it. Nothing on the backend is ever stored inflated.
            'economy'                    => $this->economyConfigPublisher->publicBlock(),
        ]);
    }
}
