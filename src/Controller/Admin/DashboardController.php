<?php

namespace App\Controller\Admin;

use App\Entity\Club;
use App\Service\WorldInitializationService;
use App\Entity\SyncRecord;
use App\Entity\User;
use App\Entity\GameConfig;
use App\Repository\GameConfigRepository;
use App\Repository\NpcClubRepository;
use App\Repository\PlayerRepository;
use App\Repository\PoolConfigRepository;
use App\Repository\SocialAccountConnectionRepository;
use App\Repository\SocialPostTemplateRepository;
use App\Repository\StarterConfigRepository;
use App\Repository\LanguageRepository;
use App\Service\Admin\AdminQueueCounts;
use App\Service\Admin\LeagueTierDefaultDiff;
use EasyCorp\Bundle\EasyAdminBundle\Config\Asset;
use EasyCorp\Bundle\EasyAdminBundle\Config\Menu\ControllerMenuItem;
use App\Service\ConfigImportExportService;
use App\Service\LeagueImportExportService;
use App\Service\NarrativeImportExportService;
use App\Service\TranslationCatalogueImportExportService;
use App\Service\TrophyConfigFactory;
use App\Controller\Admin\BetaRequestCrudController;
use App\Controller\Admin\DeletionRequestCrudController;
use App\Controller\Admin\LeagueCrudController;
use App\Controller\Admin\SocialPostTemplateCrudController;
use App\Controller\Admin\LanguageCrudController;
use App\Controller\Admin\TranslationCrudController;
use App\Controller\Admin\TranslationKeyCrudController;
use App\Enum\Appearance\TrophyFinish;
use App\Enum\Appearance\TrophyStyle;
use App\Enum\Country;
use App\Service\SetupTutorialValidator;
use App\Enum\ReputationTier;
use App\Repository\LeagueRepository;
use App\Service\LeagueService;
use App\Repository\CountryWorldPackCacheRepository;
use App\Service\NpcClubGenerationService;
use App\Service\WorldPackCacheService;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminDashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\Assets;
use EasyCorp\Bundle\EasyAdminBundle\Config\Dashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractDashboardController;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AdminDashboard(routePath: '/admin', routeName: 'admin')]
class DashboardController extends AbstractDashboardController
{
    public function __construct(
        private EntityManagerInterface $em,
        private GameConfigRepository $gameConfigRepository,
        private StarterConfigRepository $starterConfigRepository,
        private PoolConfigRepository $poolConfigRepository,
        private PlayerRepository $playerRepository,
        private NpcClubGenerationService $npcClubGenerationService,
        private NpcClubRepository $npcClubRepository,
        private LeagueRepository                 $leagueRepository,
        private LeagueService                    $leagueService,
        private CountryWorldPackCacheRepository  $worldPackCacheRepository,
        private \App\Repository\WorldPack\WorldPackSetRepository $worldPackSetRepository,
        private \App\Service\WorldPack\WorldPackSetTopUpService $worldPackSetTopUpService,
        private WorldPackCacheService            $worldPackCacheService,
        private \App\Repository\FacilityTemplateRepository $facilityTemplateRepository,
        private SocialAccountConnectionRepository $socialAccountConnectionRepository,
        private SocialPostTemplateRepository $socialPostTemplateRepository,
        private AdminQueueCounts $adminQueueCounts,
        private \App\Repository\Location\CountryProfileRepository $countryProfileRepository,
        private \App\Service\Economy\LeagueSizeResolver $leagueSizeResolver,
    ) {}

    // ── Dashboard ─────────────────────────────────────────────────────────

    #[IsGranted('ROLE_ADMIN')]
    public function index(): Response
    {
        // Only the headline totals are rendered server-side so the shell paints
        // immediately; every heavy panel (growth, leaderboards, pool breakdowns)
        // is fetched by the page from AdminStatsController and cached there.
        return $this->render('admin/dashboard.html.twig', [
            'stats' => [
                'users'        => $this->em->getRepository(User::class)->count([]),
                'clubs'        => $this->em->getRepository(Club::class)->count([]),
                'syncs'        => $this->em->getRepository(SyncRecord::class)->count([]),
                'invalidSyncs' => $this->em->getRepository(SyncRecord::class)->count(['isValid' => false]),
            ],
        ]);
    }

    // ── App Links ─────────────────────────────────────────────────────────

    #[Route('/admin/app-links', name: 'admin_app_links')]
    #[IsGranted('ROLE_ADMIN')]
    public function appLinks(): Response
    {
        return $this->render('admin/app_links.html.twig', [
            // The page strip's crumb and title, using the LIVE sidebar group label.
            'bmcGroup' => 'Config',
            'bmcTitle' => 'App links',
            'config' => $this->gameConfigRepository->getConfig(),
        ]);
    }

