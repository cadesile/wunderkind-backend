<?php

namespace App\Controller\Api;

use App\Entity\GameConfig;
use App\Enum\TranslatableEntityType;
use App\Repository\FacilityTemplateRepository;
use App\Repository\GameConfigRepository;
use App\Repository\LanguageRepository;
use App\Repository\StarterConfigRepository;
use App\Service\DebugLoggingResolver;
use App\Service\FacilityImageResolver;
use App\Service\NarrativeTranslationService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api')]
class GameConfigController extends AbstractController
{
    public function __construct(
        private readonly GameConfigRepository      $gameConfigRepository,
        private readonly FacilityTemplateRepository $facilityTemplateRepository,
        private readonly FacilityImageResolver       $facilityImageResolver,
        private readonly StarterConfigRepository     $starterConfigRepository,
        private readonly LanguageRepository          $languageRepository,
        private readonly NarrativeTranslationService $translationService,
        private readonly \App\Service\Economy\EconomyConfigPublisher $economyConfigPublisher,
        private readonly \App\Repository\PersonalAssistantRepository $personalAssistantRepository,
        private readonly \App\Repository\FeatureTipRepository $featureTipRepository,
        private readonly \App\Repository\GuideStepRepository $guideStepRepository,
        private readonly \App\Repository\CurrencyRepository $currencyRepository,
        private readonly \App\Repository\Location\CountryProfileRepository $countryProfileRepository,
        private readonly \App\Service\Appearance\AppearanceProfileProvider $appearanceProfiles,
    ) {}

    /**
     * Optional `?lang=` localizes each facility template's label/description in place,
     * falling back to English for anything untranslated. An unknown/disabled code silently
     * falls back to the default language rather than erroring — this is core gameplay data.
     *
     * PUBLIC_ACCESS, but one key is now account-dependent: `debugLoggingEnabled` (see
     * DebugLoggingResolver, which both this and GET /api/club/status go through).
     *
     * This endpoint being public is why the per-user half of that flag only applies when the
     * client actually sends its Bearer token here: the api firewall is stateless JWT and
     * Lexik's authenticator only engages when a token is present, so an anonymous cold boot
     * gets the global value alone. GET /api/club/status carries the same key for exactly that
     * reason — it is authenticated, so the per-user override always applies there. The response is therefore marked `Cache-Control:
     * private` — nothing caches this endpoint today (no ETag here, no proxy_cache in
     * docker/nginx.conf), and that header is what keeps it that way if a CDN ever lands in
     * front of the API. Every other key is global and identical for all callers.
     */
    #[Route('/game-config', name: 'api_game_config', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $config   = $this->gameConfigRepository->getConfig(flush: true);
        $language = $this->languageRepository->findByCode((string) $request->query->get('lang', ''));
        $map      = $this->translationService->buildLocalizationMap(TranslatableEntityType::FACILITY_TEMPLATE, $language);

