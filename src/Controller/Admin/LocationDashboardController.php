<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\EconomyLadderAnchoring;
use App\Entity\Location\Location;
use App\Enum\Country;
use App\Repository\CurrencyRepository;
use App\Repository\Location\CountryProfileRepository;
use App\Repository\Location\LocationConfigRepository;
use App\Repository\Location\LocationRepository;
use App\Service\Location\CountryGoLiveService;
use App\Service\Location\CountryReadinessService;
use App\Service\Location\LandPlotProvisioner;
use App\Service\Location\LocationCapacityService;
use App\Service\Location\LocationDashboardService;
use App\Service\CountryContent\CountryNamingContentProvider;
use App\Service\CountryContent\NamePoolProvider;
use App\Service\CountryContent\NamePoolService;
use App\Service\CountryContent\NamePoolValidator;
use App\Service\CountryContent\NamingContentService;
use App\Service\CountryContent\Suggestion\NamePoolUnavailableException;
use App\Service\CountryContent\Suggestion\NamingContentUnavailableException;
use App\Service\StaffAbilityRangeService;
use App\Service\StarterAbilityRangeService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Countries and their land, on one screen.
 *
 * WHY A NEW CONTROLLER rather than an override on LocationCrudController: this is not a list
 * of locations. It is a list of COUNTRIES, each with its readiness, its enrichment position
 * and its land — and the towns themselves are reached from it. The location and land-plot
 * tables stay exactly as they are and are linked to from here.
 *
 * REACHED THROUGH /admin?routeName=…, per src/Controller/Admin/CLAUDE.md: the template
 * extends an @EasyAdmin layout, and the `ea` context is only populated for requests that come
 * in through the dashboard's own route. The menu item does that automatically.
 */
#[IsGranted('ROLE_ADMIN')]
class LocationDashboardController extends AbstractController
{
    public function __construct(
        private readonly CountryProfileRepository $countryProfileRepository,
        private readonly LocationRepository $locationRepository,
        private readonly LocationDashboardService $dashboardService,
        private readonly CountryReadinessService $readinessService,
        private readonly CountryGoLiveService $goLiveService,
        private readonly LandPlotProvisioner $provisioner,
        private readonly LocationCapacityService $capacityService,
        private readonly LocationConfigRepository $locationConfigRepository,
        private readonly StarterAbilityRangeService $abilityRangeService,
        private readonly StaffAbilityRangeService $staffAbilityRangeService,
        private readonly CountryNamingContentProvider $namingContent,
        private readonly NamingContentService $namingContentService,
        private readonly NamePoolService $namePools,
        private readonly NamePoolProvider $namePoolProvider,
        private readonly EntityManagerInterface $em,
        private readonly CurrencyRepository $currencyRepository,
        private readonly \App\Service\NpcClubGenerationService $npcClubGeneration,
        private readonly \App\Service\WorldPack\WorldPackGenerationOrchestrator $worldPackOrchestrator,
        private readonly \App\Repository\LeagueRepository $leagueRepository,
        private readonly \App\Service\Location\LocationDeletionService $locationDeletion,
        private readonly \App\Service\Appearance\AppearanceProfileProvider $appearanceProfiles,
    ) {}