    #[Route('/admin/app-links/save', name: 'admin_app_links_save', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function saveAppLinks(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('save_app_links', $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_app_links']));
        }

        $config = $this->gameConfigRepository->getConfig();
        $config->setAndroidDownloadUrl($request->request->get('androidDownloadUrl', ''));
        $config->setIosDownloadUrl($request->request->get('iosDownloadUrl', ''));
        $config->setFacebookPageUrl($request->request->get('facebookPageUrl', ''));
        $config->setXProfileUrl($request->request->get('xProfileUrl', ''));
        $config->setBetaRequestEmail($request->request->get('betaRequestEmail', ''));
        $config->setRecaptchaSiteKey($request->request->get('recaptchaSiteKey', ''));
        $config->setRecaptchaSecretKey($request->request->get('recaptchaSecretKey', ''));
        $this->em->flush();

        $this->addFlash('success', 'App links saved.');
        return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_app_links']));
    }

    // ── Social Account Connections ──────────────────────────────────────────

    #[Route('/admin/social', name: 'admin_social_connections')]
    #[IsGranted('ROLE_ADMIN')]
    public function socialConnections(): Response
    {
        return $this->render('admin/social_connections.html.twig', [
            // The page strip's crumb and title, using the LIVE sidebar group label.
            'bmcGroup' => 'Comms',
            'bmcTitle' => 'Social connections',
            'connections'      => $this->socialAccountConnectionRepository->findAllOrdered(),
            'templates'        => $this->socialPostTemplateRepository->findAllOrdered(),
            'previewTemplate'  => null,
            'previewText'      => null,
            'previewRequested' => false,
            'schedulePeriods'  => \App\Enum\StatsPeriod::cases(),
            'scheduleConfig'   => $this->gameConfigRepository->getConfig(),
        ]);
    }

    #[Route('/admin/social/schedule/save', name: 'admin_social_schedule_save', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function socialScheduleSave(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('save_social_schedule', $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_social_connections']));
        }

        $config = $this->gameConfigRepository->getConfig();
        $submitted = $request->request->all('schedule');

        foreach (\App\Enum\StatsPeriod::cases() as $period) {
            $row = $submitted[$period->value] ?? [];
            $enabled = !empty($row['enabled']);
            $intervalHours = max(1, (int) ($row['intervalHours'] ?? $config->getAutoPostIntervalHours($period)));
            $config->setAutoPostSchedule($period, $enabled, $intervalHours);
        }

        $this->em->flush();

        $this->addFlash('success', 'Auto-post schedule saved.');
        return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_social_connections']));
    }

    #[Route('/admin/social/test/preview', name: 'admin_social_test_preview', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function socialTestPreview(Request $request, \App\Service\SocialPostRenderer $renderer): Response
    {
        if (!$this->isCsrfTokenValid('social_test_preview', $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_social_connections']));
        }

        $template = $this->socialPostTemplateRepository->find($request->request->get('templateId'));
        if ($template === null) {
            $this->addFlash('danger', 'Template not found.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_social_connections']));
        }

        $previewText = $renderer->render($template);

        return $this->render('admin/social_connections.html.twig', [
            // The page strip's crumb and title, using the LIVE sidebar group label.
            'bmcGroup' => 'Comms',
            'bmcTitle' => 'Social connections',
            'connections'      => $this->socialAccountConnectionRepository->findAllOrdered(),
            'templates'        => $this->socialPostTemplateRepository->findAllOrdered(),
            'previewTemplate'  => $template,
            'previewText'      => $previewText,
            'previewRequested' => true,
            'schedulePeriods'  => \App\Enum\StatsPeriod::cases(),
            'scheduleConfig'   => $this->gameConfigRepository->getConfig(),
        ]);
    }

    #[Route('/admin/social/test/publish', name: 'admin_social_test_publish', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function socialTestPublish(Request $request, \App\Service\SocialPostingService $postingService): Response
    {
        if (!$this->isCsrfTokenValid('social_test_publish', $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_social_connections']));
        }

        $template = $this->socialPostTemplateRepository->find($request->request->get('templateId'));
        $text     = (string) $request->request->get('renderedText', '');

        if ($template === null || $text === '') {
            $this->addFlash('danger', 'Nothing to publish — preview a template first.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_social_connections']));
        }

        $targets = array_filter(
            $this->socialAccountConnectionRepository->findAllActive(),
            fn (\App\Entity\SocialAccountConnection $c) => $c->getPlatform() === $template->getPlatform(),
        );

        if (empty($targets)) {
            $this->addFlash('warning', "No active {$template->getPlatform()->value} connections to publish to.");
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_social_connections']));
        }

        $posted = 0;
        foreach ($targets as $connection) {
            try {
                $postingService->post($connection, $text);
                $posted++;
            } catch (\App\Exception\SocialPostingException $e) {
                $this->addFlash('danger', "Failed to publish to {$connection->getDisplayName()}: {$e->getMessage()}");
            }
        }

        if ($posted > 0) {
            $this->addFlash('success', "Published to {$posted} connection(s).");
        }

        return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_social_connections']));
    }

    // ── Settings ──────────────────────────────────────────────────────────

    #[Route('/admin/settings', name: 'admin_settings')]
    #[IsGranted('ROLE_ADMIN')]
    public function settings(): Response
    {
        return $this->render('admin/settings.html.twig', [
            // The page strip's crumb and title, using the LIVE sidebar group label.
            'bmcGroup' => 'System',
            'bmcTitle' => 'Settings & tools',
        ]);
    }

    // ── Game Config ───────────────────────────────────────────────────────

    #[Route('/admin/game-config', name: 'admin_game_config')]
    #[IsGranted('ROLE_ADMIN')]
    public function gameConfig(): Response
    {
        return $this->render('admin/game_config.html.twig', [
            // The page strip's crumb and title, using the LIVE sidebar group label.
            'bmcGroup' => 'Config',
            'bmcTitle' => 'Game config',
            'config' => $this->gameConfigRepository->getConfig(),
            'tuningGroups' => \App\Service\ClientTuningCatalogue::GROUPS,
            'tuningKeys'   => \App\Service\ClientTuningCatalogue::KEYS,
            // Calibration workspace: the code default of every field, keyed by the form's input
            // name, so the page can show "Code default" and a changed-from-default filter. Read
            // from a fresh entity rather than restated, so it can never drift from the code.
            'gcDefaults'   => $this->gameConfigCodeDefaults(),
            // One Staff pool dial edited here too (scout judgement vs tier), saved back to PoolConfig.
            'poolConfig'   => $this->poolConfigRepository->getConfig(),
        ]);
    }

    /** @return array<string, mixed> input name => code default */
    private function gameConfigCodeDefaults(): array
    {
        $fresh = new \App\Entity\GameConfig();
        $defaults = [];
        foreach ((new \ReflectionClass($fresh))->getProperties() as $prop) {
            if ($prop->isStatic() || !$prop->isInitialized($fresh)) {
                continue;
            }
            $value = $prop->getValue($fresh);
            if ($value === null || is_scalar($value) || is_array($value)) {
                $defaults[$prop->getName()] = $value;
            }
        }
        foreach (\App\Service\ClientTuningCatalogue::KEYS as $key => $def) {
            $defaults['clientTuning[' . $key . ']'] = $def['default'];
        }
        $defaults['poolConfig[scoutJudgementBandBp]'] = (new \App\Entity\PoolConfig())->getScoutJudgementBandBp();

        return $defaults;
    }

    #[Route('/admin/game-config/save', name: 'admin_game_config_save', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function saveGameConfig(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('save_game_config', $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_game_config']));
        }

        $config = $this->gameConfigRepository->getConfig();
        $config->setCliqueRelationshipThreshold((int) $request->request->get('cliqueRelationshipThreshold', 20));
        $config->setCliqueSquadCapPercent((int) $request->request->get('cliqueSquadCapPercent', 30));
        $config->setCliqueMinTenureWeeks((int) $request->request->get('cliqueMinTenureWeeks', 3));

        $config->setBondMin((int) $request->request->get('bondMin', -100));
        $config->setBondMax((int) $request->request->get('bondMax', 100));
        $config->setBondNegativeDriftPerWeek((int) $request->request->get('bondNegativeDriftPerWeek', 1));
        $config->setBondPositiveDecayPerWeek((int) $request->request->get('bondPositiveDecayPerWeek', 1));
        $config->setBondDecayFloor((int) $request->request->get('bondDecayFloor', 50));
        $config->setBondNeglectWeeks((int) $request->request->get('bondNeglectWeeks', 8));
        $config->setBondNegativeRelationsThreshold((int) $request->request->get('bondNegativeRelationsThreshold', -20));
        $config->setBondMoraleDecayChance((float) $request->request->get('bondMoraleDecayChance', 0.1));
        $config->setBondMoraleDecayPenalty((int) $request->request->get('bondMoraleDecayPenalty', 5));
        $config->setBondOrganicGrowthBaseChance((float) $request->request->get('bondOrganicGrowthBaseChance', 0.05));
        $config->setBondOrganicGrowthLoyaltyDivisor((int) $request->request->get('bondOrganicGrowthLoyaltyDivisor', 20));
        $config->setBondOrganicGrowthAbilityDivisor((int) $request->request->get('bondOrganicGrowthAbilityDivisor', 100));
        $config->setBondOrganicGrowthDelta((int) $request->request->get('bondOrganicGrowthDelta', 5));
        $config->setBondManagerAmpDelta((int) $request->request->get('bondManagerAmpDelta', 5));
        $config->setBondIncidentNegativeDelta((int) $request->request->get('bondIncidentNegativeDelta', -10));
        $config->setBondIncidentPositiveDelta((int) $request->request->get('bondIncidentPositiveDelta', 8));
        $config->setCoachManagerTrustThreshold((int) $request->request->get('coachManagerTrustThreshold', -20));
        $config->setCoachManagerTrustDecayChance((float) $request->request->get('coachManagerTrustDecayChance', 0.15));
        $config->setCoachManagerTrustMoralePenalty((int) $request->request->get('coachManagerTrustMoralePenalty', 5));
        $config->setBaseXP((int) $request->request->get('baseXP', 10));
        $config->setBaseInjuryProbability((float) $request->request->get('baseInjuryProbability', 0.05));
        $config->setRegressionUpperThreshold((int) $request->request->get('regressionUpperThreshold', 14));
        $config->setRegressionLowerThreshold((int) $request->request->get('regressionLowerThreshold', 7));
        $config->setReputationDeltaBase((float) $request->request->get('reputationDeltaBase', 0.15));
        $config->setReputationDeltaFacilityMultiplier((float) $request->request->get('reputationDeltaFacilityMultiplier', 0.15));
        $config->setInjuryMinorWeight((int) $request->request->get('injuryMinorWeight', 60));
        $config->setInjuryModerateWeight((int) $request->request->get('injuryModerateWeight', 30));
        $config->setInjurySeriousWeight((int) $request->request->get('injurySeriousWeight', 10));
        $config->setPotentialOvershootMax((float) $request->request->get('potentialOvershootMax', 0.05));
        $config->setPotentialDecayRate((float) $request->request->get('potentialDecayRate', 0.5));
        $config->setCoachDevelopmentMaxMultiplier((float) $request->request->get('coachDevelopmentMaxMultiplier', 2.0));
        $config->setCoachDevelopmentMinSpecialism((int) $request->request->get('coachDevelopmentMinSpecialism', 20));
        $config->setCoachDevelopmentStackingFactor((float) $request->request->get('coachDevelopmentStackingFactor', 0.3));
        $config->setCoachMoraleInfluence((float) $request->request->get('coachMoraleInfluence', 0.5));

        // Facility Staff Morale
        $config->setFacilityMoraleFmBase((int) $request->request->get('facilityMoraleFmBase', 6));
        $config->setFacilityMoraleFmPerLevel((int) $request->request->get('facilityMoraleFmPerLevel', 2));
        $config->setFacilityMoraleNewBuildBonus((int) $request->request->get('facilityMoraleNewBuildBonus', 4));
        $config->setFacilityMoraleStaffShare((float) $request->request->get('facilityMoraleStaffShare', 0.34));
        $config->setFacilityMoraleStartMultiplier((float) $request->request->get('facilityMoraleStartMultiplier', 0.4));
        $config->setStaffMoraleBandFactorMid((float) $request->request->get('staffMoraleBandFactorMid', 0.6));
        $config->setStaffMoraleBandFactorHigh((float) $request->request->get('staffMoraleBandFactorHigh', 0.25));

        // Physical Degradation & Form
        $config->setAttributeHardCap((int) $request->request->get('attributeHardCap', 98));
        $config->setPhysicalDegradationAgeThreshold((int) $request->request->get('physicalDegradationAgeThreshold', 30));
        $config->setPhysicalDegradationRateMild((float) $request->request->get('physicalDegradationRateMild', 0.1));
        $config->setPhysicalDegradationRateModerate((float) $request->request->get('physicalDegradationRateModerate', 0.2));
        $config->setPhysicalDegradationRateSevere((float) $request->request->get('physicalDegradationRateSevere', 0.4));
        $config->setPhysicalDegradationPersonalityScale((float) $request->request->get('physicalDegradationPersonalityScale', 0.2));
        $config->setFormDevelopmentMatchCount((int) $request->request->get('formDevelopmentMatchCount', 5));
        $config->setFormDevelopmentThreshold((float) $request->request->get('formDevelopmentThreshold', 7.0));
        $config->setFormDevelopmentMultiplierMid((float) $request->request->get('formDevelopmentMultiplierMid', 0.6));
        $config->setFormDevelopmentMultiplierLow((float) $request->request->get('formDevelopmentMultiplierLow', 0.25));
        $config->setFormDevelopmentThresholdLow((float) $request->request->get('formDevelopmentThresholdLow', 5.0));

        $config->setScoutMoraleThreshold((int) $request->request->get('scoutMoraleThreshold', 40));
        $config->setScoutRevealWeeks((int) $request->request->get('scoutRevealWeeks', 2));
        $config->setScoutAbilityErrorRange((int) $request->request->get('scoutAbilityErrorRange', 30));
        $config->setScoutMaxAssignments((int) $request->request->get('scoutMaxAssignments', 5));
        $config->setScoutReportValidWeeks(
            (int) $request->request->get('scoutReportValidWeeks', 26)
        );
        $config->setScoutReportDecayRatePerWeek(
            (int) $request->request->get('scoutReportDecayRatePerWeek', 2)
        );
        $config->setNpcScoutRejectionCooldownWeeks(
            (int) $request->request->get('npcScoutRejectionCooldownWeeks', 52)
        );
        $config->setMissionGemRollThresholds([
            (float) $request->request->get('gemThreshold0', 0.25),
            (float) $request->request->get('gemThreshold1', 0.75),
            (float) $request->request->get('gemThreshold2', 0.85),
            (float) $request->request->get('gemThreshold3', 0.94),
        ]);
        $config->setPlayerFeeMultiplier((float) $request->request->get('playerFeeMultiplier', 1000.0));
        $config->setPlayerWageMultiplier((float) $request->request->get('playerWageMultiplier', 1.0));
        $config->setDefaultMoraleMin((int) $request->request->get('defaultMoraleMin', 50));
        $config->setDefaultMoraleMax((int) $request->request->get('defaultMoraleMax', 80));
        $config->setIncidentLowProfessionalismThreshold((int) $request->request->get('incidentLowProfessionalismThreshold', 6));
        $config->setIncidentLowProfessionalismChance((float) $request->request->get('incidentLowProfessionalismChance', 0.3));
        $config->setIncidentHighDeterminationThreshold((int) $request->request->get('incidentHighDeterminationThreshold', 15));
        $config->setIncidentHighDeterminationChance((float) $request->request->get('incidentHighDeterminationChance', 0.25));
        $config->setIncidentAltercationBaseChance((float) $request->request->get('incidentAltercationBaseChance', 0.10));
        $config->setIncidentAltercationSeriousBase((float) $request->request->get('incidentAltercationSeriousBase', 0.2));
        $config->setIncidentAltercationSeriousTemperamentScale((float) $request->request->get('incidentAltercationSeriousTemperamentScale', 0.5));

        $config->setGuardianConvinceMoraleBoost((int) $request->request->get('guardianConvinceMoraleBoost', 5));
        $config->setGuardianConvinceGuardianLoyaltyBoost((int) $request->request->get('guardianConvinceGuardianLoyaltyBoost', 8));
        $config->setGuardianConvinceGuardianDemandIncrease((int) $request->request->get('guardianConvinceGuardianDemandIncrease', 1));
        $config->setGuardianIgnoreMoralePenalty((int) $request->request->get('guardianIgnoreMoralePenalty', 8));
        $config->setGuardianIgnoreLoyaltyTraitPenalty((int) $request->request->get('guardianIgnoreLoyaltyTraitPenalty', 3));
        $config->setGuardianIgnoreGuardianLoyaltyPenalty((int) $request->request->get('guardianIgnoreGuardianLoyaltyPenalty', 12));
        $config->setGuardianIgnoreGuardianDemandIncrease((int) $request->request->get('guardianIgnoreGuardianDemandIncrease', 2));
        $config->setGuardianIgnoreSiblingMoralePenalty((int) $request->request->get('guardianIgnoreSiblingMoralePenalty', 5));
        $config->setGuardianIgnoreSiblingLoyaltyTraitPenalty((int) $request->request->get('guardianIgnoreSiblingLoyaltyTraitPenalty', 2));
        $config->setNonMatchFacilityIncomePercent((int) $request->request->get('nonMatchFacilityIncomePercent', 0));
        $config->setSeasonTicketHolderPercent((int) $request->request->get('seasonTicketHolderPercent', 60));
        $config->setMatchdayFoodUptakePercent((int) $request->request->get('matchdayFoodUptakePercent', 35));

        // POUNDS IN, PENCE STORED — the same * 100 the sponsor bands below do. Guarded for a
        // BLANK field the way the contract-value pair is: this is money nothing on the screen
        // shows the consequences of, and a cleared field casting to 0 would silently switch
        // weekly sponsor income off for every club. A blank means "leave the stored value
        // alone"; typing 0 is still how an operator turns it off deliberately.
        $rawSponsorWeekly = $request->request->get('sponsorWeeklyPence');
        if ($rawSponsorWeekly !== null && $rawSponsorWeekly !== '') {
            $config->setSponsorWeeklyPence((int) $rawSponsorWeekly * 100);
        }

        // THE TWO LADDERS. Both are sorted ascending by their setters, so the order typed into
        // the textarea does not have to be right. A malformed body leaves the stored list
        // alone rather than emptying it — an empty ladder is not a configuration the app can
        // walk, and `[]` is indistinguishable from "I meant to clear this", so the safe
        // reading is to keep what was there. Same shape as the bankruptcyDeductionTiers block
        // below, which is_array-guards for the same reason.
        $solvency = json_decode((string) $request->request->get('npcSolvencyThresholds', ''), true);
        if (is_array($solvency) && $solvency !== []) {
            $config->setNpcSolvencyThresholds($solvency);
        }

        $dofThresholds = json_decode((string) $request->request->get('dofWageBillThresholdPct', ''), true);
        if (is_array($dofThresholds) && $dofThresholds !== []) {
            $config->setDofWageBillThresholdPct($dofThresholds);
        }

        // Facility construction
        $config->setConstructionTimeMultiplier((float) $request->request->get('constructionTimeMultiplier', 1.0));
        $config->setFacilityConstructionFailureChance((float) $request->request->get('facilityConstructionFailureChance', 0.05));
        $config->setFacilityConstructionFailureCostMin((float) $request->request->get('facilityConstructionFailureCostMin', 5.0));
        $config->setFacilityConstructionFailureCostMax((float) $request->request->get('facilityConstructionFailureCostMax', 20.0));
        $config->setFacilityConstructionFailureTimeMin((int) $request->request->get('facilityConstructionFailureTimeMin', 2));
        $config->setFacilityConstructionFailureTimeMax((int) $request->request->get('facilityConstructionFailureTimeMax', 6));

        // Playing style influence
        $validAttributes = ['pace', 'technical', 'vision', 'power', 'stamina', 'heart'];
        $rawInfluence    = $request->request->all()['playingStyleInfluence'] ?? [];
        $influence       = [];
        foreach (['POSSESSION', 'DIRECT', 'COUNTER', 'HIGH_PRESS'] as $style) {
            $influence[$style] = array_values(
                array_intersect((array) ($rawInfluence[$style] ?? []), $validAttributes)
            );
        }
        $config->setPlayingStyleInfluence($influence);

        $config->setRetirementMinAge((int) $request->request->get('retirementMinAge', 30));
        $config->setRetirementMaxAge((int) $request->request->get('retirementMaxAge', 38));
        $config->setRetirementChance((float) $request->request->get('retirementChance', 0.35));
        $config->setDebugLoggingEnabled($request->request->has('debugLoggingEnabled'));

        // Wage multiplier tiers
        $rawTiers = $request->request->all('wageMultiplierTiers') ?: [];
        $tiers = [];
        // The form posts FROM ability (a floor). A blank floor counts as 0, the bottom row.
        $first = reset($rawTiers);
        if (is_array($first) && array_key_exists('fromAbility', $first)) {
            $rows = [];
            foreach ($rawTiers as $tier) {
                $rows[] = [
                    'fromAbility'      => ($tier['fromAbility'] ?? '') === '' ? 0 : max(0, (int) $tier['fromAbility']),
                    'playerMultiplier' => (float) ($tier['playerMultiplier'] ?? 1.0),
                    'staffMultiplier'  => (float) ($tier['staffMultiplier'] ?? 1.0),
                ];
            }
            $rawTiers = [];
            $tiers = \App\Entity\GameConfig::wageTiersFromMinimums($rows);
        }
        foreach ($rawTiers as $tier) {
            $maxAbility = isset($tier['maxAbility']) && $tier['maxAbility'] !== '' ? (int) $tier['maxAbility'] : null;
            $tiers[] = [
                'maxAbility'       => $maxAbility,
                'playerMultiplier' => (float) ($tier['playerMultiplier'] ?? 1.0),
                'staffMultiplier'  => (float) ($tier['staffMultiplier'] ?? 1.0),
            ];
        }
        if (!empty($tiers)) {
            $config->setWageMultiplierTiers($tiers);
        }
        // GUARDED LIKE THE wageMultiplierTiers BLOCK ABOVE, AND FOR A WORSE FAILURE. These two
        // multiply every generated wage (WorldPackClubGenerationService::buildPlayer(),
        // MarketPoolService::generatePlayers()), and the pair that was here read straight
        // through a bare (int): a field the operator CLEARED posts '', which casts to 0, and
        // the setters floor at 1. Live values of 2000/2800 therefore collapsed to 1/1 and
        // every player generated afterwards was priced at about a 2,400th of what it should
        // be — silently, with the form reporting a successful save.
        //
        // The old GET fallbacks of 10/40 could not help: this screen is ONE form that posts
        // every field (templates/admin/game_config.html.twig), so an ABSENT key is not a
        // state the admin can produce, while a BLANK one is a keystroke away. A blank field
        // now means "leave the stored value alone", which is the only reading that cannot
        // destroy a figure nothing on the screen displays the consequences of.
        $rawRandMin = $request->request->get('contractValueRandMin');
        $rawRandMax = $request->request->get('contractValueRandMax');
        if ($rawRandMin !== null && $rawRandMin !== '' && $rawRandMax !== null && $rawRandMax !== '') {
            $randMin = (int) $rawRandMin;
            $randMax = (int) $rawRandMax;
            $config->setContractValueRandMin(min($randMin, $randMax));
            $config->setContractValueRandMax(max($randMin, $randMax));
        }

        // Cards & Discipline
        $config->setYellowCardBaseChance((float) $request->request->get('yellowCardBaseChance', 0.08));
        $config->setRedCardBaseChance((float) $request->request->get('redCardBaseChance', 0.01));
        $config->setYellowCardAccumulationThreshold((int) $request->request->get('yellowCardAccumulationThreshold', 5));
        $config->setRedCardSuspensionMatches((int) $request->request->get('redCardSuspensionMatches', 1));
        $config->setTemperamentCardScale((float) $request->request->get('temperamentCardScale', 1.0));

        // Manager sacking
        $config->setManagerSackingWinRatioTrigger((float) $request->request->get('managerSackingWinRatioTrigger', 0.20));
        $config->setManagerSackingWinRatioRecovery((float) $request->request->get('managerSackingWinRatioRecovery', 0.25));
        $config->setManagerSackingMinGames((int) $request->request->get('managerSackingMinGames', 30));
        $config->setManagerSackingAttendancePenaltyPerWeek((float) $request->request->get('managerSackingAttendancePenaltyPerWeek', 0.05));

        // Inbox / notification frequencies
        $config->setFacilityMaintenanceFrequencyWeeks((int) $request->request->get('facilityMaintenanceFrequencyWeeks', 4));
        $config->setSystemNotificationFrequencyWeeks((int) $request->request->get('systemNotificationFrequencyWeeks', 8));

        // Client version gate: kept as it is when the field is not on the submitted form.
        $config->setMinClientApiVersion((int) $request->request->get('minClientApiVersion', $config->getMinClientApiVersion()));
        $config->setMinAppVersion((string) $request->request->get('minAppVersion', (string) $config->getMinAppVersion()));

        // Financial Penalties
        $config->setBankruptcyDeductionsEnabled((bool) $request->request->get('bankruptcyDeductionsEnabled', false));
        $config->setGameOverFanMoraleThreshold((int) $request->request->get('gameOverFanMoraleThreshold', 30));
        $config->setLiquidatedClubDeleteAfterDays((int) $request->request->get('liquidatedClubDeleteAfterDays', 30));
        $config->setPlotDormancyReclaimDays((int) $request->request->get('plotDormancyReclaimDays', 30));
        // Inactive account cleanup: each kept as it is when the field is not on the submitted form.
        $config->setInactiveAccountPruneMode((string) $request->request->get('inactiveAccountPruneMode', $config->getInactiveAccountPruneMode()));
        $config->setInactiveAccountPruneDays((int) $request->request->get('inactiveAccountPruneDays', $config->getInactiveAccountPruneDays()));
        $config->setInactiveAccountPruneWarningDays((int) $request->request->get('inactiveAccountPruneWarningDays', $config->getInactiveAccountPruneWarningDays()));
        $config->setInactiveAccountPruneMaxPerRun((int) $request->request->get('inactiveAccountPruneMaxPerRun', $config->getInactiveAccountPruneMaxPerRun()));
        $config->setInactiveAccountPruneProtectedEmails((string) $request->request->get('inactiveAccountPruneProtectedEmails', $config->getInactiveAccountPruneProtectedEmails()));
        $tiersJson = $request->request->get('bankruptcyDeductionTiers', '[]');
        $tiers = json_decode($tiersJson, true);
        if (is_array($tiers)) {
            $config->setBankruptcyDeductionTiers($tiers);
        }

        // THE TWO PER-TIER TABLES. Both use the sibling guard — a malformed or empty body
        // leaves the stored table alone rather than wiping it — because for these an empty
        // value is not a meaningful authoring choice: clearing the sponsor table means "fall
        // back to the flat fields", which is what an all-zero/absent table already does, and
        // clearing the ticket table means the same as eight zeros. Neither needs `[]` to be
        // reachable, so the safe reading of a blank body is "keep what was there".
        $sponsorPerTier = json_decode((string) $request->request->get('economySponsorBandsPerTierPence', ''), true);
        if (is_array($sponsorPerTier)) {
            $config->setEconomySponsorBandsPerTierPence($sponsorPerTier);
        }

        $ticketPerTier = json_decode((string) $request->request->get('economyTicketPricePerTierPence', ''), true);
        if (is_array($ticketPerTier) && $ticketPerTier !== []) {
            $config->setEconomyTicketPricePerTierPence($ticketPerTier);
        }

        // THE WEEKS LADDER, AND A BLANK FIELD IS MEANINGFUL HERE unlike the pence one above.
        // Null means "the app uses its own built-in ladder", so clearing the field has to be
        // able to REACH null — an is_array-only guard would make the shipped state
        // unauthorable once somebody had saved anything. A malformed body still leaves the
        // stored value alone: json_decode returns null for both "" and garbage, so the two are
        // separated on the raw string before decoding.
        $weeksRaw = trim((string) $request->request->get('bankruptcyDeductionWeeks', ''));

        if ($weeksRaw === '') {
            $config->setBankruptcyDeductionWeeks(null);
        } else {
            $weeks = json_decode($weeksRaw, true);

            if (is_array($weeks)) {
                $config->setBankruptcyDeductionWeeks($weeks);
            }
        }

        // League finances — form submits pounds; multiply by 100 to store pence
        // Pounds in the form, pence in the column — the same * 100 the sponsor bands do. The
        // "field missing from the POST" default is derived from the entity's own constant
        // rather than a second literal 250, so there is one figure to change.
        $config->setYouthScholarshipWagePence(
            (int) $request->request->get(
                'youthScholarshipWagePence',
                intdiv(GameConfig::DEFAULT_YOUTH_SCHOLARSHIP_WAGE_PENCE, 100),
            ) * 100,
        );
        $config->setSmallSponsorMin((int) $request->request->get('smallSponsorMin', 0) * 100);
        $config->setSmallSponsorMax((int) $request->request->get('smallSponsorMax', 0) * 100);
        $config->setMediumSponsorMin((int) $request->request->get('mediumSponsorMin', 0) * 100);
        $config->setMediumSponsorMax((int) $request->request->get('mediumSponsorMax', 0) * 100);
        $config->setLargeSponsorMin((int) $request->request->get('largeSponsorMin', 0) * 100);
        $config->setLargeSponsorMax((int) $request->request->get('largeSponsorMax', 0) * 100);
        $config->setLeaguePositionDecreasePercent((int) $request->request->get('leaguePositionDecreasePercent', 5));

        // Sponsor & investor offer probabilities
        $config->setSponsorProbabilityLocal((float) $request->request->get('sponsorProbabilityLocal', 0.30));
        $config->setSponsorProbabilityRegional((float) $request->request->get('sponsorProbabilityRegional', 0.20));
        $config->setSponsorProbabilityNational((float) $request->request->get('sponsorProbabilityNational', 0.10));
        $config->setSponsorProbabilityElite((float) $request->request->get('sponsorProbabilityElite', 0.05));
        $config->setInvestorProbabilityLocal((float) $request->request->get('investorProbabilityLocal', 0.20));
        $config->setInvestorProbabilityRegional((float) $request->request->get('investorProbabilityRegional', 0.12));
        $config->setInvestorProbabilityNational((float) $request->request->get('investorProbabilityNational', 0.06));
        $config->setInvestorProbabilityElite((float) $request->request->get('investorProbabilityElite', 0.02));

        // Sponsor & investor slot limits
        $maxSponsorsByTier = json_decode((string) $request->request->get('maxSponsorsByTier', ''), true);
        if (is_array($maxSponsorsByTier)) {
            $config->setMaxSponsorsByTier($maxSponsorsByTier);
        }
        $maxInvestorsByTier = json_decode((string) $request->request->get('maxInvestorsByTier', ''), true);
        if (is_array($maxInvestorsByTier)) {
            $config->setMaxInvestorsByTier($maxInvestorsByTier);
        }

        // Staff limits per club
        $config->setMaxCoachesPerClub((int) $request->request->get('maxCoachesPerClub', 15));
        $config->setMaxManagersPerClub((int) $request->request->get('maxManagersPerClub', 1));
        $config->setMaxDirectorsOfFootballPerClub((int) $request->request->get('maxDirectorsOfFootballPerClub', 1));
        $config->setMaxFacilityManagersPerClub((int) $request->request->get('maxFacilityManagersPerClub', 1));
        $config->setMaxChairmensPerClub((int) $request->request->get('maxChairmensPerClub', 1));
        $config->setMaxScoutsPerClub((int) $request->request->get('maxScoutsPerClub', 3));
        $config->setSignOnFeePercentMin((int) $request->request->get('signOnFeePercentMin', 0));
        $config->setSignOnFeePercentMax((int) $request->request->get('signOnFeePercentMax', 10));
        $config->setFreeTransfersPerSeason((int) $request->request->get('freeTransfersPerSeason', 3));
        $config->setPlayerTransferOutOfReachTierGap((int) $request->request->get('playerTransferOutOfReachTierGap', 3));
        $config->setPlayerTransferWagePremiumPerTier((float) $request->request->get('playerTransferWagePremiumPerTier', 1.0));
        $config->setPlayerContractMaxYears((int) $request->request->get('playerContractMaxYears', 5));
        $config->setPlayerContractRenewalCooldownWeeks((int) $request->request->get('playerContractRenewalCooldownWeeks', 8));
        $config->setPaAdviceDailyRequestLimit((int) $request->request->get('paAdviceDailyRequestLimit', 6));
        $config->setPaAdviceGlobalDailyCallLimit((int) $request->request->get('paAdviceGlobalDailyCallLimit', 500));
        $config->setPaCheatsEnabled((bool) $request->request->get('paCheatsEnabled', false));
        $config->setPaAdviceTimeoutSeconds((int) $request->request->get('paAdviceTimeoutSeconds', 8));
        $config->setGuideEnabled((bool) $request->request->get('guideEnabled', false));
        $config->setChristmasThemeEnabled((bool) $request->request->get('christmasThemeEnabled', false));
        $config->setChristmasThemeFrom((string) $request->request->get('christmasThemeFrom', '12-25'));
        $config->setChristmasThemeTo((string) $request->request->get('christmasThemeTo', '12-25'));
        $config->setShareRewardPounds((int) $request->request->get('shareRewardPounds', 10000));
        $config->setShareRewardCooldownHours((int) $request->request->get('shareRewardCooldownHours', 24));
        $config->setShareVisitRewardPounds((int) $request->request->get('shareVisitRewardPounds', 1000));
        $config->setShareVisitRewardsPerLink((int) $request->request->get('shareVisitRewardsPerLink', 25));
        $config->setShareVisitRewardsPerDay((int) $request->request->get('shareVisitRewardsPerDay', 50));

        $config->setCapacityCalculation((int) $request->request->get('capacityCalculation', 100));

        // Attendance ranges — clamp min to [0, max] before persisting
        foreach (['Local', 'Regional', 'National', 'Elite'] as $tier) {
            $minKey = 'attendance' . $tier . 'Min';
            $maxKey = 'attendance' . $tier . 'Max';
            $min = (int) $request->request->get($minKey, 0);
            $max = (int) $request->request->get($maxKey, 100);
            $max = max(0, min(100, $max));
            $min = max(0, min($max, $min)); // min cannot exceed max
            $config->{'set' . $minKey}($min);
            $config->{'set' . $maxKey}($max);
        }

        // Squad configuration
        $config->setSquadSizeMin((int) $request->request->get('squadSizeMin', 11));
        $config->setSquadSizeMax((int) $request->request->get('squadSizeMax', 25));

        // Morale / Motivation
        $config->setMoraleNormalLevel((int) $request->request->get('moraleNormalLevel', 65));
        $config->setMoraleDriftAboveNormalPerWeek((float) $request->request->get('moraleDriftAboveNormalPerWeek', 0.15));
        $config->setMoraleDriftBelowNormalPerWeek((float) $request->request->get('moraleDriftBelowNormalPerWeek', 0.05));
        $config->setMotivationReversionPerWeek((float) $request->request->get('motivationReversionPerWeek', 0.12));
        $config->setMotivationGameTimeBonus((float) $request->request->get('motivationGameTimeBonus', 1.6));
        $config->setMotivationGameTimeBonusFullShare((float) $request->request->get('motivationGameTimeBonusFullShare', 0.75));
        $config->setMotivationTeamFormMatches((int) $request->request->get('motivationTeamFormMatches', 5));
        $config->setMotivationTeamFormMaxBonus((float) $request->request->get('motivationTeamFormMaxBonus', 1.5));
        $config->setMotivationTeamFormMaxPenalty((float) $request->request->get('motivationTeamFormMaxPenalty', 1.0));
        $config->setMotivationTeamFormNeutralPpg((float) $request->request->get('motivationTeamFormNeutralPpg', 0.3333));
        $config->setMotivationShareStartsAcrossSquad((bool) $request->request->get('motivationShareStartsAcrossSquad', false));
        $config->setMotivationGameTimePenaltyWeightByRole($request->request->all('motivationGameTimePenaltyWeightByRole'));
        $config->setPlayerPromiseGrantMotivationMin((int) $request->request->get('playerPromiseGrantMotivationMin', 30));
        $config->setPlayerPromiseGrantMotivationMax((int) $request->request->get('playerPromiseGrantMotivationMax', 40));
        $config->setGametimePromiseBrokenMotivationDelta((int) $request->request->get('gametimePromiseBrokenMotivationDelta', -40));
        $config->setPlayerContractPromiseBrokenMotivationDelta((int) $request->request->get('playerContractPromiseBrokenMotivationDelta', -40));

        // Morale / Motivation: effects, promises, staff
        $config->setMoraleDevelopmentThresholdFull((int) $request->request->get('moraleDevelopmentThresholdFull', 60));
        $config->setMoraleDevelopmentThresholdMid((int) $request->request->get('moraleDevelopmentThresholdMid', 35));
        $config->setMoraleDevelopmentMultiplierMid((float) $request->request->get('moraleDevelopmentMultiplierMid', 0.6));
        $config->setMoraleDevelopmentMultiplierLow((float) $request->request->get('moraleDevelopmentMultiplierLow', 0.2));
        $config->setMotivationHighThreshold((int) $request->request->get('motivationHighThreshold', 75));
        $config->setMotivationMidThreshold((int) $request->request->get('motivationMidThreshold', 40));
        $config->setMotivationHighMultiplier((float) $request->request->get('motivationHighMultiplier', 1.2));
        $config->setMotivationMidMultiplier((float) $request->request->get('motivationMidMultiplier', 1.0));
        $config->setMotivationLowMultiplier((float) $request->request->get('motivationLowMultiplier', 0.75));
        $config->setMotivationPerformanceHighMultiplier((float) $request->request->get('motivationPerformanceHighMultiplier', 1.15));
        $config->setMotivationPerformanceLowMultiplier((float) $request->request->get('motivationPerformanceLowMultiplier', 0.85));
        $config->setMotivationPerformanceVeryLowMultiplier((float) $request->request->get('motivationPerformanceVeryLowMultiplier', 0.7));
        $config->setGametimePromiseKeptMotivationDelta((int) $request->request->get('gametimePromiseKeptMotivationDelta', 8));
        $config->setGametimePromiseKeptMoraleDelta((int) $request->request->get('gametimePromiseKeptMoraleDelta', 10));
        $config->setGametimePromiseBrokenMoraleDelta((int) $request->request->get('gametimePromiseBrokenMoraleDelta', -20));
        $config->setContractBreachMotivationDelta((int) $request->request->get('contractBreachMotivationDelta', -2));
        $config->setCliqueMotivationBleedShare((float) $request->request->get('cliqueMotivationBleedShare', 0.3));
        $config->setStaffResultMoraleWinLow((int) $request->request->get('staffResultMoraleWinLow', 10));
        $config->setStaffResultMoraleWinMid((int) $request->request->get('staffResultMoraleWinMid', 5));
        $config->setStaffResultMoraleWinHigh((int) $request->request->get('staffResultMoraleWinHigh', 2));
        $config->setStaffResultMoraleDrawLow((int) $request->request->get('staffResultMoraleDrawLow', 5));
        $config->setStaffResultMoraleDrawMid((int) $request->request->get('staffResultMoraleDrawMid', 3));
        $config->setStaffResultMoraleDrawHigh((int) $request->request->get('staffResultMoraleDrawHigh', 1));
        $config->setStaffResultMoraleLowBandMax((int) $request->request->get('staffResultMoraleLowBandMax', 50));
        $config->setStaffResultMoraleMidBandMax((int) $request->request->get('staffResultMoraleMidBandMax', 80));
        $config->setManagerMotivationBaseline((int) $request->request->get('managerMotivationBaseline', 60));
        $config->setManagerMotivationWeeklyDrift((int) $request->request->get('managerMotivationWeeklyDrift', 2));

        // Squad Roles
        $roleFields = [
            'squadRoleAppearanceExpectations' => 'setSquadRoleAppearanceExpectations',
            'squadRoleMoraleDecayPerWeek'     => 'setSquadRoleMoraleDecayPerWeek',
            'squadRoleMoraleBoostPerWeek'     => 'setSquadRoleMoraleBoostPerWeek',
            'squadRoleAutoAssignThresholds'   => 'setSquadRoleAutoAssignThresholds',
        ];
        foreach ($roleFields as $field => $setter) {
            $decoded = json_decode($request->request->get($field, '{}'), true);
            if (is_array($decoded)) {
                $config->$setter($decoded);
            }
        }

        // NPC club balance ranges — form submits pounds; store pence (* 100)
        $rawBalanceRanges = $request->request->all()['npcBalanceRange'] ?? [];
        $balanceRanges = [];
        for ($t = 1; $t <= 8; $t++) {
            $minPounds = max(0, (int) ($rawBalanceRanges[$t]['min'] ?? 0));
            $maxPounds = max(0, (int) ($rawBalanceRanges[$t]['max'] ?? 0));
            $minPounds = min($minPounds, max($minPounds, $maxPounds)); // min ≤ max
            $balanceRanges[] = ['min' => $minPounds * 100, 'max' => max($minPounds, $maxPounds) * 100];
        }
        if (!empty(array_filter($balanceRanges))) {
            $config->setNpcClubBalanceRanges($balanceRanges);
        }

        // Player Development Schedule
        $config->setDevelopmentTickFrequencyWeeks((int) $request->request->get('developmentTickFrequencyWeeks', 1));

        // Feature Cooldowns
        $config->setAddressSquadCooldownWeeks((int) $request->request->get('addressSquadCooldownWeeks', 4));
        $config->setFanEventCooldownWeeks((int) $request->request->get('fanEventCooldownWeeks', 2));
        $config->setSponsorOfferCooldownWeeks((int) $request->request->get('sponsorOfferCooldownWeeks', 8));
        $config->setInvestorOfferCooldownWeeks((int) $request->request->get('investorOfferCooldownWeeks', 12));
        $config->setScoutReportCooldownWeeks((int) $request->request->get('scoutReportCooldownWeeks', 2));
        $config->setYouthIntakeCooldownWeeks((int) $request->request->get('youthIntakeCooldownWeeks', 12));
        $config->setPlayerInteractionCooldownWeeks((int) $request->request->get('playerInteractionCooldownWeeks', 2));
        $config->setStaffMeetingCooldownWeeks((int) $request->request->get('staffMeetingCooldownWeeks', 4));

        // Pyramid News
        $config->setPyramidNewsFrequencyWeeks((int) $request->request->get('pyramidNewsFrequencyWeeks', 4));
        $pyramidNewsConfigJson = $request->request->get('pyramidNewsConfig', '{}');
        $pyramidNewsConfig = json_decode($pyramidNewsConfigJson, true);
        if (is_array($pyramidNewsConfig)) {
            $config->setPyramidNewsConfig($pyramidNewsConfig);
        }

        // Competition history — league win points per tier
        $rawLeagueWinPoints = $request->request->all('leagueWinPoints') ?: [];
        if (!empty($rawLeagueWinPoints)) {
            $leagueWinPoints = [];
            for ($tier = 1; $tier <= 8; $tier++) {
                $leagueWinPoints[$tier] = max(0, (int) ($rawLeagueWinPoints[$tier] ?? 0));
            }
            $config->setLeagueWinPoints($leagueWinPoints);
        }

        // Engine tuning (ClientTuningCatalogue). Only a value that differs from the catalogue
        // default is stored, so the row keeps recording just what an admin changed. A value
        // that does not parse leaves that key as it was and is reported, rather than failing
        // the whole save.
        $tuningInput = $request->request->all('clientTuning');
        $tuning      = $config->getClientTuning();
        $badTuning   = [];
        foreach (\App\Service\ClientTuningCatalogue::KEYS as $key => $def) {
            if (!array_key_exists($key, $tuningInput)) {
                continue;
            }
            [$ok, $value] = \App\Service\ClientTuningCatalogue::parse($key, $tuningInput[$key]);
            if (!$ok) {
                $badTuning[] = $key;
                continue;
            }
            if ($value == $def['default'] && gettype($value) === gettype($def['default'])) {
                unset($tuning[$key]);
            } else {
                $tuning[$key] = $value;
            }
        }
        $config->setClientTuning($tuning);

        // Linked Staff pool dial (shown in Staff & scouts). Blank leaves it alone.
        $poolInput = $request->request->all('poolConfig');
        if (($poolInput['scoutJudgementBandBp'] ?? '') !== '') {
            $this->poolConfigRepository->getConfig()->setScoutJudgementBandBp((int) $poolInput['scoutJudgementBandBp']);
        }
        if ($badTuning !== []) {
            $this->addFlash('warning', 'Not saved (invalid value): ' . implode(', ', $badTuning));
        }

        $this->em->flush();

        $this->addFlash('success', 'Game config saved.');
        return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_game_config']));
    }

    // ── Starter Config ────────────────────────────────────────────────────

    #[Route('/admin/starter-config', name: 'admin_starter_config')]
    #[IsGranted('ROLE_ADMIN')]
    public function starterConfig(): Response
    {
        $leagues = $this->leagueRepository->findAll();
        $dynamicLeagueTiers = [];
        foreach ($leagues as $league) {
            $dynamicLeagueTiers[$league->getCountry()][] = $league->getTier();
        }
        // Ensure tiers are unique and sorted
        foreach ($dynamicLeagueTiers as &$tiers) {
            $tiers = array_unique($tiers);
            sort($tiers);
        }

        return $this->render('admin/starter_config.html.twig', [
            // The page strip's crumb and title, using the LIVE sidebar group label so the
            // crumb and the open submenu agree — see configureMenuItems().
            'bmcGroup' => 'Config',
            'bmcTitle' => 'Starter config',
            'config' => $this->starterConfigRepository->getConfig(),
            'dynamicLeagueTiers' => $dynamicLeagueTiers,
        ]);
    }

    #[Route('/admin/starter-config/save', name: 'admin_starter_config_save', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function saveStarterConfig(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('save_starter_config', $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_starter_config']));
        }

        $config = $this->starterConfigRepository->getConfig();
        // Form submits pounds; multiply by 100 to store pence

        // The ACCOUNT's opening credit range — distinct from the club kitty above. Set as a
        // pair, because the setter normalises a transposed min/max rather than refusing the
        // whole form over it.
        $config->setUserStartingBalanceRangePounds(
            (int) $request->request->get('userStartingBalanceMinPounds', 5_000_000),
            (int) $request->request->get('userStartingBalanceMaxPounds', 6_000_000),
        );
        // Zero is a meaningful value here (unlimited), so the default on a missing field has to
        // be zero too — falling back to a positive number would impose a ceiling nobody typed.
        $config->setMaxEnrichmentRequestsPerUser((int) $request->request->get('maxEnrichmentRequestsPerUser', 0));

        // Setup flow: what the onboarding quiz pays, and whether a club stake has a floor.
        // Both fall back to the "off"/default value on a missing field rather than to something
        // positive — a quiz bonus or a funding minimum nobody typed would change what players
        // are paid and what they are allowed to do, silently.
        $config->setQuizBonusMultiplier((float) $request->request->get('quizBonusMultiplier', 1.0));
        // Pounds in the form, pence in the column — same convention as the balances above.
        // Zero means "no minimum", so zero is the right fallback.
        $config->setClubFundingMinimumPence((int) $request->request->get('clubFundingMinimumPounds', 0) * 100);
        $config->setClubFundingProjectionWeeks((int) $request->request->get('clubFundingProjectionWeeks', 13));
        // Form shows a multiple (2 = double the minimum), column stores hundredths. A missing
        // field keeps what is saved rather than lifting the ceiling.
        $config->setClubFundingMaxMultipleBp((int) round(100 * (float) $request->request->get(
            'clubFundingMaxMultiple',
            $config->getClubFundingMaxMultipleBp() / 100,
        )));
        // World pack buffer. Both fall back to the shipped default rather than to zero: a
        // target of 0 would switch the buffer off and a retention of 0 would prune a set's
        // payloads the moment it was claimed, breaking the retry replay — neither is something
        // a missing form field should be able to do.
        $config->setWorldPackSetTarget((int) $request->request->get('worldPackSetTarget', 2));
        $config->setWorldPackClaimedRetentionDays(
            max(1, (int) $request->request->get('worldPackClaimedRetentionDays', 7)),
        );
        $config->setStarterPlayerCount((int) $request->request->get('starterPlayerCount', 5));
        $config->setYouthPackSize((int) $request->request->get('youthPackSize', $config->getYouthPackSize()));
        $config->setStaffPackCoachCount((int) $request->request->get('staffPackCoachCount', $config->getStaffPackCoachCount()));
        $config->setStaffPackScoutCount((int) $request->request->get('staffPackScoutCount', $config->getStaffPackScoutCount()));
        $config->setPeoplePackTarget((int) $request->request->get('peoplePackTarget', $config->getPeoplePackTarget()));
        $config->setFreeAgentPackCount((int) $request->request->get('freeAgentPackCount', $config->getFreeAgentPackCount()));
        $config->setFreeAgentSeasonTopUpCount((int) $request->request->get('freeAgentSeasonTopUpCount', $config->getFreeAgentSeasonTopUpCount()));
        $config->setFreeAgentUpperTierPercent((int) $request->request->get('freeAgentUpperTierPercent', $config->getFreeAgentUpperTierPercent()));
        $config->setStarterCoachCount((int) $request->request->get('starterCoachCount', 1));
        $config->setStarterScoutCount((int) $request->request->get('starterScoutCount', 1));
        $config->setStarterManagerCount((int) $request->request->get('starterManagerCount', 1));
        $config->setStarterDirectorOfFootballCount((int) $request->request->get('starterDirectorOfFootballCount', 0));
        $config->setStarterFacilityManagerCount((int) $request->request->get('starterFacilityManagerCount', 0));
        $config->setStarterChairmanCount((int) $request->request->get('starterChairmanCount', 1));
        $config->setStarterSponsorTier($request->request->get('starterSponsorTier', 'SMALL'));
        $config->setStarterClubTier($request->request->get('starterClubTier', 'local'));

        $facilitiesRaw = trim((string) $request->request->get('defaultFacilities', '{}'));
        if (json_decode($facilitiesRaw) === null && $facilitiesRaw !== 'null') {
            $this->addFlash('danger', 'Default Facilities contains invalid JSON and was not saved. Please fix it and try again.');
        } else {
            $config->setDefaultFacilitiesJson($facilitiesRaw);
        }

        // Setup tutorial — a JSON textarea, same shape as Default Facilities above.
        //
        // Two deliberate differences. The setter ignores un-decodable input rather than
        // writing `[]`, so a typo in a 15-item blob cannot silently delete the tutorial; and
        // the parse failure is reported here, because the CLIENT reports nothing — its
        // `parseTutorial` cannot throw (setup is the one route a new account cannot skip), so
        // it drops bad items in silence. `app:check-setup-tutorial` is the deeper check;
        // this only catches "is it JSON at all".
        $tutorialRaw = trim((string) $request->request->get('setupTutorialConfig', ''));
        if ($tutorialRaw !== '') {
            $decodedTutorial = json_decode($tutorialRaw, true);
            if (!is_array($decodedTutorial)) {
                $this->addFlash('danger', 'Setup Tutorial contains invalid JSON and was not saved. Please fix it and try again.');
            } else {
                $config->setSetupTutorialConfigJson($tutorialRaw);
                foreach (SetupTutorialValidator::problems($decodedTutorial) as $problem) {
                    $this->addFlash('warning', 'Setup Tutorial: ' . $problem);
                }
            }
        }

        $npcConfigInput = $request->request->all('npcConfig') ?: [];
        $npcSquadConfig = [];
        foreach ($npcConfigInput as $tier => $fields) {
            $npcSquadConfig[$tier] = [
                'playerMin'               => (int) ($fields['playerMin'] ?? 15),
                'playerMax'               => (int) ($fields['playerMax'] ?? 25),
                'managerCount'            => (int) ($fields['managerCount'] ?? 1),
                'coachCount'              => (int) ($fields['coachCount'] ?? 1),
                'chairmanCount'           => (int) ($fields['chairmanCount'] ?? 1),
                'directorOfFootballCount' => (int) ($fields['directorOfFootballCount'] ?? 0),
                'facilityManagerCount'    => (int) ($fields['facilityManagerCount'] ?? 0),
                'scoutCount'              => (int) ($fields['scoutCount'] ?? 0),
                'foreignPercent'          => (int) ($fields['foreignPercent'] ?? 0),
            ];
            // Ensure min <= max
            if ($npcSquadConfig[$tier]['playerMin'] > $npcSquadConfig[$tier]['playerMax']) {
                $npcSquadConfig[$tier]['playerMax'] = $npcSquadConfig[$tier]['playerMin'];
            }
        }
        if (!empty($npcSquadConfig)) {
            $config->setNpcSquadConfig($npcSquadConfig);
        }

        $reputationTierValue = $request->request->get('starterReputationTier', 'local');
        $reputationTier      = ReputationTier::tryFrom($reputationTierValue) ?? ReputationTier::LOCAL;
        $config->setStarterReputationTier($reputationTier);

        // enabledCountries is no longer submitted or stored: a country is offered to players
        // when its CountryProfile is LIVE. See CountryProfileRepository::liveCountryCodes().

        $ranges = $request->request->all('leagueRanges') ?: [];
        // Basic validation: ensure values are numeric
        foreach ($ranges as $country => &$countryTiers) {
            foreach ($countryTiers as $tier => &$bounds) {
                $bounds['min'] = (int) ($bounds['min'] ?? 1);
                $bounds['max'] = (int) ($bounds['max'] ?? 100);
            }
        }
        unset($countryTiers, $bounds);

        // MERGED OVER WHAT IS STORED, NOT WRITTEN IN PLACE OF IT. The grid above is built
        // from countries that already have League rows (see starterConfig()), so a country
        // without a pyramid has no inputs on this page at all — and replacing the whole
        // column therefore DELETED its band, silently, on any save of this form for any
        // reason. That is exactly the country the locations dashboard's "Seed defaults"
        // button exists to give a band to, so the two features would have undone each other.
        // A country absent from the form keeps whatever it has; one present is replaced.
        $ranges = array_replace($config->getLeagueAbilityRanges(), $ranges);

        // Write league ability ranges directly — Doctrine's JSON change-detection
        // can silently skip updates when the stored data has mixed string/int types.
        $this->em->getConnection()->executeStatement(
            'UPDATE starter_config SET league_ability_ranges = :val WHERE id = :id',
            ['val' => json_encode($ranges), 'id' => $config->getId()]
        );

        // Fan base ranges — submitted as fanBaseRanges[1][min]=50000 etc.
        $fanBaseInput = $request->request->all('fanBaseRanges') ?: [];
        $fanBaseRanges = [];
        foreach ($fanBaseInput as $tier => $bounds) {
            $min = max(0, (int) ($bounds['min'] ?? 0));
            $max = max(0, (int) ($bounds['max'] ?? 0));
            $fanBaseRanges[(string) $tier] = ['min' => min($min, $max), 'max' => max($min, $max)];
        }
        if (!empty($fanBaseRanges)) {
            $config->setFanBaseRanges($fanBaseRanges);
        }

        // Fan base SHARE ladder — submitted as fanBaseSharePercent[1][min]=60 etc.
        //
        // ⚠️ A SEPARATE KEY FROM `fanBaseRanges` DIRECTLY ABOVE, and the two must never be
        // confused: those are absolute headcounts, these are percentages of a club's catchment.
        // Same submitted-array handling, with one extra rule — both bounds are clamped to 0-100,
        // because a share above 100% is not a share and would hand a club more fans than its
        // town has people.
        $fanShareInput = $request->request->all('fanBaseSharePercent') ?: [];
        $fanBaseSharePercent = [];
        foreach ($fanShareInput as $tier => $bounds) {
            $min = min(100, max(0, (int) ($bounds['min'] ?? 0)));
            $max = min(100, max(0, (int) ($bounds['max'] ?? 0)));
            $fanBaseSharePercent[(string) $tier] = ['min' => min($min, $max), 'max' => max($min, $max)];
        }
        if (!empty($fanBaseSharePercent)) {
            $config->setFanBaseSharePercent($fanBaseSharePercent);
        }

        // Fan base CEILING — submitted as fanBaseCeiling[1][min]=20000 etc. Absolute headcounts;
        // a share draw above max is anchored into min-max by the app. max 0 = no ceiling.
        if ($request->request->has('fanBaseCeiling')) {
            $fanBaseCeiling = [];
            foreach ($request->request->all('fanBaseCeiling') as $tier => $bounds) {
                $min = max(0, (int) ($bounds['min'] ?? 0));
                $max = max(0, (int) ($bounds['max'] ?? 0));
                $fanBaseCeiling[(string) $tier] = ['min' => min($min, $max), 'max' => max($min, $max)];
            }
            $config->setFanBaseCeiling($fanBaseCeiling);
        }

        $config->setFanBasePromotionIncrease((float) $request->request->get('fanBasePromotionIncrease', 0.20));
        $config->setFanBaseRelegationDecrease((float) $request->request->get('fanBaseRelegationDecrease', 0.10));

        $this->em->persist($config);
        $this->em->flush();

        $this->addFlash('success', 'Starter config saved.');
        return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_starter_config']));
    }

    // ── Narrative Content ─────────────────────────────────────────────────

    #[Route('/admin/narrative/content', name: 'admin_narrative_content')]
    #[IsGranted('ROLE_ADMIN')]
    public function narrativeContent(): Response
    {
        return $this->render('admin/content_import_export.html.twig', [
            // SYSTEM, not the domain's own group, and the pin slug of the sidebar entry
            // these hang off. They have no menu item of their own — the only way in is the
            // "Details" link on System → Import / Export — so without bmc_page the layout
            // derives no slug at all and the pin silently does nothing. Pointing both at the
            // parent keeps the crumb and the highlighted sidebar row agreeing with each other.
            'bmcGroup' => 'System',
            'bmcTitle' => 'Narrative import / export',
            'bmc_page' => 'import-export',
            'domain'   => [
                'key'   => 'narrative', 'title' => 'Narrative content', 'icon' => 'scroll',
                'export' => 'admin_narrative_export', 'import' => 'admin_narrative_import',
                'token' => 'narrative_import', 'file' => 'narrative_file',
                'blurb' => 'The authored content the engine draws on, as one JSON file.',
                'carries' => [
                    'Event templates, all categories',
                    'Facility templates, active and inactive',
                    'Player archetypes',
                    'Tactical advantages — the matrix',
                ],
                'importBlurb' => 'Upserted by slug. Records absent from the file are left alone, so a partial export adds without removing.',
                'clear' => 'Clear existing narrative content before importing',
            ],
        ]);
    }

    #[Route('/admin/narrative/export', name: 'admin_narrative_export', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function narrativeExport(NarrativeImportExportService $service): StreamedResponse
    {
        $data     = $service->export();
        $filename = 'wunderkind-narrative-' . date('Y-m-d') . '.json';
        $json     = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        $response = new StreamedResponse(function () use ($json) {
            echo $json;
        });

        $disposition = HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename);
        $response->headers->set('Content-Type', 'application/json');
        $response->headers->set('Content-Disposition', $disposition);

        return $response;
    }

    #[Route('/admin/narrative/import', name: 'admin_narrative_import', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function narrativeImport(Request $request, NarrativeImportExportService $service): Response
    {
        if (!$this->isCsrfTokenValid('narrative_import', $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_narrative_content']));
        }

        $file = $request->files->get('narrative_file');
        if ($file === null || !$file->isValid()) {
            $this->addFlash('danger', 'No valid file uploaded.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_narrative_content']));
        }

        $raw = file_get_contents($file->getPathname());
        if ($raw === false) {
            $this->addFlash('danger', 'Could not read uploaded file.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_narrative_content']));
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $this->addFlash('danger', 'Invalid JSON — could not parse the uploaded file.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_narrative_content']));
        }

        $clearFirst = $request->request->has('clear_before_import');
        if ($clearFirst) {
            $service->clearAll();
            $this->addFlash('warning', 'Existing narrative data cleared before import.');
        }

        $result = $service->import($data);

        if (!empty($result['errors'])) {
            foreach ($result['errors'] as $error) {
                $this->addFlash('warning', $error);
            }
        }

        $this->addFlash('success', sprintf(
            'Import complete — %d created, %d updated.',
            $result['created'],
            $result['updated'],
        ));

        return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_narrative_content']));
    }

    // ── Config Import / Export ────────────────────────────────────────────

    #[Route('/admin/config/content', name: 'admin_config_content')]
    #[IsGranted('ROLE_ADMIN')]
    public function configContent(): Response
    {
        return $this->render('admin/content_import_export.html.twig', [
            // SYSTEM, not the domain's own group, and the pin slug of the sidebar entry
            // these hang off. They have no menu item of their own — the only way in is the
            // "Details" link on System → Import / Export — so without bmc_page the layout
            // derives no slug at all and the pin silently does nothing. Pointing both at the
            // parent keeps the crumb and the highlighted sidebar row agreeing with each other.
            'bmcGroup' => 'System',
            'bmcTitle' => 'Config import / export',
            'bmc_page' => 'import-export',
            'domain'   => [
                'key'   => 'config', 'title' => 'Configuration', 'icon' => 'sliders-horizontal',
                'export' => 'admin_config_export', 'import' => 'admin_config_import',
                'token' => 'config_import', 'file' => 'config_file',
                'blurb' => 'Game, starter and pool settings as one JSON file.',
                'carries' => [
                    'Game config — engine, scouting, morale, guardian, incidents',
                    'Starter config — starting balance, initial staff counts, tiers',
                    'Pool config — generation ranges, position weights, pool targets',
                ],
                'importBlurb' => 'Only keys present in the file are applied, so a partial export is safe to import. There is deliberately no clear-first here and no undo — <strong>export a backup first</strong>.',
            ],
        ]);
    }

    #[Route('/admin/config/export', name: 'admin_config_export', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function configExport(ConfigImportExportService $service): StreamedResponse
    {
        $data     = $service->export();
        $filename = 'wunderkind-config-' . date('Y-m-d') . '.json';
        $json     = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        $response = new StreamedResponse(function () use ($json) {
            echo $json;
        });

        $disposition = HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename);
        $response->headers->set('Content-Type', 'application/json');
        $response->headers->set('Content-Disposition', $disposition);

        return $response;
    }

    #[Route('/admin/config/import', name: 'admin_config_import', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function configImport(Request $request, ConfigImportExportService $service): Response
    {
        if (!$this->isCsrfTokenValid('config_import', $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_config_content']));
        }

        $file = $request->files->get('config_file');
        if ($file === null || !$file->isValid()) {
            $this->addFlash('danger', 'No valid file uploaded.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_config_content']));
        }

        $raw = file_get_contents($file->getPathname());
        if ($raw === false) {
            $this->addFlash('danger', 'Could not read uploaded file.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_config_content']));
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $this->addFlash('danger', 'Invalid JSON — could not parse the uploaded file.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_config_content']));
        }

        $result = $service->import($data);

        if (!empty($result['errors'])) {
            foreach ($result['errors'] as $error) {
                $this->addFlash('warning', $error);
            }
        }

        if ($result['applied']) {
            $this->addFlash('success', 'Config imported successfully.');
        }

        return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_config_content']));
    }

    // ── Translations Import / Export ─────────────────────────────────────

    #[Route('/admin/translations/content', name: 'admin_translations_content')]
    #[IsGranted('ROLE_ADMIN')]
    public function translationsContent(LanguageRepository $languageRepository): Response
    {
        return $this->render('admin/content_import_export.html.twig', [
            // SYSTEM, not the domain's own group, and the pin slug of the sidebar entry
            // these hang off. They have no menu item of their own — the only way in is the
            // "Details" link on System → Import / Export — so without bmc_page the layout
            // derives no slug at all and the pin silently does nothing. Pointing both at the
            // parent keeps the crumb and the highlighted sidebar row agreeing with each other.
            'bmcGroup' => 'System',
            'bmcTitle' => 'Translations import / export',
            'bmc_page' => 'import-export',
            'domain'   => [
                'key'   => 'translations', 'title' => 'Generic translations', 'icon' => 'languages',
                'export' => 'admin_translations_export', 'import' => 'admin_translations_import',
                'token' => 'translations_import', 'file' => 'translations_file',
                'blurb' => 'The generic UI-copy catalogue, one language at a time. Narrative text has its own Translations action on each entity and is not covered here.',
                'importBlurb' => 'Keys in the file are written against the target language. Anything already there and not in the file is left alone.',
                'clear' => "Clear this language's values before importing",
            ],
            'languages' => $languageRepository->findEnabled(),
        ]);
    }

    #[Route('/admin/translations/export', name: 'admin_translations_export', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function translationsExport(Request $request, LanguageRepository $languageRepository, TranslationCatalogueImportExportService $service): Response
    {
        $language = $languageRepository->findByCode((string) $request->query->get('language', ''));
        $default  = $languageRepository->findDefault();

        if ($language === null || $default === null) {
            $this->addFlash('danger', 'Choose a valid language to export.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_translations_content']));
        }

        $data     = $service->export($language, $default);
        $filename = 'wunderkind-translations-' . $language->getCode() . '-' . date('Y-m-d') . '.json';
        $json     = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        $response = new StreamedResponse(function () use ($json) {
            echo $json;
        });

        $disposition = HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename);
        $response->headers->set('Content-Type', 'application/json');
        $response->headers->set('Content-Disposition', $disposition);

        return $response;
    }

    #[Route('/admin/translations/import', name: 'admin_translations_import', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function translationsImport(Request $request, LanguageRepository $languageRepository, TranslationCatalogueImportExportService $service): Response
    {
        if (!$this->isCsrfTokenValid('translations_import', $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_translations_content']));
        }

        $target = $languageRepository->findByCode((string) $request->request->get('language', ''));
        if ($target === null) {
            $this->addFlash('danger', 'Choose a valid target language for this import.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_translations_content']));
        }

        $file = $request->files->get('translations_file');
        if ($file === null || !$file->isValid()) {
            $this->addFlash('danger', 'No valid file uploaded.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_translations_content']));
        }

        $raw = file_get_contents($file->getPathname());
        if ($raw === false) {
            $this->addFlash('danger', 'Could not read uploaded file.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_translations_content']));
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $this->addFlash('danger', 'Invalid JSON — could not parse the uploaded file.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_translations_content']));
        }

        $clearFirst = $request->request->has('clear_before_import');
        $result     = $service->import($data, $target, $clearFirst);

        if (!empty($result['errors'])) {
            foreach ($result['errors'] as $error) {
                $this->addFlash('warning', $error);
            }
        }

        if ($clearFirst) {
            $this->addFlash('warning', sprintf(
                'Cleared %d existing %s value(s) before importing; %d key(s) with no remaining translation in any language were removed entirely.',
                $result['cleared'],
                $target->getCode(),
                $result['prunedKeys'],
            ));
        }

        $this->addFlash('success', sprintf(
            'Import complete — %d created, %d updated.',
            $result['created'],
            $result['updated'],
        ));

        return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_translations_content']));
    }

    // ── NPC Clubs ─────────────────────────────────────────────────────────

    #[Route('/admin/npc-clubs/content', name: 'admin_npc_clubs_content')]
    #[IsGranted('ROLE_ADMIN')]
    public function npcClubsContent(): Response
    {
        $config      = $this->poolConfigRepository->getConfig();
        $gameConfig  = $this->gameConfigRepository->getConfig();
        $facilities  = $this->facilityTemplateRepository->findBy(['isActive' => true]);

        return $this->render('admin/npc_clubs_content.html.twig', [
            // The page strip's crumb and title, using the LIVE sidebar group label.
            'bmcGroup' => 'World',
            'bmcTitle' => 'Generate',
            'config'               => $config,
            'gameConfig'           => $gameConfig,
            'facilities'           => $facilities,
            'clubCount'            => $this->npcClubRepository->count([]),
            'clubPool'             => $this->clubPoolRows(),
            // Every country in the database, not the enum's compiled generation-capable list, so
            // a country created on the locations dashboard can be generated without a deploy.
            'generatorCountries'   => $this->countryProfileRepository->nameMap(),
        ]);
    }

    /**
     * The Generate page's CLUB POOL list: one row per country in the database (name, league
     * tiers, pool clubs), sorted by name. Built from the countries table so a country added on
     * the locations dashboard shows up without a deploy; a club country with no country row
     * still gets a row (by code) so no club is hidden from the total.
     *
     * @return list<array{code: string, name: string, tiers: int, clubs: int}>
     */
    private function clubPoolRows(): array
    {
        $names = $this->countryProfileRepository->nameMap();
        $tiers = $this->leagueRepository->countTiersByCountry();
        $clubs = array_map('array_sum', $this->npcClubRepository->getCountsByCountryAndTier());

        $rows = [];
        foreach (array_unique(array_merge(array_keys($names), array_keys($clubs))) as $code) {
            $code   = (string) $code;
            $rows[] = [
                'code'  => $code,
                'name'  => $names[$code] ?? $code,
                'tiers' => $tiers[$code] ?? 0,
                'clubs' => $clubs[$code] ?? 0,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $rows;
    }

    #[Route('/admin/npc-clubs/save-facility-config', name: 'admin_npc_clubs_save_facility_config', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function saveNpcFacilityConfig(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('npc_facility_config', $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_npc_clubs_content']));
        }

        $gameConfig  = $this->gameConfigRepository->getConfig();
        $rawBands    = $request->request->all('facilityRanges');
        $bands       = [];

        for ($band = 0; $band < 4; $band++) {
            $bandData = $rawBands[$band] ?? [];
            foreach ($bandData as $slug => $minMax) {
                $min = max(0, (int) ($minMax['min'] ?? 0));
                $max = max($min, (int) ($minMax['max'] ?? 0));
                $bands[$band][$slug] = ['min' => $min, 'max' => $max];
            }
        }

        $gameConfig->setNpcFacilityLevelRanges($bands);
        $this->em->flush();

        $this->addFlash('success', 'Facility level ranges saved.');
        return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_npc_clubs_content']));
    }

    #[Route('/admin/npc-clubs/save-size-weights', name: 'admin_npc_clubs_save_size_weights', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function saveNpcClubSizeWeights(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('npc_size_weights', $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_npc_clubs_content']));
        }

        $gameConfig = $this->gameConfigRepository->getConfig();
        $raw        = $request->request->all('sizeWeights');

        $weights = [];
        foreach (['tier1', 'tier8'] as $row) {
            $rowData = $raw[$row] ?? [];
            $weights[$row] = [
                'big'    => max(0, (int) ($rowData['big'] ?? 0)),
                'medium' => max(0, (int) ($rowData['medium'] ?? 0)),
                'small'  => max(0, (int) ($rowData['small'] ?? 0)),
            ];
        }

        $gameConfig->setNpcClubSizeWeights($weights);
        $this->em->flush();

        $this->addFlash('success', 'City size weights saved.');
        return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_npc_clubs_content']));
    }

    #[Route('/admin/leagues/overview', name: 'admin_leagues_overview')]
    #[IsGranted('ROLE_ADMIN')]
    public function leaguesOverview(): Response
    {
        $leagues = $this->leagueRepository->findAllWithSponsors();

        $leaguesByCountry = [];
        foreach ($leagues as $league) {
            $leaguesByCountry[$league->getCountry()][$league->getTier()] = $league;
        }
        ksort($leaguesByCountry);

        // Flat list for the "League Tier Defaults" bulk-apply picker, grouped the same way.
        usort($leagues, fn ($a, $b) => [$a->getCountry(), $a->getTier()] <=> [$b->getCountry(), $b->getTier()]);

        return $this->render('admin/leagues_content.html.twig', [
            'leaguesByCountry' => $leaguesByCountry,
            'bmcGroup'         => 'World',
            'bmcTitle'         => 'League overview',
            // Which leagues have drifted from the tier row they are meant to follow, keyed by
            // league id. One map feeds the grid's orange cells, the country tabs' counts and
            // the per-field marks in the pyramids, so there is exactly one definition of
            // "differs". No extra queries: every League is already loaded above.
            'leagueDiffs'      => LeagueTierDefaultDiff::forLeagues($leagues, $this->gameConfigRepository->getConfig()),
            'clubsByLeague'    => $this->npcClubRepository->getAllGroupedByLeague(),
            // The TV pool's divisor per league, so the quick-edit modal can show what a pool
            // will be divided by BEFORE the operator saves. Through the resolver rather than
            // counting $clubsByLeague, because an authored `slots` overrides the count and the
            // screen must show the figure the server will actually use.
            'leagueSizes'      => array_reduce(
                $leagues,
                function (array $carry, \App\Entity\League $l): array {
                    $carry[(string) $l->getId()] = $this->leagueSizeResolver->sizeOf($l);

                    return $carry;
                },
                [],
            ),
            'countryLabels'    => Country::labelMap(),
            'allLeagues'       => $leagues,
            'tierDefaults'     => $this->gameConfigRepository->getConfig()->getLeagueTierDefaults(),
            // Trophy pickers (per-tier defaults table + per-league quick-edit modal)
            // build their option lists from the enums, which mirror the trophy
            // sprite's own TROPHY_STYLES/TROPHY_FINISHES/KIT_COLORS — never from a
            // hand-written list in the template. Same rule as the country/nationality
            // lists (see CLAUDE.md's World Generation note).
            'trophyStyles'     => array_map(
                static fn (TrophyStyle $s): array => ['value' => $s->value, 'label' => $s->label()],
                TrophyStyle::cases(),
            ),
            'trophyFinishes'   => array_map(
                static fn (TrophyFinish $f): array => ['value' => $f->value, 'label' => $f->label()],
                TrophyFinish::cases(),
            ),
            'trophyRibbonColours' => TrophyConfigFactory::ribbonColours(),
            'trophyDefaults'   => TrophyConfigFactory::defaults(),
        ]);
    }

    // ── Facilities Overview ───────────────────────────────────────────────

    #[Route('/admin/facilities/overview', name: 'admin_facilities_overview')]
    #[IsGranted('ROLE_ADMIN')]
    public function facilitiesOverview(): Response
    {
        $facilities = $this->facilityTemplateRepository->findAllOrderedByCategoryAndSort();

        $byCategory = [];
        foreach ($facilities as $f) {
            $byCategory[$f->getCategory()][] = $f;
        }
        ksort($byCategory);

        return $this->render('admin/facilities_content.html.twig', [
            // The page strip's crumb and title, using the LIVE sidebar group label.
            'bmcGroup' => 'Templates',
            'bmcTitle' => 'Facility templates',
            'facilities' => $facilities,
            'byCategory' => $byCategory,
        ]);
    }

    #[Route('/admin/npc-clubs/generate', name: 'admin_npc_clubs_generate', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function generateNpcClubs(Request $request): Response
    {
        $isAjax = $request->isXmlHttpRequest();

        if (!$this->isCsrfTokenValid('generate_npc_clubs', $request->request->get('_token'))) {
            if ($isAjax) {
                return $this->json(['success' => false, 'message' => 'Invalid CSRF token.'], 400);
            }
            $this->addFlash('danger', 'Invalid CSRF token.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_npc_clubs_content']));
        }

        $country        = strtoupper(trim($request->request->get('country', '')));
        $tier           = (int) $request->request->get('tier', 4);
        $count          = (int) $request->request->get('count', 8);
        $deleteExisting = (bool) $request->request->get('delete_existing', false);

        if ($country === '' || $tier < 1 || $tier > 8 || $count < 1) {
            if ($isAjax) {
                return $this->json(['success' => false, 'message' => 'Invalid parameters — country, tier (1–8) and count are required.'], 422);
            }
            $this->addFlash('danger', 'Invalid parameters — country, tier (1–8) and count are required.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_npc_clubs_content']));
        }

        $clubs  = $this->npcClubGenerationService->generateClubs($count, $tier, $country, $deleteExisting);
        $suffix = $deleteExisting ? ' (existing deleted first)' : '';
        $msg    = sprintf('Generated %d clubs for %s — Tier %d%s.', count($clubs), $country, $tier, $suffix);

        if ($isAjax) {
            return $this->json([
                'success'        => true,
                'message'        => $msg,
                'clubCount'      => $this->npcClubRepository->count([]),
                'clubPool'       => $this->clubPoolRows(),
            ]);
        }

        $this->addFlash('success', $msg);
        return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_npc_clubs_content']));
    }

    #[Route('/admin/leagues/generate', name: 'admin_leagues_generate', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function generateLeagues(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('generate_leagues', $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_npc_clubs_content']));
        }

        $country = strtoupper(trim($request->request->get('country', '')));
        if ($country === '') {
            $this->addFlash('danger', 'Country is required.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_npc_clubs_content']));
        }

        // Clamped rather than rejected: the form already bounds the input, and an out-of-range
        // value here means a hand-crafted request, not an operator who needs an error page.
        $tiers = (int) ($request->request->get('tiers') ?: LeagueService::MAX_TIERS);
        $tiers = max(1, min(LeagueService::MAX_TIERS, $tiers));

        $result = $this->leagueService->generateLeaguesForCountry($country, $tiers);

        // Record the DECLARED depth, which is what NPC quality is scaled against. Without
        // this a 3-tier country's bottom division would be generated as a comfortable
        // mid-table one.
        $profile = $this->countryProfileRepository->findByCode($country);
        if ($profile !== null) {
            $profile->setLeagueTierCount($tiers);
            $this->em->flush();
        }

        $msg = sprintf('%s now has a %d-tier structure: %d created', $country, $tiers, count($result['created']));
        if ($result['skipped'] > 0) {
            $msg .= sprintf(', %d already existed', $result['skipped']);
        }
        if ($result['removedTiers'] > 0) {
            // Said plainly, because this is the destructive half and the operator should
            // see what went with it rather than discover it later.
            $msg .= sprintf(
                ', %d surplus tier(s) removed along with %d pool club(s)',
                $result['removedTiers'],
                $result['removedClubs'],
            );
        }
        $this->addFlash('success', $msg . '.');

        return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_npc_clubs_content']));
    }

    // ── World Data Import / Export ────────────────────────────────────────

    #[Route('/admin/world/content', name: 'admin_world_content')]
    #[IsGranted('ROLE_ADMIN')]
    public function worldContent(): Response
    {
        return $this->render('admin/content_import_export.html.twig', [
            // SYSTEM, not the domain's own group, and the pin slug of the sidebar entry
            // these hang off. They have no menu item of their own — the only way in is the
            // "Details" link on System → Import / Export — so without bmc_page the layout
            // derives no slug at all and the pin silently does nothing. Pointing both at the
            // parent keeps the crumb and the highlighted sidebar row agreeing with each other.
            'bmcGroup' => 'System',
            'bmcTitle' => 'World import / export',
            'bmc_page' => 'import-export',
            'domain'   => [
                'key'   => 'world', 'title' => 'World data', 'icon' => 'earth',
                'export' => 'admin_world_export', 'import' => 'admin_world_import',
                'token' => 'world_import', 'file' => 'world_file',
                'blurb' => 'Leagues and NPC clubs as one JSON file. Import handles the country and tier mapping itself, so this is how the world structure moves between environments.',
                'carries' => [
                    'Leagues — country, tier, name, prize money, promotion spots',
                    'NPC clubs — name, colours, stadium, balance, playing style, formation',
                ],
                'importBlurb' => 'Existing leagues are matched on country and tier, clubs on name, country and tier. Anything in the file that does not exist yet is created.',
                'clear' => 'Clear all existing leagues and clubs before importing',
            ],
        ]);
    }

    #[Route('/admin/world/export', name: 'admin_world_export', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function worldExport(LeagueImportExportService $service): StreamedResponse
    {
        $data     = $service->export();
        $filename = 'wunderkind-world-' . date('Y-m-d') . '.json';
        $json     = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        $response = new StreamedResponse(function () use ($json) {
            echo $json;
        });

        $disposition = HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename);
        $response->headers->set('Content-Type', 'application/json');
        $response->headers->set('Content-Disposition', $disposition);

        return $response;
    }

    #[Route('/admin/world/import', name: 'admin_world_import', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function worldImport(Request $request, LeagueImportExportService $service): Response
    {
        if (!$this->isCsrfTokenValid('world_import', $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_world_content']));
        }

        $file = $request->files->get('world_file');
        if ($file === null || !$file->isValid()) {
            $this->addFlash('danger', 'No valid file uploaded.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_world_content']));
        }

        $raw = file_get_contents($file->getPathname());
        if ($raw === false) {
            $this->addFlash('danger', 'Could not read uploaded file.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_world_content']));
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $this->addFlash('danger', 'Invalid JSON — could not parse the uploaded file.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_world_content']));
        }

        $clearFirst = $request->request->has('clear_before_import');
        if ($clearFirst) {
            try {
                $service->clearAll();
                $this->addFlash('warning', 'Existing world data (leagues & clubs) cleared before import.');
            } catch (\Throwable $e) {
                $this->addFlash('danger', 'Failed to clear existing world data: ' . $e->getMessage());
                return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_world_content']));
            }
        }

        $result = $service->import($data);

        if (!empty($result['errors'])) {
            foreach ($result['errors'] as $error) {
                $this->addFlash('warning', $error);
            }
        }

        if ($result['applied']) {
            $this->addFlash('success', 'World data imported successfully.');
        }

        return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_world_content']));
    }

    // ── Worldpack Cache ───────────────────────────────────────────────────

    #[Route('/admin/worldpack-cache', name: 'admin_worldpack_cache')]
    #[IsGranted('ROLE_ADMIN')]
    public function worldpackCache(\App\Repository\CountryPeoplePackRepository $peoplePackRepository): Response
    {
        $summaries = $this->worldPackCacheRepository->findAllSummaries();

        // Every country in the database - the same list the Generate screen offers - independent
        // of the player-facing LIVE flag. Regenerating still refuses a country with no leagues.
        $enabledCountries = $this->countryProfileRepository->nameMap();
        $packVersion      = WorldInitializationService::WORLD_PACK_VERSION;

        $entries   = [];
        $byCountry = [];
        $bySet     = [];
        $staleBy   = [];
        $freshBy   = [];

        foreach ($summaries as $row) {
            $entries[] = $row;
            $byCountry[$row['country']][$row['tier']] = true;
            // Keyed by SET as well as country: a country holding two sets has two of every
            // tier, so a per-country tier count now reads 16-of-8 and cannot answer "is this
            // world complete". Completeness is a property of a set.
            $bySet[$row['setId']][$row['tier']] = true;

            // THE SAME COMPARISON THE CACHE MAKES. WorldPackCacheService treats any row
            // stamped with a different version as a miss, so "stale" here means exactly
            // "would be rebuilt on next read" rather than a separate admin opinion.
            if ($row['payloadVersion'] !== $packVersion) {
                $staleBy[$row['country']] = ($staleBy[$row['country']] ?? 0) + 1;
            } else {
                $freshBy[$row['country']] = ($freshBy[$row['country']] ?? 0) + 1;
            }
        }

        // Counted over ACTIVE countries only. A pack for a country generation can no longer
        // build is neither current nor actionable — warming it is not an option the page
        // offers — so folding it into the headline would overstate the work outstanding. It
        // is reported separately instead, because silently dropping rows from a total is how
        // a number stops adding up.
        $activeStale  = 0;
        $activeFresh  = 0;
        foreach (array_keys($enabledCountries) as $code) {
            $activeStale += $staleBy[$code] ?? 0;
            $activeFresh += $freshBy[$code] ?? 0;
        }

        $orphanPacks = count($entries) - $activeStale - $activeFresh;

        // ── Set stock, which is what an operator actually acts on now ────────────────────
        //
        // A pack is no longer a thing a country has; it is a thing a CLUB is given. So the
        // figure that matters is how many claimable sets each live country holds against its
        // target — a country at zero means the next player there pays for a live draw.
        //
        // Live countries come from the country profile's own LIVE flag, the operator's
        // "this is playable" axis, rather than from the generation-capable list the picker
        // above uses: a country generation COULD build but nobody can play is not a gap.
        $setSummaries  = $this->worldPackSetRepository->summariesByCountry($packVersion);
        $targetSets    = $this->worldPackSetTopUpService->targetSetCount();
        $liveCountries = $this->countryProfileRepository->liveCountryCodes();

        $belowTarget   = 0;
        $readySetTotal = 0;
        foreach ($liveCountries as $code) {
            $claimable      = $setSummaries[$code]['claimable'] ?? 0;
            $readySetTotal += $claimable;
            if ($claimable < $targetSets) {
                $belowTarget++;
            }
        }

        return $this->render('admin/worldpack_cache.html.twig', [
            // The page strip's crumb and title, using the LIVE sidebar group label.
            'bmcGroup'         => 'Config',
            'bmcTitle'         => 'Worldpack cache',
            'entries'          => $entries,
            'byCountry'        => $byCountry,
            'bySet'            => $bySet,
            'setSummaries'     => $setSummaries,
            'targetSets'       => $targetSets,
            'liveCountries'    => $liveCountries,
            'belowTarget'      => $belowTarget,
            'readySetTotal'    => $readySetTotal,
            'totalEntries'     => count($entries),
            'enabledCountries' => $enabledCountries,
            'countryLabels'    => Country::labelMap(),
            'packVersion'      => $packVersion,
            'staleByCountry'   => $staleBy,
            'freshByCountry'   => $freshBy,
            'activeStale'      => $activeStale,
            'activeFresh'      => $activeFresh,
            'orphanPacks'      => $orphanPacks,
            'peoplePackStock'  => $peoplePackRepository->stockByCountry(\App\Service\PeoplePack\PeoplePackService::PAYLOAD_VERSION),
            'peoplePackTarget' => $this->starterConfigRepository->getConfig()->getPeoplePackTarget(),
        ]);
    }

    // ── Developer Tools ───────────────────────────────────────────────────

    /**
     * Deletes every spoof club and its throwaway owning account (app:clubs:purge-spoof).
     *
     * This one posts to and redirects through EasyAdmin's entry
     * point (/admin?routeName=...). settings.html.twig extends @EasyAdmin/layout.html.twig,
     * and the `ea` Twig context is only populated for routes EasyAdmin itself created — see
     * src/Controller/Admin/CLAUDE.md. New buttons here should do the same.
     */
    #[Route('/admin/developer-tools/purge-spoof-clubs', name: 'admin_purge_spoof_clubs', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function purgeSpoofClubs(Request $request, KernelInterface $kernel): Response
    {
        $settingsUrl = $this->generateUrl('admin', ['routeName' => 'admin_settings']);

        if (!$this->isCsrfTokenValid('purge_spoof_clubs', $request->request->get('_csrf_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');

            return $this->redirect($settingsUrl);
        }

        $application = new Application($kernel);
        $application->setAutoExit(false);

        $input  = new ArrayInput(['command' => 'app:clubs:purge-spoof']);
        $output = new BufferedOutput();
        $application->run($input, $output);

        $this->addFlash('success', 'Spoof clubs purged.');
        $this->addFlash('info', nl2br(htmlspecialchars(trim($output->fetch()))));

        return $this->redirect($settingsUrl);
    }

    #[Route('/admin/developer-tools/nuclear-reset', name: 'admin_nuclear_reset', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function nuclearReset(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('nuclear_reset', $request->request->get('_csrf_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_settings']));
        }

        $conn = $this->em->getConnection();

        // Delete in FK-safe order. Settings tables (game_config, starter_config,
        // pool_config, game_event_template, player_archetype) and the admin table
        // are intentionally left untouched.
        $conn->executeStatement('DELETE FROM guardian');
        $conn->executeStatement('DELETE FROM match_result');
        $conn->executeStatement('DELETE FROM season_record');
        $conn->executeStatement('DELETE FROM season_snapshot');
        $conn->executeStatement('DELETE FROM transfer');
        $conn->executeStatement('DELETE FROM inbox_message');
        $conn->executeStatement('DELETE FROM sync_record');
        $conn->executeStatement('DELETE FROM leaderboard_entry');
        $conn->executeStatement('UPDATE player SET agent_id = NULL');
        $conn->executeStatement('DELETE FROM player');
        $conn->executeStatement('DELETE FROM staff');
        $conn->executeStatement('DELETE FROM scout');
        $conn->executeStatement('DELETE FROM agent');
        $conn->executeStatement('DELETE FROM investor');
        $conn->executeStatement('DELETE FROM sponsor');
        // facility table removed — facility_template is config, intentionally preserved
        $conn->executeStatement('DELETE FROM club');
        $conn->executeStatement('DELETE FROM refresh_tokens');
        $conn->executeStatement('DELETE FROM "user"');

        $this->addFlash('success', 'Nuclear reset complete — all player, club, sync, and leaderboard data has been wiped. Settings and admin accounts are untouched.');
        return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_settings']));
    }

    // ── Logs ──────────────────────────────────────────────────────────────

    #[Route('/admin/logs', name: 'admin_logs')]
    #[IsGranted('ROLE_ADMIN')]
    public function logs(Request $request, KernelInterface $kernel): Response
    {
        $logDir = $kernel->getProjectDir() . '/var/log';

        // Discover available log files
        $files = [];
        if (is_dir($logDir)) {
            foreach (glob($logDir . '/*.log') ?: [] as $path) {
                $files[] = basename($path, '.log');
            }
            sort($files);
        }

        $selectedFile = $request->query->get('file', $files[0] ?? 'dev');
        $lines        = max(50, min(2000, (int) ($request->query->get('lines', 500))));

        // Sanitise: only allow filenames that actually exist in the log dir
        if (!in_array($selectedFile, $files, true)) {
            $selectedFile = $files[0] ?? null;
        }

        $logLines = [];
        $error    = null;
        $fileSize = null;

        if ($selectedFile === null) {
            $error = 'No log files found. The application may not have written any logs yet.';
        } else {
            $logPath = $logDir . '/' . $selectedFile . '.log';
            if (!is_readable($logPath)) {
                $error = "Cannot read '{$selectedFile}.log' — check file permissions.";
            } else {
                $fileSize = filesize($logPath);
                $logLines = self::tailLines($logPath, $lines);
            }
        }

        return $this->render('admin/logs.html.twig', [
            'bmcGroup' => 'System',
            'bmcTitle' => 'Logs',
            'files'        => $files,
            'selectedFile' => $selectedFile,
            'lines'        => $lines,
            'logLines'     => $logLines,
            'fileSize'     => $fileSize,
            'error'        => $error,
        ]);
    }

    /**
     * The last $lines non-empty lines of a file, read backwards in chunks.
     *
     * This page used to call file() and slice the tail off the result, which
     * allocated the WHOLE file first: on a dev box whose var/log/dev.log had
     * grown to 4 GB that exhausted the memory limit and killed the PHP process
     * outright — taking the admin page, and the test suite, down with it.
     * Reading from the end keeps memory proportional to $lines, not file size.
     *
     * @return list<string>
     */
    private static function tailLines(string $path, int $lines): array
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return [];
        }

        $pos    = (int) (filesize($path) ?: 0);
        $buffer = '';
        $tail   = [];

        while ($pos > 0 && \count($tail) <= $lines) {
            $read = (int) min(8192, $pos);
            $pos -= $read;
            fseek($handle, $pos);
            $buffer = (string) fread($handle, $read) . $buffer;

            // The first element is a partial line until we have read further back.
            $parts  = explode("\n", $buffer);
            $buffer = (string) array_shift($parts);
            $tail   = array_merge($parts, $tail);
        }

        fclose($handle);

        if ($pos === 0 && $buffer !== '') {
            array_unshift($tail, $buffer);
        }

        $tail = array_values(array_filter(
            array_map(static fn (string $line): string => rtrim($line, "\r"), $tail),
            static fn (string $line): bool => $line !== '',
        ));

        return \count($tail) > $lines ? \array_slice($tail, -$lines) : $tail;
    }

    // ── Telemetry Config ──────────────────────────────────────────────────

    #[Route('/admin/telemetry-config', name: 'admin_telemetry_config')]
    #[IsGranted('ROLE_ADMIN')]
    public function telemetryConfig(\App\Service\LiveTelemetryService $liveTelemetryService): Response
    {
        return $this->render('admin/telemetry_config.html.twig', [
            // The page strip's crumb and title, using the LIVE sidebar group label.
            'bmcGroup' => 'Config',
            'bmcTitle' => 'Telemetry config',
            'snapshot' => $liveTelemetryService->getSnapshot(),
        ]);
    }

    #[Route('/admin/telemetry-config/rebuild', name: 'admin_telemetry_rebuild', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function rebuildTelemetrySnapshot(Request $request, \App\Service\LiveTelemetryService $liveTelemetryService): Response
    {
        if (!$this->isCsrfTokenValid('rebuild_telemetry', $request->request->get('_csrf_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');
            return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_telemetry_config']));
        }

        $liveTelemetryService->refresh();

        $this->addFlash('success', 'Telemetry snapshot rebuilt.');
        return $this->redirect($this->generateUrl('admin', ['routeName' => 'admin_telemetry_config']));
    }

    // ── Import / Export hub ──────────────────────────────────────────────

    /**
     * One page for all four import/export domains.
     *
     * The sidebar used to carry four separate entries, every one of them
     * labelled "Import / Export" with the same icon, sitting in four different
     * submenus — so finding a domain's file meant already knowing which group
     * it lived under. This is the index over them.
     *
     * Nothing moved behind the scenes: each card still posts to its own
     * existing route with its own CSRF token, and the per-domain pages are
     * still reachable (the cards link to them) for their longer notes on what
     * each import actually does.
     */
    #[Route('/admin/import-export', name: 'admin_import_export')]
    #[IsGranted('ROLE_ADMIN')]
    public function importExport(LanguageRepository $languageRepository): Response
    {
        return $this->render('admin/import_export.html.twig', [
            // The page strip's crumb and title, using the LIVE sidebar group label.
            'bmcGroup' => 'System',
            'bmcTitle' => 'Import / Export',
            // Only the translations card needs these, but the template reads
            // them unconditionally to keep its empty-state check simple.
            'languages' => $languageRepository->findEnabled(),
        ]);
    }

    // ── EasyAdmin configuration ───────────────────────────────────────────

    /**
     * Hand-bumped cache-buster for the two redesign assets. There is no asset
     * pipeline in this project (no importmap, no Encore), so public/ files are
     * served verbatim with no versioning of their own. Bump this on every edit
     * to public/bmc-admin.{css,js} or public/bmc-pages.{css,js}. Same approach
     * as templates/admin/dashboard.html.twig's dash_v.
     */
    private const BMC_ASSET_VERSION = '20261206c';

    public function configureAssets(): Assets
    {
        return Assets::new()
            // admin-theme.css still dresses the pages that have not been
            // redesigned yet; bmc-admin.css loads after it so it wins.
            ->addCssFile('admin-theme.css')
            ->addCssFile('bmc-admin.css?v=' . self::BMC_ASSET_VERSION)
            // The component layer for the redesigned NON-list pages. After
            // bmc-admin.css because it builds on its tokens (--wk-*, --text-*)
            // and extends its .bmc-btn / .bmc-badge / .bmc-seg / .bmc-input.
            // Harmless on pages that do not use it: everything it defines is a
            // bmc- class nothing else carries.
            ->addCssFile('bmc-pages.css?v=' . self::BMC_ASSET_VERSION)
            // All three are deferred, and that is load-bearing rather than an
            // optimisation. EasyAdmin emits configureAssets() scripts in <head>,
            // well before the shell markup exists, and bmc-admin.js is a plain
            // IIFE that wires everything up the moment it runs — icons,
            // accordion, pinned/recent, palette, clock, filter rail, row
            // selection. Without defer it runs against an empty document and
            // every one of those is silently a no-op. (The handoff's reference
            // page loads it at the end of <body>, which has the same effect.)
            //
            // defer also preserves execution order, so the dependency chain
            // below still holds.
            ->addJsFile(Asset::new('lucide.min.js')->defer())
            // window.composeKitSvg — draws club badges from their kit config.
            ->addJsFile(Asset::new('assets/kit-compositor.js')->defer())
            // window.composeSponsorLogoSvg — draws sponsor logos from their logo config.
            ->addJsFile(Asset::new('assets/sponsor-compositor.js')->defer())
            // Must run after the ones above: it calls lucide.createIcons() and
            // composeKitSvg() on the way in.
            ->addJsFile(Asset::new('bmc-admin.js?v=' . self::BMC_ASSET_VERSION)->defer())
            // window.BMC — toast, confirm (PixelDialog), runJobs, money, and the
            // data-bmc-* form behaviour the redesigned pages are built on. Last,
            // and deferred for the same reason as the rest: it binds on load.
            // It defines no global the shell already uses, and every binding is
            // opt-in by attribute, so pages carrying none are untouched.
            ->addJsFile(Asset::new('bmc-pages.js?v=' . self::BMC_ASSET_VERSION)->defer());
        // admin-ui.js is gone: it only gave EasyAdmin's sidebar-collapse handle
        // real button semantics, and the redesigned shell replaces that sidebar.
    }

    public function configureDashboard(): Dashboard
    {
        return Dashboard::new()
            // Plain text now. The logo is rendered by the shell's own
            // .bmc-brand markup in layout.html.twig rather than smuggled in
            // through the title, so this only has to serve <title> and the
            // responsive header.
            ->setTitle('Build My Club')
            ->setFaviconPath('logo-32.png')
            ->renderContentMaximized();
    }

    /**
     * The sidebar.
     *
     * Three zones (OPERATE / WORLD / SYSTEM) over nine groups, which the
     * redesigned menu template renders as an accordion with one group open at a
     * time. See assets/design_handoff_admin_overhaul/README.md §5.1 for the
     * grouping and what moved where.
     *
     * Icons are Lucide names, and they sit on group headings only — page links
     * are text. templates/bundles/EasyAdminBundle/menu.html.twig emits them as
     * <i data-lucide="..."> so EasyAdmin never gets to interpret them as Font
     * Awesome classes. Font Awesome still dresses action icons inside the CRUD
     * pages that have not been redesigned yet.
     *
     * A CrudController is NOT auto-discovered into this sidebar; it has to be
     * listed here or it has no way in.
     */
    public function configureMenuItems(): iterable
    {
        $queues = $this->adminQueueCounts->get();

        yield MenuItem::linkToDashboard('Dashboard', 'house');

        // ── OPERATE — the live game and the people in it ──────────────────
        yield MenuItem::section('Operate');

        yield MenuItem::subMenu('Accounts', 'users')->setSubItems([
            MenuItem::linkTo(UserCrudController::class, 'Users'),
            MenuItem::linkTo(ClubCrudController::class, 'Clubs'),
            MenuItem::linkTo(UserLedgerCrudController::class, 'User ledger'),
            MenuItem::linkTo(SyncRecordCrudController::class, 'Sync records'),
            MenuItem::linkTo(IllicitActivityCrudController::class, 'Illicit activity'),
            self::queue(MenuItem::linkTo(BetaRequestCrudController::class, 'Beta requests'), $queues['beta']),
            self::queue(MenuItem::linkTo(DeletionRequestCrudController::class, 'Deletion requests'), $queues['deletion']),
        ]);
        yield MenuItem::subMenu('Seasons & competitions', 'trophy')->setSubItems([
            MenuItem::linkTo(ActiveCompetitionCrudController::class, 'Active competitions'),
            MenuItem::linkTo(CompetitionRoundCrudController::class, 'Rounds'),
            MenuItem::linkTo(FriendlyChallengeCrudController::class, 'Challenges'),
            MenuItem::linkTo(LeaderboardEntryCrudController::class, 'Leaderboard entries'),
            MenuItem::linkTo(SeasonRecordCrudController::class, 'Season records'),
            MenuItem::linkTo(SeasonSnapshotCrudController::class, 'Season snapshots'),
            MenuItem::linkTo(CompetitionEntrantCrudController::class, 'Club snapshots'),
            MenuItem::linkTo(OwnerCardPackCrudController::class, 'Owner card packs'),
            MenuItem::linkTo(LeaderboardPeriodArchiveCrudController::class, 'Period archives'),
            MenuItem::linkTo(LeaderboardPeriodArchiveEntryCrudController::class, 'Awards'),
        ]);
        yield MenuItem::subMenu('Comms', 'megaphone')->setSubItems([
            MenuItem::linkTo(AdminMessageCrudController::class, 'Announcements'),
            MenuItem::linkTo(FeatureTipCrudController::class, 'Feature tips'),
            MenuItem::linkTo(GuideStepCrudController::class, 'Getting started'),
            MenuItem::linkTo(AudienceGroupCrudController::class, 'Audience groups'),
            MenuItem::linkToRoute('Notify by app version', null, 'admin_notify_by_version'),
            MenuItem::linkTo(NotificationLogCrudController::class, 'Notification logs'),
            MenuItem::linkToRoute('Social connections', null, 'admin_social_connections'),
        ]);

        // ── WORLD — the map, its inhabitants, and the content behind them ──
        yield MenuItem::section('World');

        yield MenuItem::subMenu('World', 'globe')->setSubItems([
            MenuItem::linkTo(LeagueCrudController::class, 'Leagues'),
            MenuItem::linkToRoute('League overview', null, 'admin_leagues_overview'),
            MenuItem::linkToRoute('Economy', null, 'admin_economy'),
            MenuItem::linkTo(NpcClubCrudController::class, 'NPC clubs'),
            MenuItem::linkTo(TacticalAdvantageCrudController::class, 'Tactical matrix'),
            MenuItem::linkToRoute('Generate', null, 'admin_npc_clubs_content'),
        ]);
        // Not in the design handoff's grouping, which predates this work: the
        // land-plot economy and its AI enrichment. Four live pages, so they get
        // their own group rather than being buried at the bottom of World.
        yield MenuItem::subMenu('Locations & land', 'map-pin')->setSubItems([
            // The dashboard first: it answers "where is each country up to", which is what an
            // operator opens this group for. The town table is still here, one item down, and
            // is what the dashboard links to for finding a specific row.
            MenuItem::linkToRoute('Dashboard', null, 'admin_locations_dashboard'),
            MenuItem::linkTo(LocationCrudController::class, 'Towns'),
            MenuItem::linkTo(LandPlotCrudController::class, 'Land plots'),
            MenuItem::linkTo(CountryProfileCrudController::class, 'Countries'),
            MenuItem::linkTo(CurrencyCrudController::class, 'Currencies'),
            MenuItem::linkToRoute('Enrichment', null, 'admin_location_enrichment'),
            MenuItem::linkToRoute('Configuration', null, 'admin_location_config'),
        ]);
        yield MenuItem::subMenu('People & market', 'person-standing')->setSubItems([
            MenuItem::linkTo(PlayerCrudController::class, 'Players'),
            MenuItem::linkTo(StaffCrudController::class, 'Staff'),
            MenuItem::linkTo(ScoutCrudController::class, 'Scouts'),
            MenuItem::linkTo(AgentCrudController::class, 'Agents'),
            MenuItem::linkTo(GuardianCrudController::class, 'Guardians'),
            MenuItem::linkTo(InvestorCrudController::class, 'Investors'),
            MenuItem::linkTo(PersonalAssistantCrudController::class, 'Personal assistants'),
            MenuItem::linkTo(SponsorCrudController::class, 'Sponsors'),
        ]);
        yield MenuItem::subMenu('Templates', 'scroll')->setSubItems([
            MenuItem::linkTo(CompetitionTemplateCrudController::class, 'Competition templates'),
            MenuItem::linkTo(RewardTemplateCrudController::class, 'Reward templates'),
            MenuItem::linkTo(TournamentCardDefinitionCrudController::class, 'Tournament cards'),
            MenuItem::linkTo(CardPackBandCrudController::class, 'Card packs'),
            MenuItem::linkTo(PackRewardCrudController::class, 'Pack rewards'),
            MenuItem::linkTo(LeaderboardAwardDefinitionCrudController::class, 'Award definitions'),
            MenuItem::linkTo(GameEventTemplateCrudController::class, 'Event templates'),
            MenuItem::linkToRoute('Facility templates', null, 'admin_facilities_overview'),
            MenuItem::linkTo(PlayerArchetypeCrudController::class, 'Player archetypes'),
            MenuItem::linkTo(ExcursionCrudController::class, 'Excursions'),
            MenuItem::linkTo(SocialPostTemplateCrudController::class, 'Post templates'),
        ]);
        yield MenuItem::subMenu('Translations', 'languages')->setSubItems([
            MenuItem::linkTo(LanguageCrudController::class, 'Languages'),
            MenuItem::linkTo(TranslationKeyCrudController::class, 'Translation keys'),
            MenuItem::linkTo(TranslationCrudController::class, 'Translations'),
        ]);

        // ── SYSTEM — the knobs and the plumbing ───────────────────────────
        yield MenuItem::section('System');

        yield MenuItem::subMenu('Config', 'sliders-horizontal')->setSubItems([
            MenuItem::linkToRoute('Starter config', null, 'admin_starter_config'),
            MenuItem::linkToRoute('Starter pack check', null, 'admin_starter_pack_check'),
            MenuItem::linkToRoute('Game config', null, 'admin_game_config'),
            // Also absent from the handoff's grouping; it is a config screen.
            MenuItem::linkTo(SetupQuizQuestionCrudController::class, 'Setup quiz'),
            MenuItem::linkToRoute('Player pool', null, 'admin_player_pool_config'),
            MenuItem::linkToRoute('Staff pool', null, 'admin_staff_pool_config'),
            MenuItem::linkToRoute('Investor pool', null, 'admin_investor_pool_config'),
            MenuItem::linkToRoute('Worldpack cache', null, 'admin_worldpack_cache'),
            MenuItem::linkToRoute('Telemetry config', null, 'admin_telemetry_config'),
            MenuItem::linkToRoute('App links', null, 'admin_app_links'),
        ]);
        yield MenuItem::subMenu('System', 'settings')->setSubItems([
            MenuItem::linkTo(AdminCrudController::class, 'Admins'),
            MenuItem::linkToRoute('Settings & tools', null, 'admin_settings'),
            MenuItem::linkToRoute('Logs', null, 'admin_logs'),
            MenuItem::linkToRoute('Debug tools', null, 'admin_notification_debug'),
            // One page now, replacing four menu entries that were all called
            // "Import / Export" in four different groups.
            MenuItem::linkToRoute('Import / Export', null, 'admin_import_export'),
        ]);
    }

    /**
     * Badge a queue page with how many rows are waiting, or leave it bare.
     *
     * A badge showing 0 is worse than no badge: it draws the eye to a page with
     * nothing to do on it.
     */
    private static function queue(ControllerMenuItem $item, int $count): ControllerMenuItem
    {
        // ControllerMenuItem, not MenuItem: MenuItem is the static factory, and
        // linkTo() hands back a ControllerMenuItem. setBadge() comes from
        // MenuItemTrait rather than MenuItemInterface, so the concrete type is
        // what has to be named here.
        return $count > 0 ? $item->setBadge($count, 'warning') : $item;
    }

}