        $response = $this->json([
            // Engine tuning the app used to hold only in its own DEFAULT_GAME_CONFIG (2026-11-25).
            // Every key resolves to the app's own default unless an admin has changed it, so
            // this is byte-for-byte what the app already ran on. Spread FIRST so no named key
            // below can be shadowed by it. See App\Service\ClientTuningCatalogue.
            ...$config->getResolvedClientTuning(),

            // Columns the admin already edits but this endpoint never served (2026-11-25), so
            // the app ran on its own copies. Sync carries the first two; the match engine reads
            // the last two server-side.
            'managerDividendPercent'      => $config->getManagerDividendPercent(),
            'transferBudgetPercent'       => $config->getTransferBudgetPercent(),
            'losingTeamCardMultiplierMax' => $config->getLosingTeamCardMultiplierMax(),
            'losingTeamCardGoalDiffCap'   => $config->getLosingTeamCardGoalDiffCap(),

            'cliqueRelationshipThreshold'      => $config->getCliqueRelationshipThreshold(),
            'cliqueSquadCapPercent'             => $config->getCliqueSquadCapPercent(),
            'cliqueMinTenureWeeks'              => $config->getCliqueMinTenureWeeks(),

            'bondMin'                           => $config->getBondMin(),
            'bondMax'                           => $config->getBondMax(),
            'bondNegativeDriftPerWeek'          => $config->getBondNegativeDriftPerWeek(),
            'bondPositiveDecayPerWeek'          => $config->getBondPositiveDecayPerWeek(),
            'bondDecayFloor'                    => $config->getBondDecayFloor(),
            'bondNeglectWeeks'                  => $config->getBondNeglectWeeks(),
            'bondNegativeRelationsThreshold'    => $config->getBondNegativeRelationsThreshold(),
            'bondMoraleDecayChance'             => $config->getBondMoraleDecayChance(),
            'bondMoraleDecayPenalty'            => $config->getBondMoraleDecayPenalty(),
            'bondOrganicGrowthBaseChance'       => $config->getBondOrganicGrowthBaseChance(),
            'bondOrganicGrowthLoyaltyDivisor'   => $config->getBondOrganicGrowthLoyaltyDivisor(),
            'bondOrganicGrowthAbilityDivisor'   => $config->getBondOrganicGrowthAbilityDivisor(),
            'bondOrganicGrowthDelta'            => $config->getBondOrganicGrowthDelta(),
            'bondManagerAmpDelta'               => $config->getBondManagerAmpDelta(),
            'bondIncidentNegativeDelta'         => $config->getBondIncidentNegativeDelta(),
            'bondIncidentPositiveDelta'         => $config->getBondIncidentPositiveDelta(),
            'coachManagerTrustThreshold'        => $config->getCoachManagerTrustThreshold(),
            'coachManagerTrustDecayChance'      => $config->getCoachManagerTrustDecayChance(),
            'coachManagerTrustMoralePenalty'    => $config->getCoachManagerTrustMoralePenalty(),
            'baseXP'                            => $config->getBaseXP(),
            'baseInjuryProbability'             => $config->getBaseInjuryProbability(),
            'regressionUpperThreshold'          => $config->getRegressionUpperThreshold(),
            'regressionLowerThreshold'          => $config->getRegressionLowerThreshold(),
            'reputationDeltaBase'               => $config->getReputationDeltaBase(),
            'reputationDeltaFacilityMultiplier' => $config->getReputationDeltaFacilityMultiplier(),
            'injuryMinorWeight'                 => $config->getInjuryMinorWeight(),
            'injuryModerateWeight'              => $config->getInjuryModerateWeight(),
            'injurySeriousWeight'               => $config->getInjurySeriousWeight(),

            // Development / Potential ceiling
            'potentialOvershootMax' => $config->getPotentialOvershootMax(),
            'potentialDecayRate'    => $config->getPotentialDecayRate(),

            // Coach Development Influence
            'coachDevelopmentMaxMultiplier'  => $config->getCoachDevelopmentMaxMultiplier(),
            'coachDevelopmentMinSpecialism'  => $config->getCoachDevelopmentMinSpecialism(),
            'coachDevelopmentStackingFactor' => $config->getCoachDevelopmentStackingFactor(),
            'coachMoraleInfluence'           => $config->getCoachMoraleInfluence(),

            // Facility Staff Morale
            'facilityMoraleFmBase'          => $config->getFacilityMoraleFmBase(),
            'facilityMoraleFmPerLevel'      => $config->getFacilityMoraleFmPerLevel(),
            'facilityMoraleNewBuildBonus'   => $config->getFacilityMoraleNewBuildBonus(),
            'facilityMoraleStaffShare'      => $config->getFacilityMoraleStaffShare(),
            'facilityMoraleStartMultiplier' => $config->getFacilityMoraleStartMultiplier(),
            'staffMoraleBandFactorMid'      => $config->getStaffMoraleBandFactorMid(),
            'staffMoraleBandFactorHigh'     => $config->getStaffMoraleBandFactorHigh(),

            // Physical Degradation & Form
            'attributeHardCap'                       => $config->getAttributeHardCap(),
            'physicalDegradationAgeThreshold'        => $config->getPhysicalDegradationAgeThreshold(),
            'physicalDegradationRateMild'            => $config->getPhysicalDegradationRateMild(),
            'physicalDegradationRateModerate'        => $config->getPhysicalDegradationRateModerate(),
            'physicalDegradationRateSevere'          => $config->getPhysicalDegradationRateSevere(),
            'physicalDegradationPersonalityScale'    => $config->getPhysicalDegradationPersonalityScale(),
            'formDevelopmentMatchCount'              => $config->getFormDevelopmentMatchCount(),
            'formDevelopmentThreshold'               => $config->getFormDevelopmentThreshold(),
            'formDevelopmentMultiplierMid'           => $config->getFormDevelopmentMultiplierMid(),
            'formDevelopmentMultiplierLow'           => $config->getFormDevelopmentMultiplierLow(),
            'formDevelopmentThresholdLow'            => $config->getFormDevelopmentThresholdLow(),

            // Scouting
            'scoutMoraleThreshold'              => $config->getScoutMoraleThreshold(),
            'scoutRevealWeeks'                  => $config->getScoutRevealWeeks(),
            'scoutAbilityErrorRange'            => $config->getScoutAbilityErrorRange(),
            'scoutMaxAssignments'               => $config->getScoutMaxAssignments(),
            'scoutReportValidWeeks'             => $config->getScoutReportValidWeeks(),
            'scoutReportDecayRatePerWeek'       => $config->getScoutReportDecayRatePerWeek(),
            'npcScoutRejectionCooldownWeeks'    => $config->getNpcScoutRejectionCooldownWeeks(),
            'missionGemRollThresholds'          => $config->getMissionGemRollThresholds(),
            'playerFeeMultiplier'               => $config->getPlayerFeeMultiplier(),
            'playerWageMultiplier'              => $config->getPlayerWageMultiplier(),
            'freeTransfersPerSeason'            => $config->getFreeTransfersPerSeason(),
            'playerTransferOutOfReachTierGap'   => $config->getPlayerTransferOutOfReachTierGap(),
            'playerTransferWagePremiumPerTier'  => $config->getPlayerTransferWagePremiumPerTier(),
            'playerContractMaxYears'            => $config->getPlayerContractMaxYears(),
            'playerContractRenewalCooldownWeeks' => $config->getPlayerContractRenewalCooldownWeeks(),
            'defaultMoraleMin'                  => $config->getDefaultMoraleMin(),
            'defaultMoraleMax'                  => $config->getDefaultMoraleMax(),

            // Incidents
            'incidentLowProfessionalismThreshold'        => $config->getIncidentLowProfessionalismThreshold(),
            'incidentLowProfessionalismChance'           => $config->getIncidentLowProfessionalismChance(),
            'incidentHighDeterminationThreshold'         => $config->getIncidentHighDeterminationThreshold(),
            'incidentHighDeterminationChance'            => $config->getIncidentHighDeterminationChance(),
            'incidentAltercationBaseChance'              => $config->getIncidentAltercationBaseChance(),
            'incidentAltercationSeriousBase'             => $config->getIncidentAltercationSeriousBase(),
            'incidentAltercationSeriousTemperamentScale' => $config->getIncidentAltercationSeriousTemperamentScale(),

            // Guardian complaints
            'guardianConvinceMoraleBoost'                  => $config->getGuardianConvinceMoraleBoost(),
            'guardianConvinceGuardianLoyaltyBoost'         => $config->getGuardianConvinceGuardianLoyaltyBoost(),
            'guardianConvinceGuardianDemandIncrease'       => $config->getGuardianConvinceGuardianDemandIncrease(),
            'guardianIgnoreMoralePenalty'                  => $config->getGuardianIgnoreMoralePenalty(),
            'guardianIgnoreLoyaltyTraitPenalty'            => $config->getGuardianIgnoreLoyaltyTraitPenalty(),
            'guardianIgnoreGuardianLoyaltyPenalty'         => $config->getGuardianIgnoreGuardianLoyaltyPenalty(),
            'guardianIgnoreGuardianDemandIncrease'         => $config->getGuardianIgnoreGuardianDemandIncrease(),
            'guardianIgnoreSiblingMoralePenalty'           => $config->getGuardianIgnoreSiblingMoralePenalty(),
            'guardianIgnoreSiblingLoyaltyTraitPenalty'     => $config->getGuardianIgnoreSiblingLoyaltyTraitPenalty(),

            // Facility income
            'nonMatchFacilityIncomePercent' => $config->getNonMatchFacilityIncomePercent(),

            // Facility Construction
            'constructionTimeMultiplier'           => $config->getConstructionTimeMultiplier(),
            'facilityConstructionFailureChance'    => $config->getFacilityConstructionFailureChance(),
            'facilityConstructionFailureCostMin'   => $config->getFacilityConstructionFailureCostMin(),
            'facilityConstructionFailureCostMax'   => $config->getFacilityConstructionFailureCostMax(),
            'facilityConstructionFailureTimeMin'   => $config->getFacilityConstructionFailureTimeMin(),
            'facilityConstructionFailureTimeMax'   => $config->getFacilityConstructionFailureTimeMax(),

            // Playing style influence
            'playingStyleInfluence' => $config->getPlayingStyleInfluence(),

            // Player retirement
            'retirementMinAge'   => $config->getRetirementMinAge(),
            'retirementMaxAge'   => $config->getRetirementMaxAge(),
            'retirementChance'   => $config->getRetirementChance(),

            // Attendance ranges (% of stadium capacity per reputation tier)
            'attendanceLocalMin'    => $config->getAttendanceLocalMin(),
            'attendanceLocalMax'    => $config->getAttendanceLocalMax(),
            'attendanceRegionalMin' => $config->getAttendanceRegionalMin(),
            'attendanceRegionalMax' => $config->getAttendanceRegionalMax(),
            'attendanceNationalMin' => $config->getAttendanceNationalMin(),
            'attendanceNationalMax' => $config->getAttendanceNationalMax(),
            'attendanceEliteMin'    => $config->getAttendanceEliteMin(),
            'attendanceEliteMax'    => $config->getAttendanceEliteMax(),

            // Squad configuration
            'squadSizeMin' => $config->getSquadSizeMin(),
            'squadSizeMax' => $config->getSquadSizeMax(),

            // Morale / Motivation — keys match the client's GameConfig exactly.
            'moraleNormalLevel'                          => $config->getMoraleNormalLevel(),
            'moraleDriftAboveNormalPerWeek'              => $config->getMoraleDriftAboveNormalPerWeek(),
            'moraleDriftBelowNormalPerWeek'              => $config->getMoraleDriftBelowNormalPerWeek(),
            'motivationReversionPerWeek'                 => $config->getMotivationReversionPerWeek(),
            'motivationGameTimeBonus'                    => $config->getMotivationGameTimeBonus(),
            'motivationGameTimeBonusFullShare'           => $config->getMotivationGameTimeBonusFullShare(),
            'motivationTeamFormMatches'                  => $config->getMotivationTeamFormMatches(),
            'motivationTeamFormMaxBonus'                 => $config->getMotivationTeamFormMaxBonus(),
            'motivationTeamFormMaxPenalty'               => $config->getMotivationTeamFormMaxPenalty(),
            'motivationTeamFormNeutralPpg'               => $config->getMotivationTeamFormNeutralPpg(),
            'motivationShareStartsAcrossSquad'           => $config->isMotivationShareStartsAcrossSquad(),
            'motivationGameTimePenaltyWeightByRole'      => $config->getMotivationGameTimePenaltyWeightByRole(),
            'playerPromiseGrantMotivationMin'            => $config->getPlayerPromiseGrantMotivationMin(),
            'playerPromiseGrantMotivationMax'            => $config->getPlayerPromiseGrantMotivationMax(),
            'gametimePromiseBrokenMotivationDelta'       => $config->getGametimePromiseBrokenMotivationDelta(),
            'playerContractPromiseBrokenMotivationDelta' => $config->getPlayerContractPromiseBrokenMotivationDelta(),

            // Morale / Motivation: effects, promises, staff
            'moraleDevelopmentThresholdFull'         => $config->getMoraleDevelopmentThresholdFull(),
            'moraleDevelopmentThresholdMid'          => $config->getMoraleDevelopmentThresholdMid(),
            'moraleDevelopmentMultiplierMid'         => $config->getMoraleDevelopmentMultiplierMid(),
            'moraleDevelopmentMultiplierLow'         => $config->getMoraleDevelopmentMultiplierLow(),
            'motivationHighThreshold'                => $config->getMotivationHighThreshold(),
            'motivationMidThreshold'                 => $config->getMotivationMidThreshold(),
            'motivationHighMultiplier'               => $config->getMotivationHighMultiplier(),
            'motivationMidMultiplier'                => $config->getMotivationMidMultiplier(),
            'motivationLowMultiplier'                => $config->getMotivationLowMultiplier(),
            'motivationPerformanceHighMultiplier'    => $config->getMotivationPerformanceHighMultiplier(),
            'motivationPerformanceLowMultiplier'     => $config->getMotivationPerformanceLowMultiplier(),
            'motivationPerformanceVeryLowMultiplier' => $config->getMotivationPerformanceVeryLowMultiplier(),
            'gametimePromiseKeptMotivationDelta'     => $config->getGametimePromiseKeptMotivationDelta(),
            'gametimePromiseKeptMoraleDelta'         => $config->getGametimePromiseKeptMoraleDelta(),
            'gametimePromiseBrokenMoraleDelta'       => $config->getGametimePromiseBrokenMoraleDelta(),
            'contractBreachMotivationDelta'          => $config->getContractBreachMotivationDelta(),
            'cliqueMotivationBleedShare'             => $config->getCliqueMotivationBleedShare(),
            'staffResultMoraleWinLow'                => $config->getStaffResultMoraleWinLow(),
            'staffResultMoraleWinMid'                => $config->getStaffResultMoraleWinMid(),
            'staffResultMoraleWinHigh'               => $config->getStaffResultMoraleWinHigh(),
            'staffResultMoraleDrawLow'               => $config->getStaffResultMoraleDrawLow(),
            'staffResultMoraleDrawMid'               => $config->getStaffResultMoraleDrawMid(),
            'staffResultMoraleDrawHigh'              => $config->getStaffResultMoraleDrawHigh(),
            'staffResultMoraleLowBandMax'            => $config->getStaffResultMoraleLowBandMax(),
            'staffResultMoraleMidBandMax'            => $config->getStaffResultMoraleMidBandMax(),
            'managerMotivationBaseline'              => $config->getManagerMotivationBaseline(),
            'managerMotivationWeeklyDrift'           => $config->getManagerMotivationWeeklyDrift(),

            // Squad Roles
            'squadRoleAppearanceExpectations' => $config->getSquadRoleAppearanceExpectations(),
            'squadRoleMoraleDecayPerWeek'     => $config->getSquadRoleMoraleDecayPerWeek(),
            'squadRoleMoraleBoostPerWeek'     => $config->getSquadRoleMoraleBoostPerWeek(),
            'squadRoleAutoAssignThresholds'   => $config->getSquadRoleAutoAssignThresholds(),

            // League player ability ranges per country/tier.
            //
            // SERVED FROM starter_config.league_ability_ranges, the table that actually prices
            // and generates players — NOT from the game_config column of nearly the same name,
            // which had no server-side consumer and disagreed with it at every England tier.
            // Same key, same shape, corrected source. See EconomyConfigPublisher for the two
            // things this changes for a consumer (more countries; Scotland has four tiers).
            'leaguePlayerAbilityRanges' => $this->economyConfigPublisher->leaguePlayerAbilityRanges(),

            // Inbox / Notification frequencies
            'facilityMaintenanceFrequencyWeeks' => $config->getFacilityMaintenanceFrequencyWeeks(),
            'systemNotificationFrequencyWeeks'  => $config->getSystemNotificationFrequencyWeeks(),

            // Developer / Debug — global switch OR the requesting account's own override
            'debugLoggingEnabled'               => DebugLoggingResolver::resolve($config, $this->getUser()),

            // App links (also exposed publicly via GET /api/app-links)
            'facebookPageUrl' => $config->getFacebookPageUrl(),
            'xProfileUrl'     => $config->getXProfileUrl(),

            // Wage multiplier tiers
            'wageMultiplierTiers'    => $config->getWageMultiplierTiers(),
            'contractValueRandMin'   => $config->getContractValueRandMin(),
            'contractValueRandMax'   => $config->getContractValueRandMax(),

            // Capacity calculation
            'capacityCalculation' => $config->getCapacityCalculation(),
            'seasonTicketHolderPercent' => $config->getSeasonTicketHolderPercent(),

            // Cards & Discipline
            'yellowCardBaseChance'            => $config->getYellowCardBaseChance(),
            'redCardBaseChance'               => $config->getRedCardBaseChance(),
            'yellowCardAccumulationThreshold' => $config->getYellowCardAccumulationThreshold(),
            'redCardSuspensionMatches'        => $config->getRedCardSuspensionMatches(),
            'temperamentCardScale'            => $config->getTemperamentCardScale(),

            // Manager sacking
            'managerSackingWinRatioTrigger'           => $config->getManagerSackingWinRatioTrigger(),
            'managerSackingWinRatioRecovery'          => $config->getManagerSackingWinRatioRecovery(),
            'managerSackingMinGames'                  => $config->getManagerSackingMinGames(),
            'managerSackingAttendancePenaltyPerWeek'  => $config->getManagerSackingAttendancePenaltyPerWeek(),

            // Financial Penalties
            'bankruptcyDeductionTiers'    => $config->getBankruptcyDeductionTiers(),
            'bankruptcyDeductionsEnabled' => $config->isBankruptcyDeductionsEnabled(),

            // Game over / liquidation
            'gameOverFanMoraleThreshold'    => $config->getGameOverFanMoraleThreshold(),
            'liquidatedClubDeleteAfterDays' => $config->getLiquidatedClubDeleteAfterDays(),
            'plotDormancyReclaimDays'       => $config->getPlotDormancyReclaimDays(),

            // Competition history — points per league-win by tier
            'leagueWinPoints' => $config->getLeagueWinPoints(),

            // Pyramid News
            'pyramidNewsFrequencyWeeks' => $config->getPyramidNewsFrequencyWeeks(),
            'pyramidNewsConfig'         => $config->getPyramidNewsConfig(),

            // Player Development Schedule
            'developmentTickFrequencyWeeks' => $config->getDevelopmentTickFrequencyWeeks(),

            // Feature Cooldowns (weeks)
            'addressSquadCooldownWeeks'      => $config->getAddressSquadCooldownWeeks(),
            'fanEventCooldownWeeks'          => $config->getFanEventCooldownWeeks(),
            'sponsorOfferCooldownWeeks'      => $config->getSponsorOfferCooldownWeeks(),
            'investorOfferCooldownWeeks'     => $config->getInvestorOfferCooldownWeeks(),
            'scoutReportCooldownWeeks'       => $config->getScoutReportCooldownWeeks(),
            'youthIntakeCooldownWeeks'       => $config->getYouthIntakeCooldownWeeks(),
            'playerInteractionCooldownWeeks' => $config->getPlayerInteractionCooldownWeeks(),
            'staffMeetingCooldownWeeks'      => $config->getStaffMeetingCooldownWeeks(),

            // League finances
            'youthScholarshipWagePence'     => $config->getYouthScholarshipWagePence(),
            'smallSponsorMin'               => $config->getSmallSponsorMin(),
            'smallSponsorMax'               => $config->getSmallSponsorMax(),
            'mediumSponsorMin'              => $config->getMediumSponsorMin(),
            'mediumSponsorMax'              => $config->getMediumSponsorMax(),
            'largeSponsorMin'               => $config->getLargeSponsorMin(),
            'largeSponsorMax'               => $config->getLargeSponsorMax(),
            'leaguePositionDecreasePercent' => $config->getLeaguePositionDecreasePercent(),

            // Staff limits per club
            'maxCoachesPerClub'             => $config->getMaxCoachesPerClub(),
            'maxManagersPerClub'            => $config->getMaxManagersPerClub(),
            'maxDirectorsOfFootballPerClub' => $config->getMaxDirectorsOfFootballPerClub(),
            'maxFacilityManagersPerClub'    => $config->getMaxFacilityManagersPerClub(),
            'maxChairmensPerClub'           => $config->getMaxChairmensPerClub(),
            'maxScoutsPerClub'              => $config->getMaxScoutsPerClub(),
            'signOnFeePercentMin'           => $config->getSignOnFeePercentMin(),
            'signOnFeePercentMax'           => $config->getSignOnFeePercentMax(),

            // Sponsor & investor slot limits (by reputation tier)
            'maxSponsorsByTier'  => $config->getMaxSponsorsByTier(),
            'maxInvestorsByTier' => $config->getMaxInvestorsByTier(),

            // Sponsor & investor offer probabilities (by reputation tier)
            'sponsorProbabilityLocal'    => $config->getSponsorProbabilityLocal(),
            'sponsorProbabilityRegional' => $config->getSponsorProbabilityRegional(),
            'sponsorProbabilityNational' => $config->getSponsorProbabilityNational(),
            'sponsorProbabilityElite'    => $config->getSponsorProbabilityElite(),
            'investorProbabilityLocal'   => $config->getInvestorProbabilityLocal(),
            'investorProbabilityRegional'=> $config->getInvestorProbabilityRegional(),
            'investorProbabilityNational'=> $config->getInvestorProbabilityNational(),
            'investorProbabilityElite'   => $config->getInvestorProbabilityElite(),

            'staffRoles' => array_column(\App\Enum\StaffRole::cases(), 'value'),

            // THE formation list (Courtney, 2026-12-08): every formation and the XI it fields,
            // from App\Enum\Formation. The app keeps no list of its own.
            'formations'       => \App\Enum\Formation::catalogue(),
            'defaultFormation' => \App\Enum\Formation::DEFAULT->value,

            // NPC Squad Config — per-tier squad composition and recruitment balance.
            // Sourced from StarterConfig (the live config that actually drives NPC
            // world-pack generation), not GameConfig.
            'npcSquadConfig' => $this->starterConfigRepository->getConfig()->getNpcSquadConfig(),

            // ── Economy (2026-11-12) ──────────────────────────────────────────────────────
            //
            // The SAME six keys the sync `gameConfig` block carries, from the same builder, so
            // a client can read either surface and get the same contract.
            //
            // `?country=` IS OPTIONAL AND ABSENT MEANS PARITY. This endpoint is PUBLIC_ACCESS,
            // so unlike sync there is no club to resolve a country from — the resolved per-tier
            // table has to be asked for. Omitting it resolves at parity and reports
            // `country: null`, which is byte-identical to what a single-country world would
            // publish and is what every shipped build gets, since none of them sends the param.
            // Same optional-new-field rule as `locationId` on POST /api/club/initialize.
            ...$this->economyConfigPublisher->clientBlock(
                $config,
                $request->query->get('country'),
            ),

            // Facility templates — defines per-level gameplay effects for each facility type.
            // Client applies these during the weekly tick on top of the GameConfig baselines above.
            'facilityTemplates' => array_map(
                fn($ft) => [
                    ...$ft->toArray(),
                    'label'       => $this->translationService->localize($ft->getSlug(), 'label', $ft->getLabel(), $map),
                    'description' => $this->translationService->localize($ft->getSlug(), 'description', $ft->getDescription(), $map),
                    'images'      => $this->facilityImageResolver->resolve($ft->getSlug()),
                ],
                $this->facilityTemplateRepository->getActiveTemplates()
            ),

            // PA cheats switch (2026-11-27): the app pitches sham sponsor deals only while true.
            'paCheatsEnabled' => $config->isPaCheatsEnabled(),

            // Christmas theme (2026-12-05): the app shows it while enabled and the device's local
            // date is inside from..to ("MM-DD", inclusive, may wrap the new year).
            'christmasThemeEnabled' => $config->isChristmasThemeEnabled(),
            'christmasThemeFrom'    => $config->getChristmasThemeFrom(),
            'christmasThemeTo'      => $config->getChristmasThemeTo(),

            // Personal Assistant roster the owner chooses from (2026-11-27). Active only, in
            // picker order. toConfigArray() is an allowlist: the admin-only personality prompt
            // that is sent to the AI never appears here.
            'personalAssistants' => array_map(
                static fn ($pa) => $pa->toConfigArray(),
                $this->personalAssistantRepository->findActiveOrdered(),
            ),

            // Feature tips (Courtney, 2026-12-03): PA lines that point players at features. Active
            // and not yet ended, highest priority first; the app picks one on the device after a
            // week advance and shows each once per player. See App\Entity\FeatureTip.
            'featureTips' => array_map(
                static fn ($tip) => $tip->toConfigArray(),
                $this->featureTipRepository->findServable(new \DateTimeImmutable()),
            ),

            // PA first-season guide (Courtney, 2026-12-06): the switch plus every active step and
            // key moment, steps in order first. The app keeps each account's progress on the
            // device and drops any line whose target/signal/moment it does not know.
            'guideEnabled' => $config->isGuideEnabled(),
            'guideSteps'   => array_map(
                static fn ($step) => $step->toConfigArray(),
                $this->guideStepRepository->findActiveOrdered(),
            ),

            // Display currencies (Courtney, 2026-11-28). DISPLAY ONLY: every value above and
            // everywhere else stays GBP pence. The app multiplies by `perGbp` only when it
            // draws a number. Enabled rows only, GBP always among them. Bundled into the app's
            // offline defaults at build, like the rest of this response.
            ...$this->currencyBlock(),
            // Per-country skin-tone mix (Courtney, 2026-12-01): lower-cased nationality =>
            // six weights, s1 lightest first. Only countries an admin set; the app keeps its
            // built-in region table for the rest. OMITTED WHEN EMPTY: $this->json() runs the
            // serializer, which turns an empty object into [], and the app's offline-config
            // schema refuses an array where its default is {} (it then keeps that default).
            ...$this->nationalitySkinWeights(),
            // Per-country Appearance profile (Courtney, 2026-12-04): lower-cased nationality =>
            // the RESOLVED profile (admin fields over the region preset) for EVERY country, so
            // the app's fallback generator needs no copy of the presets. Never empty.
            'nationalityAppearance' => $this->nationalityAppearance(),
        ], 200, [], [
            // $this->json() runs through the Serializer, which turns an EMPTY stdClass into []
            // unless told otherwise. nationalitySkinWeights is empty until an admin sets a mix,
            // and the app's offline-config schema rejects [] (dev OTA failed on it, 2026-12-01).
            'preserve_empty_objects' => true,
        ]);