    #[Route('/admin/locations/dashboard', name: 'admin_locations_dashboard', methods: ['GET'])]
    public function dashboard(Request $request, ?string $country = null): Response
    {
        $countries = $this->dashboardService->countryRows();
        $plots     = $this->dashboardService->plotRows();

        $selected = $this->resolveCountry($request, $country, array_keys($countries));

        // The readiness verdict is seven queries, so it is asked for ONE country — the one on
        // screen. CountryProfileCrudController pays it per row on its index; that is the
        // precedent not to copy onto a page that lists every country there is.
        $verdict = $selected === null ? null : $this->readinessService->evaluate($selected);

        // The rebuild's CONFIRM STEP: a dry run, computed only when the operator asked for the
        // preview (it walks every club in the country), never on a plain page load.
        $wantsPreview = $request->query->get('rebuildPreview')
            ?? ($request->query->all('routeParams')['rebuildPreview'] ?? null);
        $rebuildPreview = $selected !== null && $wantsPreview !== null
            ? $this->npcClubGeneration->rebuildFromEconomy($selected, dryRun: true)
            : null;

        // DELETE ALL TOWNS confirm step (Courtney, 2026-12-02): a dry run, only when asked for.
        $wantsTownsPreview = $request->query->get('deleteTownsPreview')
            ?? ($request->query->all('routeParams')['deleteTownsPreview'] ?? null);
        $deleteTownsPreview = $selected !== null && $wantsTownsPreview !== null
            ? $this->locationDeletion->previewDeleteAllTowns($selected)
            : null;

        return $this->render('admin/location_dashboard.html.twig', [
            'deleteTownsPreview' => $deleteTownsPreview,
            'countries'    => $countries,
            'plots'        => $plots,
            'selected'     => $selected,
            'profile'      => $selected === null ? null : $this->countryProfileRepository->findByCode($selected),
            'verdict'      => $verdict,
            'ladderAnchorings' => EconomyLadderAnchoring::cases(),
            'rebuildPreview'   => $rebuildPreview,
            'rebuildBandLabels' => \App\Command\RebuildNpcClubEconomyCommand::BAND_LABELS,
            'topTowns'     => $selected === null ? [] : $this->topTowns($selected),
            'minSellable'  => CountryReadinessService::MIN_SELLABLE_LOCATIONS,
            // The CONTENT card's state: each category's effective values and where they came
            // from, so the form can say whether you are editing the built-in list or your own.
            'namingContent' => $this->namingContentFor($selected),
            // isConfigured(), not a live connection check: this screen makes no provider call
            // today and must not start making one on every page load.
            'namingAiReady' => $this->namingContentService->suggesterIsConfigured(),
            // The person-name pools for the same country, and their state.
            'namePools'     => $this->namePoolsFor($selected),
            'namePoolAiReady' => $this->namePools->suggesterIsConfigured(),
            'namePoolTarget'  => NamePoolValidator::TARGET_PER_LIST,
            'namePoolMin'     => NamePoolValidator::MIN_PER_LIST,
            // Whether the LEAGUES readiness row can offer a way forward. The generate form lists
            // every country in the database, so any selected country can be sent there.
            'canGenerateLeagues' => $selected !== null,
            'namingLimits'  => [
                'minSuffixes' => \App\Service\CountryContent\NamingContentValidator::MIN_SUFFIXES,
                'minFormats'  => \App\Service\CountryContent\NamingContentValidator::MIN_STADIUM_FORMATS,
                'prestige'    => \App\Service\CountryContent\NamingContentValidator::SUGGESTED_PRESTIGE,
                'generic'     => \App\Service\CountryContent\NamingContentValidator::SUGGESTED_GENERIC,
                'formats'     => \App\Service\CountryContent\NamingContentValidator::SUGGESTED_FORMATS,
            ],
            // The CURRENCY card: every enabled currency for the picker, and the row this
            // country currently points at (null when its code is unset or not in the table).
            'currencies'      => $this->currencyRepository->findEnabled(),
            'countryCurrency' => ($p = $selected === null ? null : $this->countryProfileRepository->findByCode($selected)) !== null
                && $p->getCurrencyCode() !== null
                    ? $this->currencyRepository->findByCode($p->getCurrencyCode())
                    : null,
            // The SKIN TONES card (Courtney, 2026-12-01).
            'skinTones'    => self::skinTones(),
            'skinBuiltIn'  => ($c = $selected === null ? null : Country::tryFrom($selected)) === null
                ? null
                : \App\Service\Appearance\SkinWeightProvider::builtIn($c),
            // What the six fields load with: the saved mix, else the built-in default.
            'skinDefault'  => $c === null ? null : \App\Service\Appearance\SkinWeightProvider::defaultFor($c),
            // The APPEARANCE card (Courtney, 2026-12-04): the fields load with the resolved profile
            // (saved fields, else the region preset); `appearancePreset` marks which are which.
            'appearance'       => $c === null ? null : $this->appearanceProfiles->forCountry($c)->toArray(),
            'appearancePreset' => $c === null ? null : \App\Service\Appearance\AppearanceProfileProvider::presetFor($c),
            'hairColorSwatches' => array_map(
                static fn (\App\Enum\Appearance\HairColor $h, string $label): array => ['color' => $h->value, 'label' => $label],
                \App\Service\Appearance\AppearanceProfile::HAIR_COLORS,
                \App\Service\Appearance\AppearanceProfile::HAIR_COLOR_LABELS,
            ),
            'textureLabels'    => \App\Service\Appearance\AppearanceProfile::TEXTURE_LABELS,
            'bmcGroup'     => 'Locations & land',
            'bmcTitle'     => 'Locations',
        ]);
    }

