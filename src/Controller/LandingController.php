<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\ExcursionRepository;
use App\Repository\GameConfigRepository;
use App\Service\ArchetypeShowcaseService;
use App\Service\ClubSpotlightService;
use App\Service\Competition\CupResultsBoardService;
use App\Service\Competition\CupTelemetryService;
use App\Service\Leaderboard\PeriodAwardsBoardService;
use App\Service\LiveTelemetryService;
use App\Service\Location\CountryClubShowcaseService;
use App\Service\Location\LiveCountriesMapService;
use App\Service\Location\OwnedPlotsMapService;
use App\Service\OwnerSpotlightService;
use App\Service\PublicDirectory\PublicDirectoryService;
use App\Service\WorldOverviewService;
use App\Service\Location\PlotMarketService;
use App\Service\Location\RandomPlotMapService;
use App\Service\TournamentCard\CardShowcaseService;
use App\Service\YouTubeFeedService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The public marketing site.
 *
 * Replaces the former HomeController, which streamed a 3,229-line static
 * public/index.html straight off disk. The page is now Twig partials so it can
 * carry more than one route and so its figures can come from the database
 * instead of being retyped into the copy.
 *
 * World figures are read from WorldOverviewService directly rather than fetched
 * from /api/world/overview: the page is same-origin with the API, so a round
 * trip would only buy a flash of empty pyramid and a layout shift. The endpoint
 * still exists for off-origin consumers.
 */
class LandingController extends AbstractController
{
    public function __construct(
        private readonly WorldOverviewService $worldOverviewService,
        private readonly YouTubeFeedService $youTubeFeedService,
        private readonly GameConfigRepository $gameConfigRepository,
        private readonly ExcursionRepository $excursionRepository,
        private readonly ArchetypeShowcaseService $archetypeShowcase,
        private readonly LiveTelemetryService $liveTelemetryService,
        private readonly ClubSpotlightService $clubSpotlightService,
        private readonly OwnerSpotlightService $ownerSpotlightService,
        private readonly PeriodAwardsBoardService $periodAwardsBoardService,
        private readonly CupResultsBoardService $cupResultsBoardService,
        private readonly CupTelemetryService $cupTelemetryService,
        private readonly OwnedPlotsMapService $ownedPlotsMapService,
        private readonly LiveCountriesMapService $liveCountriesMapService,
        private readonly CountryClubShowcaseService $countryClubShowcase,
        private readonly CardShowcaseService $cardShowcaseService,
        private readonly PlotMarketService $plotMarketService,
        private readonly RandomPlotMapService $randomPlotMapService,
        private readonly PublicDirectoryService $publicDirectory,
    ) {}

    #[Route('/', name: 'landing_home', methods: ['GET'])]
    public function index(): Response
    {
        $config = $this->gameConfigRepository->getConfig();

        $videos = [];
        if ($config->getYoutubeChannelId() !== null) {
            $videos = $this->youTubeFeedService->getVideos($config->getYoutubeChannelId());
        }

        $plotMap = $this->ownedPlotsMapService->getMap();
        $liveCountries = $this->liveCountriesMapService->getMap();
        $cups = $this->cupTelemetryService->getBand();
        $telemetry = $this->liveTelemetryService->getSnapshot();
        $spotlight = $this->clubSpotlightService->getCurrent();
        $periodAwards = $this->periodAwardsBoardService->getBoards();
        $cupResults = $this->cupResultsBoardService->getBoard();

        // Every club id those boards carry, wherever it sits in the payload.
        $clubIds = [$spotlight->getClubId()];
        $boards = [$cups, $periodAwards, $cupResults, $telemetry->getRecentEvents()];
        array_walk_recursive($boards, static function (mixed $value, int|string $key) use (&$clubIds): void {
            if ($key === 'clubId') {
                $clubIds[] = $value;
            }
        });

        return $this->render('landing/index.html.twig', [
            'world'      => $this->worldOverviewService->getOverview(),
            'videos'     => $videos,
            'excursions' => $this->excursionRepository->findBy(['active' => true], ['title' => 'ASC'], 6),
            // Re-sampled every request, so the shop window rotates between visits.
            'archetypes' => $this->archetypeShowcase->sample(),
            // Cached aggregate, refreshed by app:telemetry:generate — never computed live here.
            'telemetry'  => $telemetry,
            // Cached aggregate, refreshed by app:spotlight:generate — never computed live here.
            'spotlight'  => $spotlight,
            // Live query behind a short cache, unlike the two cron-fed aggregates
            // above — see OwnerSpotlightService for why it isn't a snapshot row.
            'ownerSpotlight' => $this->ownerSpotlightService->getTopOwners(),
            // Two indexed reads, no cache and no snapshot row — the archive already IS the
            // cron-written denormalised row, carrying frozen club name, kit, badge and
            // country. See PeriodAwardsBoardService for why that beats both of the patterns
            // above rather than copying either. Empty until a definition is enabled and a
            // period ends, which hides both the section and its nav link.
            'periodAwards' => $periodAwards,
            // Frozen club copies off competition_result, like periodAwards above — and like
            // it, uncached: the reads are indexed and bounded by EARLIER_LIMIT. Null until a
            // cup's final has been played, which hides both the section and its nav link.
            'cupResults' => $cupResults,
            // Read LIVE, unlike `telemetry` right above it, which is a cron-written
            // snapshot: the band's countdowns are only honest if the round times are
            // current, and a 15-minute-old "RESULTS IN" is 15 minutes wrong. Bounded
            // reads — see CupTelemetryService for the limits and for why a short cache
            // would still be safe if traffic ever warrants one.
            'cups' => $cups,
            // Which of the clubs on those boards have a public page, for the name/badge links.
            'clubLinks' => $this->publicDirectory->clubLinks($clubIds),
            // #cups: the prize ladder for a real cup (the first open one, else the first live
            // one, else an 8-club £2m example) and the prize money ties awarded this week.
            'cupShowcase' => $this->cupShowcase($cups),
            // #cards: the live card catalogue, pack bands, how packs are earned, totals only.
            'cardShowcase' => $this->cardShowcaseService->getShowcase(),
            // Countries with an owned plot, with every owner, club and town, for the #plot-map
            // world map. Live query behind a 10-minute cache, the ownerSpotlight pattern.
            'plotMap' => $plotMap,
            // Their cells on the pixel map plus an overlay anchor, so the map can colour them.
            'ownedShapes' => $this->liveCountriesMapService->shapesFor(array_column($plotMap['countries'], 'countryCode')),
            // LIVE countries (flags + their cells on the same pixel map), lit up under them.
            'liveCountries' => $liveCountries,
            // A few random NPC clubs per LIVE country for the country panel under the map
            // (badge, kit, stadium). Re-sampled every request, like `archetypes`.
            'countryClubs' => $this->countryClubShowcase->sample(array_column($liveCountries['countries'], 'code')),
            // "Ground for sale" per LIVE country: towns open, sold out, plots free.
            'plotMarket' => $this->plotMarketService->getMarket(),
            // "Buy the land": a random plot on a random LIVE country's map, new every request.
            'landMap' => $this->randomPlotMapService->pick(),
            // The festive hero ribbon follows the app's own Christmas theme switch + dates.
            'christmas' => self::isChristmas($config->isChristmasThemeEnabled(), $config->getChristmasThemeFrom(), $config->getChristmasThemeTo(), new \DateTimeImmutable()),
        ]);
    }