        // See the action's docblock: one key varies per account, so this must never be
        // stored in a shared cache.
        $response->setPrivate();

        return $response;
    }

    /**
     * `currencies`: enabled Currency rows, picker order.
     * `countryCurrencies`: country code => currency code, only for countries whose code points
     * at an enabled currency. A country missing here renders in GBP on the device.
     *
     * @return array{currencies: list<array<string, mixed>>, countryCurrencies: object}
     */
    /**
     * @return array<string, array{hairColor: list<int>, hairTexture: list<int>, facialHairPct: int, beardPct: int, tattooPct: int}>
     */
    private function nationalityAppearance(): array
    {
        $map = [];
        foreach (\App\Enum\Country::cases() as $country) {
            $map[mb_strtolower($country->nationality())] = $this->appearanceProfiles->forCountry($country)->toArray();
        }
        ksort($map);

        return $map;
    }

    /** @return array{nationalitySkinWeights?: object} */
    private function nationalitySkinWeights(): array
    {
        $map = [];
        foreach ($this->countryProfileRepository->findAll() as $profile) {
            $weights = $profile->getSkinWeights();
            $country = \App\Enum\Country::tryFrom($profile->getCode());
            if ($weights !== null && $country !== null) {
                $map[mb_strtolower($country->nationality())] = $weights;
            }
        }
        ksort($map);

        return $map === [] ? [] : ['nationalitySkinWeights' => (object) $map];
    }

    private function currencyBlock(): array
    {
        $currencies = $this->currencyRepository->findEnabled();
        $enabled    = [];
        foreach ($currencies as $c) {
            $enabled[$c->getCode()] = true;
        }

        $map = [];
        foreach ($this->countryProfileRepository->findAll() as $profile) {
            $code = $profile->getCurrencyCode();
            if ($code !== null && isset($enabled[strtoupper($code)])) {
                $map[$profile->getCode()] = strtoupper($code);
            }
        }
        ksort($map);

        return [
            'currencies'        => array_map(static fn ($c) => $c->toConfigArray(), $currencies),
            // (object) so an empty map serialises as {} rather than [].
            'countryCurrencies' => (object) $map,
        ];
    }
}