    /**
     * Promote a country to LIVE.
     *
     * CSRF IS PER COUNTRY, not per page. The precedent is league_qe_{id}: a page-wide token
     * scraped from one country's form would otherwise promote another.
     *
     * The readiness check runs again here. The button being enabled is not the check — an
     * operator with a page open from before a town failed enrichment would otherwise promote
     * a country that stopped being ready while they read it.
     */
    /**
     * Save this country's economy ladder anchoring (Courtney, 2026-11-28): which of the eight
     * economy rows its tiers read for money. See EconomyLadderAnchoring. The same setting is
     * editable on World > Economy's country table; both write the same two columns.
     */
    #[Route('/admin/locations/dashboard/economy', name: 'admin_locations_save_economy', methods: ['POST'])]
    public function saveEconomy(Request $request): Response
    {
        $code = strtoupper(trim((string) $request->request->get('country', '')));

        if (!$this->isCsrfTokenValid('locations_economy_' . $code, $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');

            return $this->backToScreen($code);
        }

        $profile   = $this->countryProfileRepository->findByCode($code);
        $anchoring = EconomyLadderAnchoring::tryFrom((string) $request->request->get('ladderAnchoring', ''));

        if ($profile === null || $anchoring === null) {
            $this->addFlash('danger', sprintf('Could not save the economy ladder for %s.', $code ?: '(none given)'));

            return $this->backToScreen($code ?: null);
        }

        $profile->setEconomyLadderAnchoring($anchoring);
        $typed = trim((string) $request->request->get('ladderRows', ''));
        $profile->setEconomyLadderRows($typed === '' ? null : array_map('trim', explode(',', $typed)));
        $this->em->flush();

        $rows = [];
        for ($t = 1; $t <= $profile->getLeagueTierCount(); $t++) {
            $rows[] = $profile->economyLadderRowFor($t);
        }
        $this->addFlash('success', sprintf(
            '%s economy ladder: %s. Tiers 1-%d read rows %s. Start a new game in %s to test it.',
            $code,
            $anchoring->label(),
            $profile->getLeagueTierCount(),
            implode(', ', $rows),
            $code,
        ));

        return $this->backToScreen($code);
    }

    /**
     * Rebuild this country's NPC clubs from the CURRENT economy config, keeping the clubs
     * (Courtney, 2026-11-28). Facilities and stored balances re-roll at the ladder row; names,
     * towns, plots, league places, kits, reputation and squads stay. Then the unclaimed world
     * packs are regenerated (queued) so new saves see it. Claimed packs are never touched.
     * See NpcClubGenerationService::rebuildFromEconomy(). Reached only from the preview's
     * confirm button, which shows the dry run first.
     */
    #[Route('/admin/locations/dashboard/economy-rebuild', name: 'admin_locations_rebuild_economy', methods: ['POST'])]
    public function rebuildEconomy(Request $request): Response
    {
        $code = strtoupper(trim((string) $request->request->get('country', '')));

        if (!$this->isCsrfTokenValid('locations_rebuild_economy_' . $code, $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');

            return $this->backToScreen($code);
        }

        if ($this->countryProfileRepository->findByCode($code) === null) {
            $this->addFlash('danger', sprintf('No country profile for %s.', $code ?: '(none given)'));

            return $this->backToScreen(null);
        }

        if ($request->request->get('confirm') !== 'yes') {
            $this->addFlash('warning', 'Tick the confirmation box to rebuild.');

            return $this->backToScreen($code);
        }

        $rows  = $this->npcClubGeneration->rebuildFromEconomy($code);
        $clubs = array_sum(array_column($rows, 'clubs'));

        if ($clubs === 0) {
            $this->addFlash('warning', sprintf('%s has no NPC clubs to rebuild.', $code));

            return $this->backToScreen($code);
        }

        $packs = 'World packs: no leagues found, nothing to rebuild.';
        $tiers = array_map(static fn ($l) => $l->getTier(), $this->leagueRepository->findByCountry($code));
        if ($tiers !== []) {
            try {
                $result = $this->worldPackOrchestrator->startRun($code, $tiers);
                $packs  = sprintf(
                    'Unclaimed world packs are regenerating (%d set(s) queued, claimed packs kept); follow it on World packs.',
                    count($result['sets']),
                );
            } catch (\App\Service\WorldPack\WorldPackGenerationAlreadyRunningException) {
                $packs = 'A world pack run is already in progress for this country, so packs were NOT rebuilt: '
                    . 'use Regenerate on World packs once it finishes.';
            }
        }

        $this->addFlash('success', sprintf(
            '%s: %d NPC clubs rebuilt from the current economy (facilities + balances, clubs kept); %d home kit(s) re-coloured to match the badge. %s',
            $code,
            $clubs,
            array_sum(array_column($rows, 'kitsFixed')),
            $packs,
        ));

        return $this->backToScreen($code);
    }

    #[Route('/admin/locations/dashboard/go-live', name: 'admin_locations_go_live', methods: ['POST'])]
    public function goLive(Request $request): Response
    {
        $code = strtoupper(trim((string) $request->request->get('country', '')));

        if (!$this->isCsrfTokenValid('locations_go_live_' . $code, $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');

            return $this->backToScreen($code);
        }

        $profile = $this->countryProfileRepository->findByCode($code);

        if ($profile === null) {
            // A flash, not a 404: the operator is mid-workflow on a screen that still works.
            $this->addFlash('danger', sprintf('No country profile for %s.', $code ?: '(none given)'));

            return $this->backToScreen(null);
        }

        $result = $this->goLiveService->goLive($profile);
        $this->addFlash($result['ok'] ? 'success' : 'danger', $result['message']);

        return $this->backToScreen($code);
    }

    /**
     * Give this country the standard eight-tier player ability band.
     *
     * THE BLOCKER USED TO NAME A SHELL COMMAND. "no StarterConfig::$leagueAbilityRanges entry
     * — app:country:bootstrap seeds it" is an admin panel telling an operator to go and find a
     * terminal, for nine lines of work that cost nothing and change no rows but one JSON
     * column. This is that step of the bootstrap, and nothing else of it.
     *
     * NOT REACHABLE FROM THE STARTER CONFIG SCREEN, which is why it has to live here. That
     * screen's grid is built from countries that already have League rows, so a country with
     * no pyramid yet — the state this blocker describes — has no row to type into.
     *
     * CSRF is per country, for the same reason goLive()'s is.
     */
    #[Route('/admin/locations/dashboard/ability-ranges', name: 'admin_locations_seed_ability_ranges', methods: ['POST'])]
    public function seedAbilityRanges(Request $request): Response
    {
        $code = strtoupper(trim((string) $request->request->get('country', '')));

        if (!$this->isCsrfTokenValid('locations_ability_ranges_' . $code, $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');

            return $this->backToScreen($code);
        }

        if ($this->countryProfileRepository->findByCode($code) === null) {
            $this->addFlash('danger', sprintf('No country profile for %s.', $code ?: '(none given)'));

            return $this->backToScreen(null);
        }

        $seeded = $this->abilityRangeService->seedDefaults($code);
        // AFTER the player band, because the staff seed is derived from it (A25). Reported
        // separately so "the player band was already there, the staff one was not" reads as
        // what it is rather than as nothing having happened.
        $staffSeeded = $this->staffAbilityRangeService->seedDefaults($code);

        $this->addFlash(
            $seeded || $staffSeeded ? 'success' : 'info',
            match (true) {
                $seeded && $staffSeeded => sprintf('Seeded the player and staff ability bands for %s.', $code),
                $seeded                 => sprintf('Seeded the player ability band for %s; it already had a staff band.', $code),
                $staffSeeded            => sprintf('Seeded the staff ability band for %s; it already had a player band.', $code),
                default                 => sprintf('%s already has player and staff ability bands — nothing was changed.', $code),
            },
        );

        return $this->backToScreen($code);
    }

    /**
     * Pick the currency a country's players see (Courtney, 2026-11-28).
     *
     * DISPLAY ONLY: money stays GBP pence. The app reads the country -> currency map from
     * GET /api/game-config `countryCurrencies`, seeds a new save's currency from its club's
     * country, and converts at draw time with the rates in `currencies`.
     *
     * Only an ENABLED Currency row is accepted. CSRF is per country, as goLive()'s is.
     */
    #[Route('/admin/locations/dashboard/currency', name: 'admin_locations_save_currency', methods: ['POST'])]
    public function saveCurrency(Request $request): Response
    {
        $code = strtoupper(trim((string) $request->request->get('country', '')));

        if (!$this->isCsrfTokenValid('locations_currency_' . $code, $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');

            return $this->backToScreen($code);
        }

        $profile = $this->countryProfileRepository->findByCode($code);
        if ($profile === null) {
            $this->addFlash('danger', sprintf('No country profile for %s.', $code ?: '(none given)'));

            return $this->backToScreen(null);
        }

        $currency = $this->currencyRepository->findByCode((string) $request->request->get('currency', ''));
        if ($currency === null || !$currency->isEnabled()) {
            $this->addFlash('danger', 'Pick an enabled currency.');

            return $this->backToScreen($code);
        }

        $before = $profile->getCurrencyCode();
        $profile->setCurrencyCode($currency->getCode());
        $this->em->flush();

        $this->addFlash(
            $before === $currency->getCode() ? 'info' : 'success',
            $before === $currency->getCode()
                ? sprintf('%s already uses %s.', $profile->getName(), $currency->getCode())
                : sprintf('%s now shows money in %s (%s). Players see it on their next config fetch; new saves start in it.', $profile->getName(), $currency->getName(), CurrencyRepository::label($currency)),
        );

        return $this->backToScreen($code);
    }

    /**
     * Save this country's skin-tone mix for generated people (Courtney, 2026-12-01): six
     * weights over SkinId, lightest first. All blank (or REVERT) goes back to the built-in
     * region table. Affects people generated from now on; existing people keep their look.
     */
    #[Route('/admin/locations/dashboard/skin-tones', name: 'admin_locations_save_skin_tones', methods: ['POST'])]
    public function saveSkinTones(Request $request): Response
    {
        $code = strtoupper(trim((string) $request->request->get('country', '')));

        if (!$this->isCsrfTokenValid('locations_skin_tones_' . $code, $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');

            return $this->backToScreen($code);
        }

        $profile = $this->countryProfileRepository->findByCode($code);
        if ($profile === null) {
            $this->addFlash('danger', sprintf('No country profile for %s.', $code ?: '(none given)'));

            return $this->backToScreen(null);
        }

        $weights = $request->request->get('revert') === '1' ? null : $request->request->all('skin');
        $country = Country::tryFrom($code);

        try {
            $profile->setSkinWeights($country === null
                ? $weights
                : \App\Service\Appearance\SkinWeightProvider::forStorage($weights, $country));
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('danger', 'Skin-tone mix not saved: ' . $e->getMessage());

            return $this->backToScreen($code);
        }
        $this->em->flush();

        $stored = $profile->getSkinWeights();
        $this->addFlash('success', $stored === null
            ? sprintf('%s skin tones follow the built-in table again.', $profile->getName())
            : sprintf('%s skin-tone mix saved (%s, lightest first). New people generated from now on use it.', $profile->getName(), implode(' / ', $stored)));

        return $this->backToScreen($code);
    }

    /**
     * Save this country's Appearance profile (Courtney, 2026-12-04): hair colour, hair texture,
     * facial hair, beard share and tattoo likelihood. Only fields that differ from the region
     * preset are stored, so saving the prefilled form unchanged stores nothing. REVERT clears all.
     * Affects people generated from now on; existing people keep their look.
     */
    #[Route('/admin/locations/dashboard/appearance', name: 'admin_locations_save_appearance', methods: ['POST'])]
    public function saveAppearance(Request $request): Response
    {
        $code = strtoupper(trim((string) $request->request->get('country', '')));

        if (!$this->isCsrfTokenValid('locations_appearance_' . $code, $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');

            return $this->backToScreen($code);
        }

        $profile = $this->countryProfileRepository->findByCode($code);
        if ($profile === null) {
            $this->addFlash('danger', sprintf('No country profile for %s.', $code ?: '(none given)'));

            return $this->backToScreen(null);
        }

        $submitted = $request->request->get('revert') === '1' ? null : [
            'hairColor'     => $request->request->all('hairColor'),
            'hairTexture'   => $request->request->all('hairTexture'),
            'facialHairPct' => $request->request->get('facialHairPct'),
            'beardPct'      => $request->request->get('beardPct'),
            'tattooPct'     => $request->request->get('tattooPct'),
        ];
        $country = Country::tryFrom($code);

        try {
            $profile->setAppearanceProfile($country === null || $submitted === null
                ? $submitted
                : \App\Service\Appearance\AppearanceProfileProvider::forStorage($submitted, $country));
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('danger', 'Appearance not saved: ' . $e->getMessage());

            return $this->backToScreen($code);
        }
        $this->em->flush();
        $this->appearanceProfiles->forget();

        $stored = $profile->getAppearanceProfile();
        $this->addFlash('success', $stored === null
            ? sprintf('%s appearance follows its regional preset.', $profile->getName())
            : sprintf('%s appearance saved (%s set, the rest follow the preset). New people generated from now on use it.',
                $profile->getName(), implode(', ', array_keys($stored))));

        return $this->backToScreen($code);
    }

    /** @return list<array{id: string, color: string}> the six tones, lightest first */
    public static function skinTones(): array
    {
        return array_map(
            static fn (\App\Enum\Appearance\SkinId $s): array => ['id' => $s->value, 'color' => $s->baseColor()],
            \App\Enum\Appearance\SkinId::cases(),
        );
    }

    /**
     * Top one town up to the plots its size calls for.
     *
     * UP TO TARGET, NOT ONE MORE, and that is a deliberate narrowing of what the design asked
     * for. LandPlotProvisioner reaps surplus free plots on reclassification and on claim or
     * hold release, so a plot added ABOVE a town's target would be retired again the next time
     * any of those happened — the button would appear to work and then quietly undo itself.
     * Making hand-added plots survive needs a `manual` column on land_plot and a change to the
     * one reap query three services share, which weakens the re-banding guarantee
     * LandPlotProvisioningRulesTest pins. Not worth it for a button.
     *
     * So: the button is offered only while a town is below target, and tops it up.
     */
    #[Route('/admin/locations/dashboard/add-plots', name: 'admin_locations_add_plots', methods: ['POST'])]
    public function addPlots(Request $request): Response
    {
        $id = (string) $request->request->get('location', '');

        if (!$this->isCsrfTokenValid('locations_add_plots_' . $id, $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');

            return $this->backToScreen(null);
        }

        $location = $id === '' ? null : $this->em->find(Location::class, $id);

        if ($location === null) {
            $this->addFlash('danger', 'That town no longer exists.');

            return $this->backToScreen(null);
        }

        $code  = $location->getCountryCode();
        $added = $this->provisioner->provisionLocation($location);

        $this->addFlash(
            $added > 0 ? 'success' : 'info',
            $added > 0
                ? sprintf('Added %d plot(s) to %s.', $added, $location->getTown())
                : sprintf(
                    '%s already has the plots its size calls for, or is not priced yet.',
                    $location->getTown(),
                ),
        );

        return $this->backToScreen($code);
    }

    /**
     * Author this country's club-naming content.
     *
     * THE BLOCKER THIS CLEARS USED TO NEED A DEPLOY. "missing from CountryContentRegistry"
     * pointed an operator at a 2,364-line PHP file; forty-six of the seventy-one Country cases
     * are in that state, so it is the normal condition of a new country rather than an edge.
     *
     * Validated hard before anything is stored — one of these lists is fed to sprintf(), and a
     * stray percent sign typed here would otherwise become a fatal inside club generation, a
     * long way from this form.
     */
    #[Route('/admin/locations/dashboard/content', name: 'admin_locations_save_content', methods: ['POST'])]
    public function saveContent(Request $request): Response
    {
        $code = strtoupper(trim((string) $request->request->get('country', '')));

        if (!$this->isCsrfTokenValid('locations_content_' . $code, $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');

            return $this->backToScreen($code);
        }

        $profile = $this->countryProfileRepository->findByCode($code);

        if ($profile === null) {
            $this->addFlash('danger', sprintf('No country profile for %s.', $code ?: '(none given)'));

            return $this->backToScreen(null);
        }

        $input = [];

        foreach (CountryNamingContentProvider::CATEGORIES as $category) {
            $input[$category] = self::splitLines((string) $request->request->get($category, ''));
        }

        $verdict = $this->namingContentService->save($profile, $input);

        if ($verdict->isEmpty() && !$verdict->hasRejections()) {
            $this->addFlash('info', sprintf('Nothing changed for %s.', $profile->getName()));
        } elseif (!$verdict->isEmpty()) {
            $this->addFlash('success', sprintf(
                'Saved %s for %s.',
                implode(', ', array_keys($verdict->accepted)),
                $profile->getName(),
            ));
        }

        // Each refusal names its category AND its reason. "Rejected" on its own leaves an
        // operator with nothing to do about it, and this is a form they are standing in front
        // of — the reason is the whole value.
        foreach ($verdict->rejected as $category => $why) {
            $this->addFlash('warning', sprintf('%s was not saved: %s', $category, $why));
        }

        foreach ($verdict->flatNotes() as $note) {
            $this->addFlash('info', $note);
        }

        return $this->backToScreen($code);
    }

    /**
     * Ask the model for this country's naming content.
     *
     * One billed call. POST-only and CSRF-guarded like every other spending trigger in this
     * codebase, and for the same reason: a crawler or a browser prefetch must not be able to
     * spend money.
     */
    #[Route('/admin/locations/dashboard/content/suggest', name: 'admin_locations_suggest_content', methods: ['POST'])]
    public function suggestContent(Request $request): Response
    {
        $code = strtoupper(trim((string) $request->request->get('country', '')));

        if (!$this->isCsrfTokenValid('locations_suggest_content_' . $code, $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token — nothing was asked for.');

            return $this->backToScreen($code);
        }

        $profile = $this->countryProfileRepository->findByCode($code);

        if ($profile === null) {
            $this->addFlash('danger', sprintf('No country profile for %s.', $code ?: '(none given)'));

            return $this->backToScreen(null);
        }

        try {
            $result = $this->namingContentService->suggest($profile, $request->request->getBoolean('overwrite'));
        } catch (NamingContentUnavailableException $e) {
            // "Could not ask" is the operator's configuration to fix, and must not read like
            // "asked, got something unusable" — which is reported per category below.
            $this->addFlash('danger', $e->getMessage());

            return $this->backToScreen($code);
        }

        /** @var \App\Service\CountryContent\ValidatedNamingContent $verdict */
        $verdict = $result['verdict'];

        // Accepted MINUS skipped: a category the validator was happy with but the overwrite
        // guard held back was not written, and saying it was would be a lie the operator
        // could only catch by reading the fields.
        $written = array_values(array_diff(array_keys($verdict->accepted), $result['skipped']));

        if ($written !== []) {
            $this->addFlash('success', sprintf(
                'Wrote %s for %s. Read them over before going live.',
                implode(', ', $written),
                $profile->getName(),
            ));
        }

        if ($result['skipped'] !== []) {
            $this->addFlash('info', sprintf(
                'Left %s alone — you had already authored them. Tick overwrite to replace them.',
                implode(', ', $result['skipped']),
            ));
        }

        foreach ($verdict->rejected as $category => $why) {
            $this->addFlash('warning', sprintf('%s was not usable: %s', $category, $why));
        }

        if ($written === [] && $verdict->rejected === [] && $result['skipped'] === []) {
            $this->addFlash('warning', sprintf('The model offered nothing usable for %s.', $profile->getName()));
        }

        return $this->backToScreen($code);
    }

    /**
     * Author this country's person-name pools.
     *
     * The pools name players, staff, scouts, agents and guardians. Thirty-nine of the
     * seventy-one countries ship with none, and until this screen existed the only way to give
     * one to a country was a deploy.
     */
    #[Route('/admin/locations/dashboard/names', name: 'admin_locations_save_names', methods: ['POST'])]
    public function saveNames(Request $request): Response
    {
        $code = strtoupper(trim((string) $request->request->get('country', '')));

        if (!$this->isCsrfTokenValid('locations_names_' . $code, $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');

            return $this->backToScreen($code);
        }

        $profile = $this->countryProfileRepository->findByCode($code);

        if ($profile === null) {
            $this->addFlash('danger', sprintf('No country profile for %s.', $code ?: '(none given)'));

            return $this->backToScreen(null);
        }

        $input = [];

        foreach (NamePoolService::LISTS as $list) {
            $input[$list] = self::splitLines((string) $request->request->get($list, ''));
        }

        $verdict = $this->namePools->save($profile, $input);

        if (!$verdict->isEmpty()) {
            $this->addFlash('success', sprintf(
                'Saved %s for %s.',
                implode(', ', array_keys($verdict->accepted)),
                $profile->getName(),
            ));
        } elseif (!$verdict->hasRejections()) {
            $this->addFlash('info', sprintf('Nothing changed for %s.', $profile->getName()));
        }

        foreach ($verdict->rejected as $list => $why) {
            $this->addFlash('warning', sprintf('%s was not saved: %s', $list, $why));
        }

        foreach ($verdict->flatNotes() as $note) {
            $this->addFlash('info', $note);
        }

        return $this->backToScreen($code);
    }

    /**
     * Ask the model for the shortfall on one list.
     *
     * ONE LIST PER REQUEST, which is what keeps each one a single short provider call well
     * inside the proxy's patience — the shape the shared BMC.runJobs runner drives, and the
     * reason this does not need the Messenger queue the town pull does.
     */
    #[Route('/admin/locations/dashboard/names/top-up', name: 'admin_locations_top_up_names', methods: ['POST'])]
    public function topUpNames(Request $request): Response
    {
        $code = strtoupper(trim((string) $request->request->get('country', '')));

        if (!$this->isCsrfTokenValid('locations_top_up_names_' . $code, $request->request->get('_token'))) {
            return $this->json(['success' => false, 'message' => 'Invalid CSRF token.'], 403);
        }

        $profile = $this->countryProfileRepository->findByCode($code);
        $list    = (string) $request->request->get('list', '');

        if ($profile === null || !\in_array($list, NamePoolService::LISTS, true)) {
            return $this->json(['success' => false, 'message' => 'Unknown country or list.'], 400);
        }

        try {
            $result = $this->namePools->topUp($profile, $list, NamePoolValidator::TARGET_PER_LIST);
        } catch (NamePoolUnavailableException $e) {
            return $this->json(['success' => false, 'message' => $e->getMessage()], 500);
        }

        /** @var \App\Service\CountryContent\ValidatedNamePool $verdict */
        $verdict  = $result['verdict'];
        $refused  = $verdict->rejected[$list] ?? null;
        $label    = $list === 'firstNames' ? 'first names' : 'surnames';

        if ($result['added'] === 0 && $refused === null) {
            return $this->json([
                'success' => true,
                'skipped' => true,
                'count'   => 0,
                'message' => sprintf('%s already at %d %s.', $profile->getName(), $result['held'], $label),
            ]);
        }

        if ($refused !== null) {
            return $this->json(['success' => false, 'count' => 0, 'message' => $refused], 500);
        }

        return $this->json([
            'success' => true,
            'count'   => $result['added'],
            'message' => sprintf('+%d %s for %s.', $result['added'], $label, $profile->getName()),
        ]);
    }

    /**
     * Delete every town in a country that no player holds, so the list can be rebuilt
     * (Courtney, 2026-12-02). Reached only from the dashboard's preview, which lists what
     * will be kept and why; the country code must be typed to confirm. Rules live in
     * LocationDeletionService::deleteAllTowns().
     */
    #[Route('/admin/locations/dashboard/delete-all-towns', name: 'admin_locations_delete_all_towns', methods: ['POST'])]
    public function deleteAllTowns(Request $request): Response
    {
        $code = strtoupper(trim((string) $request->request->get('country', '')));

        if (!$this->isCsrfTokenValid('locations_delete_all_towns_' . $code, $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token. Nothing was deleted.');

            return $this->backToScreen($code);
        }

        if ($this->countryProfileRepository->findByCode($code) === null) {
            $this->addFlash('danger', sprintf('No country profile for %s.', $code ?: '(none given)'));

            return $this->backToScreen(null);
        }

        if (strtoupper(trim((string) $request->request->get('confirmCode', ''))) !== $code) {
            $this->addFlash('warning', sprintf('Type %s to confirm. Nothing was deleted.', $code));

            return $this->redirect($this->generateUrl('admin', [
                'routeName'   => 'admin_locations_dashboard',
                'routeParams' => ['country' => $code, 'deleteTownsPreview' => 1],
            ]));
        }

        $result = $this->locationDeletion->deleteAllTowns($code);

        $this->addFlash($result['deleted'] > 0 ? 'success' : 'info', sprintf(
            '%s: %d town(s) deleted, with their unclaimed plots.%s',
            $code,
            $result['deleted'],
            $result['blocked'] === [] ? '' : sprintf(' %d kept because a player holds them.', \count($result['blocked'])),
        ));

        foreach ($result['blocked'] as $town => $why) {
            $this->addFlash('warning', sprintf('Kept %s: %s.', $town, $why));
        }

        return $this->backToScreen($code);
    }

    /** Put a country back on the shipped name pools. */
    #[Route('/admin/locations/dashboard/names/clear', name: 'admin_locations_clear_names', methods: ['POST'])]
    public function clearNames(Request $request): Response
    {
        $code = strtoupper(trim((string) $request->request->get('country', '')));

        if (!$this->isCsrfTokenValid('locations_clear_names_' . $code, $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');

            return $this->backToScreen($code);
        }

        $profile = $this->countryProfileRepository->findByCode($code);

        if ($profile === null) {
            $this->addFlash('danger', sprintf('No country profile for %s.', $code ?: '(none given)'));

            return $this->backToScreen(null);
        }

        $this->namePools->clear($profile);
        $this->addFlash('success', sprintf('%s is back on the shipped name pools.', $profile->getName()));

        return $this->backToScreen($code);
    }

    /**
     * Each name list's effective values and where they came from, for the form.
     *
     * @return array<string, array{values: list<string>, source: string, count: int}>
     */
    private function namePoolsFor(?string $code): array
    {
        $country = $code === null ? null : Country::tryFrom($code);

        if ($country === null) {
            return [];
        }

        $described = $this->namePoolProvider->describe($country->nationality());
        $out       = [];

        foreach (NamePoolService::LISTS as $list) {
            $out[$list] = [
                'values' => $described[$list],
                'source' => $described[$list . 'Source'],
                'count'  => \count($described[$list]),
            ];
        }

        return $out;
    }

    /** Put a country back on the built-in PHP lists. */
    #[Route('/admin/locations/dashboard/content/clear', name: 'admin_locations_clear_content', methods: ['POST'])]
    public function clearContent(Request $request): Response
    {
        $code = strtoupper(trim((string) $request->request->get('country', '')));

        if (!$this->isCsrfTokenValid('locations_clear_content_' . $code, $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');

            return $this->backToScreen($code);
        }

        $profile = $this->countryProfileRepository->findByCode($code);

        if ($profile === null) {
            $this->addFlash('danger', sprintf('No country profile for %s.', $code ?: '(none given)'));

            return $this->backToScreen(null);
        }

        $this->namingContentService->clear($profile);
        $this->addFlash('success', sprintf('%s is back on the built-in lists.', $profile->getName()));

        return $this->backToScreen($code);
    }

    /**
     * Each naming category's effective values and source, for the form.
     *
     * @return array<string, array{values: list<string>, source: string}>
     */
    private function namingContentFor(?string $code): array
    {
        $country = $code === null ? null : \App\Enum\Country::tryFrom($code);

        if ($country === null) {
            return [];
        }

        return $this->namingContent->describe($country);
    }

    /**
     * The five biggest towns, with their capacity and the plot target their size calls for.
     *
     * Two reused queries rather than one bespoke one: the towns, then
     * LocationCapacityService::forLocations() for plots and claims — so these figures come out
     * of the same shape the API serves rather than a second opinion about the same rows.
     *
     * `target` IS WHAT DECIDES WHETHER TOP UP IS OFFERED, and it has to be read from the
     * config rather than assumed. The template used to gate the button on a literal `< 4`,
     * which is only BIG's DEFAULT: a MEDIUM town at its target of 2 showed a button that did
     * nothing, and raising BIG above 4 on the Configuration screen HID the button on exactly
     * the towns that then needed it. Resolved here because plotsForCitySize() is where a
     * hand-edited config row is clamped and defaulted — a second reading of the raw array in
     * Twig would be the copy that drifts.
     *
     * @return list<array{location: Location, capacity: array<string, mixed>, target: int}>
     */
    private function topTowns(string $code): array
    {
        $towns = $this->locationRepository->findTopByPopulation($code, 5);

        if ($towns === []) {
            return [];
        }

        $capacity = $this->capacityService->forLocations(
            array_map(static fn (Location $l): string => (string) $l->getId(), $towns),
        );

        $config = $this->locationConfigRepository->getConfig();

        return array_map(static fn (Location $l): array => [
            'location' => $l,
            // forLocations() omits a location with no plots rather than zero-filling it.
            'capacity' => $capacity[(string) $l->getId()] ?? ['plots' => 0, 'claimed' => 0, 'available' => 0],
            'target'   => $config->plotsForCitySize($l->getCitySize()),
        ], $towns);
    }

    /**
     * Which country the screen is showing.
     *
     * THREE PLACES TO LOOK, and that is not defensive coding. AdminRouterSubscriber FORWARDS
     * rather than redirects, so a routeParams value arrives as a request attribute while the
     * outer URI still reads /admin?routeName=…&routeParams[country]=… — the same resolution
     * LocationEnrichmentController does, and its docblock says it was measured rather than
     * assumed.
     *
     * @param list<string> $known
     */
    private function resolveCountry(Request $request, ?string $country, array $known): ?string
    {
        $raw = $country
            ?? $request->query->get('country')
            ?? ($request->query->all('routeParams')['country'] ?? null);

        $code = \is_string($raw) ? strtoupper(trim($raw)) : '';

        if ($code !== '' && \in_array($code, $known, true)) {
            return $code;
        }

        return $known[0] ?? null;
    }

    private function backToScreen(?string $code): Response
    {
        $params = ['routeName' => 'admin_locations_dashboard'];

        if ($code !== null && $code !== '') {
            $params['routeParams'] = ['country' => $code];
        }

        return $this->redirect($this->generateUrl('admin', $params));
    }

    /**
     * Split a textarea into tokens, for both authoring forms on this screen.
     *
     * ONE PER LINE, never comma-separated. The data contains '1. FC', 'Città di',
     * 'Os Belenenses' and 'Estadio Municipal de %s', and the name pools will contain
     * 'Van der Berg' and "O'Neill" — a separator that can appear inside a token is a trap
     * waiting on the first country that uses one. A line is also how an operator reads a list.
     *
     * @return list<string>
     */
    private static function splitLines(string $raw): array
    {
        $lines = preg_split('/\R/u', $raw, -1, PREG_SPLIT_NO_EMPTY);

        return $lines === false ? [] : array_values(array_filter(array_map('trim', $lines), static fn (string $l): bool => $l !== ''));
    }
}