    /**
     * The privacy policy as its own page. App Store Connect and Google Play need a
     * policy URL that opens straight onto the policy; the home page #privacy modal
     * shows the same text (both include _privacy_policy_content).
     */
    #[Route('/privacy', name: 'landing_privacy', methods: ['GET'])]
    public function privacy(): Response
    {
        return $this->render('landing/privacy.html.twig');
    }

    /** The store listings' support URL: contact details and common questions. */
    #[Route('/support', name: 'landing_support', methods: ['GET'])]
    public function support(): Response
    {
        return $this->render('landing/support.html.twig');
    }

    /**
     * The Cups section's prize ladder and counts. The ladder is drawn for a real cup (the
     * first open one, else the first live one) when one with a prize exists, otherwise for
     * an 8-club £2m example, which the template then labels as an example.
     *
     * @param array{live: list<array>, open: list<array>}|null $cups
     * @return array<string, mixed>
     */
    private function cupShowcase(?array $cups): array
    {
        $source = $cups['open'][0] ?? $cups['live'][0] ?? null;
        $real   = $source !== null && (int) ($source['prizePence'] ?? 0) > 0;
        $prize  = $real ? (int) $source['prizePence'] : 200_000_000;
        $cap    = $real ? (int) $source['capacity'] : 8;

        return [
            'example' => [
                'real'       => $real,
                'name'       => $real ? $source['name'] : null,
                'prizePence' => $prize,
                'capacity'   => $cap,
                'trophy'     => $real ? $source['trophy'] : null,
                'branding'   => $real ? $source['branding'] : null,
            ],
            'ladder'    => CupTelemetryService::prizeLadder($prize, $cap),
            'awarded7d' => $this->cupTelemetryService->prizesAwardedSince(new \DateTimeImmutable('-7 days')),
            'liveCount' => count($cups['live'] ?? []),
            'openCount' => count($cups['open'] ?? []),
        ];
    }

    /** Same window rule as the app: from/to are MM-DD, inclusive, and may wrap the new year. */
    public static function isChristmas(bool $enabled, string $from, string $to, \DateTimeImmutable $now): bool
    {
        if (!$enabled) {
            return false;
        }
        $today = $now->format('m-d');

        return $from <= $to ? ($today >= $from && $today <= $to) : ($today >= $from || $today <= $to);
    }

    /**
     * Standalone page, deliberately not a modal on the home page: Google Play
     * requires a deletion URL that can be pasted into the Play Console and that
     * works for someone who has never installed the app.
     */
    #[Route('/delete-account', name: 'landing_delete_account', methods: ['GET'])]
    public function deleteAccount(): Response
    {
        return $this->render('landing/delete_account.html.twig');
    }
}
