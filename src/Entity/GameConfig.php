<?php

namespace App\Entity;

use App\Enum\EconomyWageModel;
use App\Enum\StatCategory;
use App\Enum\StatsPeriod;
use App\Repository\GameConfigRepository;
use App\Service\TrophyConfigFactory;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: GameConfigRepository::class)]
class GameConfig
{
    /**
     * £250/week, in PENCE — the academy scholarship wage when nothing has set one.
     *
     * The single home for this figure on the backend: the column default, `SyncService`'s
     * no-config branch and the admin form's fallback all read it. Mirrored on the client as
     * `YOUTH_SCHOLARSHIP_WAGE_PENCE`, which is its pre-sync fallback.
     */
    public const DEFAULT_YOUTH_SCHOLARSHIP_WAGE_PENCE = 25000;

    /**
     * Parity for a per-tier ratio table held in PARTS PER MILLION, as the league-payout
     * ladders are. The basis-point tables (`economySponsorTierRatioBp`,
     * `economyTicketPriceTierRatioBp`) use 10000 and are deliberately a different unit — see
     * `economyPrizeTierRatioPpm` for why bp cannot hold a ladder this steep.
     */
    public const TIER_RATIO_PPM_PARITY = 1000000;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    // ── Clique System ─────────────────────────────────────────────────────

    /**
     * Minimum pairwise relationship value (−100 to +100) required
     * for two players to be eligible for the same clique.
     * Default: 20
     */
    #[ORM\Column(type: 'integer')]
    private int $cliqueRelationshipThreshold = 20;

    /**
     * Maximum percentage of the active squad that can be in cliques
     * combined across ALL cliques. Default: 30
     */
    #[ORM\Column(type: 'integer')]
    private int $cliqueSquadCapPercent = 30;

    /**
     * Minimum weeks a player must have been at the club
     * before they can form or join a clique. Default: 3
     */
    #[ORM\Column(type: 'integer')]
    private int $cliqueMinTenureWeeks = 3;

    // ── Bond System ───────────────────────────────────────────────────────

    /** Lower bound every bond write is clamped to. Default: -100 */
    #[ORM\Column(type: 'integer', options: ['default' => -100])]
    private int $bondMin = -100;

    /** Upper bound every bond write is clamped to. Default: 100 */
    #[ORM\Column(type: 'integer', options: ['default' => 100])]
    private int $bondMax = 100;

    /**
     * Points a NEGATIVE bond recovers toward 0 each week — grudges fade.
     * Positive bonds are untouched by this. Default: 1
     */
    #[ORM\Column(type: 'integer', options: ['default' => 1])]
    private int $bondNegativeDriftPerWeek = 1;

    /**
     * Points a neglected POSITIVE bond loses each week, down to bondDecayFloor.
     * Set to 0 to disable neglect decay entirely. Default: 1
     */
    #[ORM\Column(type: 'integer', options: ['default' => 1])]
    private int $bondPositiveDecayPerWeek = 1;

    /**
     * Bonds at or below this value never decay — the earned baseline is
     * permanent, and only the surplus above it is at risk. Default: 20
     *
     * ⚠️ **Was 50, and at 50 neglect decay did not happen at all.** Seeded bonds top out at 45
     * and organic growth adds 2 a week, so almost every bond the game produces sat AT or BELOW
     * the floor and nothing was ever at risk — the graph only ratcheted upward. The app's
     * `DEFAULT_GAME_CONFIG` was lowered to 20 at the time with that reasoning written down, but
     * this entity and the live config row stayed at 50 and the synced value wins, so the change
     * never took effect. Two sources for one quantity, with the documentation describing the
     * losing side. Lowered here 2026-11-20 on the owner's ruling — *"let them fade"* — so both
     * repos now agree and the recorded reasoning is finally true.
     */
    #[ORM\Column(type: 'integer', options: ['default' => 20])]
    private int $bondDecayFloor = 20;

    /**
     * Weeks without an interaction before a bond above the floor starts
     * decaying. Default: 8
     */
    #[ORM\Column(type: 'integer', options: ['default' => 8])]
    private int $bondNeglectWeeks = 8;

    /**
     * A bond below this counts as a negative relationship and arms weekly
     * morale decay for that player/coach/scout. Default: -20
     */
    #[ORM\Column(type: 'integer', options: ['default' => -20])]
    private int $bondNegativeRelationsThreshold = -20;

    /** Weekly chance (0–1) an entity with negative relations loses morale. Default: 0.10 */
    #[ORM\Column(type: 'float', options: ['default' => 0.10])]
    private float $bondMoraleDecayChance = 0.10;

    /** Morale lost when that roll passes. Default: 5 */
    #[ORM\Column(type: 'integer', options: ['default' => 5])]
    private int $bondMoraleDecayPenalty = 5;

    /**
     * Base weekly chance (0–1) a player↔assigned-coach bond grows organically,
     * before the loyalty and coaching-ability boosts. Default: 0.05
     */
    #[ORM\Column(type: 'float', options: ['default' => 0.05])]
    private float $bondOrganicGrowthBaseChance = 0.05;

    /** Divisor applied to player loyalty (1–20) for the growth boost. Default: 20 */
    #[ORM\Column(type: 'integer', options: ['default' => 20])]
    private int $bondOrganicGrowthLoyaltyDivisor = 20;

    /** Divisor applied to coachingAbility (0–100) for the growth boost. Default: 100 */
    #[ORM\Column(type: 'integer', options: ['default' => 100])]
    private int $bondOrganicGrowthAbilityDivisor = 100;

    /** Bond points added when the organic growth roll passes. Default: 5 */
    #[ORM\Column(type: 'integer', options: ['default' => 5])]
    private int $bondOrganicGrowthDelta = 5;

    /** Bond shift from an AMP SUPPORT (+) or CRITICISE (−) action. Default: 5 */
    #[ORM\Column(type: 'integer', options: ['default' => 5])]
    private int $bondManagerAmpDelta = 5;

    /** Player↔player bond change from a negative training incident. Default: -10 */
    #[ORM\Column(type: 'integer', options: ['default' => -10])]
    private int $bondIncidentNegativeDelta = -10;

    /** Player↔player bond change from a positive training incident. Default: 8 */
    #[ORM\Column(type: 'integer', options: ['default' => 8])]
    private int $bondIncidentPositiveDelta = 8;

    /** Coach↔manager relationship below this arms coach trust decay. Default: -20 */
    #[ORM\Column(type: 'integer', options: ['default' => -20])]
    private int $coachManagerTrustThreshold = -20;

    /** Weekly chance (0–1) a distrusting coach loses morale. Default: 0.15 */
    #[ORM\Column(type: 'float', options: ['default' => 0.15])]
    private float $coachManagerTrustDecayChance = 0.15;

    /** Morale a distrusting coach loses when that roll passes. Default: 5 */
    #[ORM\Column(type: 'integer', options: ['default' => 5])]
    private int $coachManagerTrustMoralePenalty = 5;

    // ── Engine Constants ──────────────────────────────────────────────────

    /** Base XP awarded per player per week before facility/coach multipliers. Default: 10 */
    #[ORM\Column(type: 'integer')]
    private int $baseXP = 10;

    /**
     * Base probability of injury per player per week (float fraction).
     * Default: 0.05 = 5%
     */
    #[ORM\Column(type: 'float')]
    private float $baseInjuryProbability = 0.05;

    /**
     * Trait value above which regression-to-mean applies downward pressure.
     * Default: 14 (on 1–20 scale)
     */
    #[ORM\Column(type: 'integer')]
    private int $regressionUpperThreshold = 14;

    /**
     * Trait value below which regression-to-mean applies upward pressure.
     * Default: 7 (on 1–20 scale)
     */
    #[ORM\Column(type: 'integer')]
    private int $regressionLowerThreshold = 7;

    /** Base reputation delta per week before facility multiplier. Default: 0.5 */
    #[ORM\Column(type: 'float')]
    private float $reputationDeltaBase = 0.15;

    /** Per-level facility multiplier applied to reputation delta. Default: 1.2 */
    #[ORM\Column(type: 'float')]
    private float $reputationDeltaFacilityMultiplier = 0.15;

    /** Injury severity weight for minor injuries. Default: 60 */
    #[ORM\Column(type: 'integer')]
    private int $injuryMinorWeight = 60;

    /** Injury severity weight for moderate injuries. Default: 30 */
    #[ORM\Column(type: 'integer')]
    private int $injuryModerateWeight = 30;

    /** Injury severity weight for serious injuries. Default: 10 */
    #[ORM\Column(type: 'integer')]
    private int $injurySeriousWeight = 10;

    // ── Development / Potential ceiling ──────────────────────────────────

    /**
     * Maximum percentage a player's overall rating can temporarily exceed
     * their potential ceiling.
     * e.g. 0.05 = player with potential 70 can peak at 73.5 temporarily.
     * Default: 0.05
     */
    #[ORM\Column(type: 'float')]
    private float $potentialOvershootMax = 0.05;

    /**
     * Weekly decay rate applied to attributes when overall rating exceeds
     * potential ceiling. Applied as a downward nudge to the most recently
     * boosted attribute each tick.
     * e.g. 0.5 = 0.5 attribute points nudged down per week above ceiling.
     * Default: 0.5
     */
    #[ORM\Column(type: 'float')]
    private float $potentialDecayRate = 0.5;

    // ── Coach Development Influence ───────────────────────────────────────

    /**
     * Maximum XP multiplier a coach can apply to a player attribute
     * they specialise in. A coach with specialism value 100 applies
     * this multiplier; lower values scale linearly.
     * coachMultiplier = 1.0 + (coachSpecialismValue / 100) *
     *                   (coachDevelopmentMaxMultiplier - 1.0)
     * Default: 2.0 (coach at 100 doubles XP gain for that attribute)
     */
    #[ORM\Column(type: 'float')]
    private float $coachDevelopmentMaxMultiplier = 2.0;

    /**
     * Minimum coach specialism value (0-100) required before any
     * development bonus is applied. Below this threshold the coach
     * has no influence on that attribute category.
     * Default: 20
     */
    #[ORM\Column(type: 'integer')]
    private int $coachDevelopmentMinSpecialism = 20;

    /**
     * When multiple coaches cover the same specialism, this controls
     * how additional coaches stack.
     * 0.0 = no stacking (only best coach counts)
     * 1.0 = full linear stacking
     * Default: 0.3 (diminishing returns — each additional coach adds 30%
     * of their individual contribution)
     */
    #[ORM\Column(type: 'float')]
    private float $coachDevelopmentStackingFactor = 0.3;

    /**
     * Scales how strongly a coach's morale affects their development
     * contribution. At morale 0 the coach contributes nothing; at 100
     * they contribute fully.
     * effectiveSpecialism = specialism * (coachMorale / 100) ^
     *                       coachMoraleInfluence
     * Default: 0.5 (square root — morale 25 = 50% contribution)
     */
    #[ORM\Column(type: 'float')]
    private float $coachMoraleInfluence = 0.5;

    // ── Facility Staff Morale ───────────────────────────────────────────────
    // Morale granted to staff when the club starts or completes a facility
    // build/upgrade. The Facility Manager takes the full amount; every other
    // staff member takes a share of it. Counterweights the FM's workload and
    // condition penalties, which are otherwise a one-way ratchet down.

    /**
     * Facility Manager morale gained on completing a level-1 upgrade.
     * Default: 6
     */
    #[ORM\Column(type: 'integer', options: ['default' => 6])]
    private int $facilityMoraleFmBase = 6;

    /**
     * Added to the Facility Manager's gain for each level above 1, so bigger
     * facilities feel bigger. Default: 2
     */
    #[ORM\Column(type: 'integer', options: ['default' => 2])]
    private int $facilityMoraleFmPerLevel = 2;

    /**
     * Extra gain when the facility goes from level 0 to 1 — a new build rather
     * than an incremental upgrade. Default: 4
     */
    #[ORM\Column(type: 'integer', options: ['default' => 4])]
    private int $facilityMoraleNewBuildBonus = 4;

    /**
     * Fraction of the Facility Manager's gain given to every other staff member
     * (all other coaches plus all scouts). Default: 0.34
     */
    #[ORM\Column(type: 'float', options: ['default' => 0.34])]
    private float $facilityMoraleStaffShare = 0.34;

    /**
     * Fraction of the completion value paid when construction starts, so
     * approving the work is rewarded as well as delivering it. Default: 0.4
     */
    #[ORM\Column(type: 'float', options: ['default' => 0.4])]
    private float $facilityMoraleStartMultiplier = 0.4;

    /**
     * Diminishing-returns multiplier for non-match staff morale gains while the
     * member's morale sits in the mid band. Default: 0.6
     */
    #[ORM\Column(type: 'float', options: ['default' => 0.6])]
    private float $staffMoraleBandFactorMid = 0.6;

    /**
     * Diminishing-returns multiplier for non-match staff morale gains while the
     * member's morale is in the high band. Default: 0.25
     */
    #[ORM\Column(type: 'float', options: ['default' => 0.25])]
    private float $staffMoraleBandFactorHigh = 0.25;

    // ── Physical Degradation & Form ──────────────────────────────────────────

    /**
     * Maximum value any individual player attribute can reach.
     * Applies to all 6 attributes: pace, technical, vision, power,
     * stamina, heart.
     * Default: 98
     */
    #[ORM\Column(type: 'integer')]
    private int $attributeHardCap = 98;

    /**
     * Age at which physical attribute degradation begins.
     * Players at or below this age experience no degradation.
     * Default: 30
     */
    #[ORM\Column(type: 'integer')]
    private int $physicalDegradationAgeThreshold = 30;

    /**
     * Weekly degradation applied to pace and stamina for players
     * aged (threshold+1) to (threshold+3). e.g. age 31-33.
     * Default: 0.1
     */
    #[ORM\Column(type: 'float')]
    private float $physicalDegradationRateMild = 0.1;

    /**
     * Weekly degradation for players aged (threshold+4) to
     * (threshold+6). e.g. age 34-36.
     * Default: 0.2
     */
    #[ORM\Column(type: 'float')]
    private float $physicalDegradationRateModerate = 0.2;

    /**
     * Weekly degradation for players aged (threshold+7) and above.
     * e.g. age 37+.
     * Default: 0.4
     */
    #[ORM\Column(type: 'float')]
    private float $physicalDegradationRateSevere = 0.4;

    /**
     * Scales how strongly a personality trait (heart or determination)
     * reduces physical degradation. 0.0 = no reduction.
     * effectiveDegradation = rate * (1 - traitValue/20 *
     *                         physicalDegradationPersonalityScale)
     * Default: 0.2
     */
    #[ORM\Column(type: 'float')]
    private float $physicalDegradationPersonalityScale = 0.2;

    /**
     * Number of recent matches used to calculate form average
     * for development multiplier.
     * Default: 5
     */
    #[ORM\Column(type: 'integer')]
    private int $formDevelopmentMatchCount = 5;

    /**
     * Average match rating threshold above which full development
     * applies (1.0× multiplier).
     * Default: 7.0
     */
    #[ORM\Column(type: 'float')]
    private float $formDevelopmentThreshold = 7.0;

    /**
     * Development multiplier when form average is between
     * formDevelopmentThresholdLow and formDevelopmentThreshold.
     * e.g. average 5.0–6.9.
     * Default: 0.6
     */
    #[ORM\Column(type: 'float')]
    private float $formDevelopmentMultiplierMid = 0.6;

    /**
     * Development multiplier when form average is below
     * formDevelopmentThresholdLow.
     * e.g. average < 5.0.
     * Default: 0.25
     */
    #[ORM\Column(type: 'float')]
    private float $formDevelopmentMultiplierLow = 0.25;

    /**
     * Average match rating below which the low development
     * multiplier applies (formDevelopmentMultiplierLow).
     * Default: 5.0
     */
    #[ORM\Column(type: 'float')]
    private float $formDevelopmentThresholdLow = 5.0;

    // ── Scouting System ───────────────────────────────────────────────────

    /**
     * Morale value below which a scout makes no weekly scouting progress.
     * Default: 40
     */
    #[ORM\Column(type: 'integer')]
    private int $scoutMoraleThreshold = 40;

    /**
     * Number of weekly ticks required before an assigned player is revealed.
     * Default: 2
     */
    #[ORM\Column(type: 'integer')]
    private int $scoutRevealWeeks = 2;

    /**
     * Maximum ±variance applied to perceived ability, scaled by successRate.
     * errorMargin = (100 - successRate) / 100; actual error = randomInt(-range, +range) * errorMargin
     * Default: 30
     */
    #[ORM\Column(type: 'integer')]
    private int $scoutAbilityErrorRange = 30;

    /**
     * Maximum number of market players a single scout can be assigned to simultaneously.
     * Default: 5
     */
    #[ORM\Column(type: 'integer')]
    private int $scoutMaxAssignments = 5;

    /**
     * Number of weeks a full NPC scout report remains fully accurate
     * before attribute decay begins. Default: 26 (half a season).
     */
    #[ORM\Column(type: 'integer')]
    private int $scoutReportValidWeeks = 26;

    /**
     * Amount of noise (0-100 scale) added to each attribute display
     * per week of decay after scoutReportValidWeeks has passed.
     * Default: 2 (each attribute drifts ±2 per week of decay).
     */
    #[ORM\Column(type: 'integer')]
    private int $scoutReportDecayRatePerWeek = 2;

    /**
     * Weeks before a rejected NPC player scouting approach
     * can be retried. Default: 52 (one full season).
     */
    #[ORM\Column(type: 'integer')]
    private int $npcScoutRejectionCooldownWeeks = 52;

    /**
     * Ascending probability breakpoints [p0, p1, p2, p3] for the weekly mission gem roll.
     * roll < p0 → 0 players; roll < p1 → 1; roll < p2 → 2; roll < p3 → 3; else → 4
     * Default: [0.25, 0.75, 0.85, 0.94]
     *
     * @var float[]
     */
    #[ORM\Column(type: 'json')]
    private array $missionGemRollThresholds = [0.25, 0.75, 0.85, 0.94];

    // ── Morale ────────────────────────────────────────────────────────────

    /**
     * Minimum morale assigned to a newly created/recruited entity.
     * Default: 50
     */
    #[ORM\Column(type: 'integer')]
    private int $defaultMoraleMin = 50;

    /**
     * Maximum morale assigned to a newly created/recruited entity.
     * Default: 80
     */
    #[ORM\Column(type: 'integer')]
    private int $defaultMoraleMax = 80;

    // ── Incidents ─────────────────────────────────────────────────────────

    /** Professionalism trait value below which late-training incidents can fire. Default: 6 */
    #[ORM\Column(type: 'integer')]
    private int $incidentLowProfessionalismThreshold = 6;

    /** Weekly probability of a late-training incident when professionalism is below threshold. Default: 0.3 */
    #[ORM\Column(type: 'float')]
    private float $incidentLowProfessionalismChance = 0.3;

    /** Determination trait value above which extra-effort incidents can fire. Default: 15 */
    #[ORM\Column(type: 'integer')]
    private int $incidentHighDeterminationThreshold = 15;

    /** Weekly probability of an extra-effort incident when determination is above threshold. Default: 0.25 */
    #[ORM\Column(type: 'float')]
    private float $incidentHighDeterminationChance = 0.25;

    /** Base weekly probability that any player pair produces an altercation incident. Default: 0.10 */
    #[ORM\Column(type: 'float')]
    private float $incidentAltercationBaseChance = 0.10;

    /** Floor probability for a serious escalation on an altercation. Default: 0.2 */
    #[ORM\Column(type: 'float')]
    private float $incidentAltercationSeriousBase = 0.2;

    /** How much temperament amplifies the serious escalation probability. Default: 0.5 */
    #[ORM\Column(type: 'float')]
    private float $incidentAltercationSeriousTemperamentScale = 0.5;

    // ── Transfer Market ───────────────────────────────────────────────────

    /**
     * Global multiplier applied to player transfer fee calculations.
     * Replaces the hardcoded × 100 in the agent offer formula on the frontend.
     * Default: 1000.0
     */
    #[ORM\Column(type: 'float')]
    private float $playerFeeMultiplier = 1000.0;

    /**
     * Global multiplier applied to player wage calculations.
     * Applied on top of the base wage derived from ability/position.
     * Default: 1.0
     */
    #[ORM\Column(type: 'float', options: ['default' => 1.0])]
    private float $playerWageMultiplier = 1.0;

    /**
     * Number of free (zero-fee) transfers a club may make per season.
     * Default: 3
     */
    #[ORM\Column(type: 'integer', options: ['default' => 3])]
    private int $freeTransfersPerSeason = 3;

    /**
     * How many tiers (app 0-3 scale: local, regional, national, elite) the selling club may sit
     * above the buyer before its players refuse outright, whatever the wage. 3 = only
     * local-vs-elite is blocked; 2 also blocks local-vs-national and regional-vs-elite;
     * 4 or more = never blocked. Read by the app's transferGating / SignPlayerPanel.
     * Default: 3
     */
    #[ORM\Column(type: 'integer', options: ['default' => 3])]
    private int $playerTransferOutOfReachTierGap = 3;

    /**
     * Wage premium per tier the buyer sits below the player's current club, when a wage offer
     * is used to win over an uninterested player. Tempting wage = base x (1 + tiersBelow x this):
     * 1.0 gives 2x at one tier and 3x at two; 0.5 gives 1.5x and 2x. Read by the app's PlayerBrain.
     * Default: 1.0
     */
    #[ORM\Column(type: 'float', options: ['default' => 1.0])]
    private float $playerTransferWagePremiumPerTier = 1.0;

    /**
     * The longest a player's contract may run, in years. A renewal adds its length onto what is
     * left, so the app disables any offer that would take the remaining contract past this.
     * Default: 5
     */
    #[ORM\Column(type: 'integer', options: ['default' => 5])]
    private int $playerContractMaxYears = 5;

    /**
     * Weeks after a contract renewal before the same player can be offered another one.
     * Default: 8
     */
    #[ORM\Column(type: 'integer', options: ['default' => 8])]
    private int $playerContractRenewalCooldownWeeks = 8;

    // ── Personal Assistant advice ─────────────────────────────────────────

    /**
     * RETIRED 2026-12-01: no longer read. The per-owner limit is now the one daily allowance
     * below (`paAdviceDailyRequestLimit`), and a paid call is always a request, so a second
     * per-owner cap could only contradict it. The column stays so a rollback still has it; drop
     * it once the allowance has been live for a while.
     */
    #[ORM\Column(type: 'integer', options: ['default' => 5])]
    private int $paAdviceDailyCallLimit = 5;

    /**
     * THE DAILY ALLOWANCE: Personal Assistant advice requests one account may make per UTC day,
     * guest or confirmed (Courtney, 2026-12-01). Counted in the database against the account
     * (`pa_advice_usage`), server-cached replies included, and back to zero when the UTC date
     * changes. Once spent, every request answers `rate_limited` and the app shows the PA as out
     * until tomorrow. Read on every request, so a change applies at once. 0 turns AI wording off.
     * The app is told what is left (`remaining`, `resetsAt`) but never the limit itself.
     * Default: 6 (was 15 until 2026-12-01)
     */
    #[ORM\Column(type: 'integer', options: ['default' => 6])]
    private int $paAdviceDailyRequestLimit = 6;

    /**
     * Paid AI wording calls across ALL owners per day: the spend ceiling (2026-11-30). When hit,
     * every owner gets template advice until the window resets. 0 turns AI wording off.
     * Default: 500
     */
    #[ORM\Column(type: 'integer', options: ['default' => 500])]
    private int $paAdviceGlobalDailyCallLimit = 500;

    /**
     * PA cheats (Courtney, 2026-11-27): lets the Personal Assistant pitch sham sponsorship deals,
     * and lets the hidden `sponsor_pitch` advice topic reach the AI. Sent to the app. Off stops
     * new pitches; deals already signed keep paying on the device until they end.
     * Default: false
     */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $paCheatsEnabled = false;

    /** Seconds the server waits for the AI provider before answering `timeout`. Default: 8 */
    #[ORM\Column(type: 'integer', options: ['default' => 8])]
    private int $paAdviceTimeoutSeconds = 8;

    // ── PA first-season guide (Courtney, 2026-12-06) ───────────────────
    // Switches the Personal Assistant's Getting Started guide on for new saves. The lines
    // themselves live in Comms › Getting started (guide_step), served as `guideSteps`.

    /** PA guide switch. Default: false (switched on after a device test) */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $guideEnabled = false;

    // ── Seasonal theme (Courtney, 2026-12-05) ───────────────────────────
    // The app's Christmas look (snow, Santa hat, fairy lights) shows while this is on and the
    // device's own local date falls inside From..To, inclusive. Month-day only ("MM-DD"), so it
    // comes back every year; a window may wrap the new year (12-24 to 01-01).

    /** Christmas theme switch. Default: true (shows on Christmas Day only) */
    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $christmasThemeEnabled = true;

    /** First day of the Christmas theme, "MM-DD". Default: 12-25 */
    #[ORM\Column(type: 'string', length: 5, options: ['default' => '12-25'])]
    private string $christmasThemeFrom = '12-25';

    /** Last day of the Christmas theme, "MM-DD", inclusive. Default: 12-25 */
    #[ORM\Column(type: 'string', length: 5, options: ['default' => '12-25'])]
    private string $christmasThemeTo = '12-25';

    // ── Share rewards (Courtney, 2026-12-18, owner profiles and club sharing) ─────
    //
    // An owner shares their club or profile page from the app and is paid into the owner
    // ledger twice over: a flat reward for sharing, at most once per cooldown, and a reward
    // for each unique visitor who opens the link, within the caps below. All admin values
    // (Courtney: "make values for share and visit + cooldown admin configuration values").
    // Whole pounds here, pence in the ledger. 0 turns that reward off.

    /** Flat reward for sharing, whole pounds, paid at most once per cooldown. */
    #[ORM\Column(type: 'integer', options: ['default' => 10000])]
    private int $shareRewardPounds = 10000;

    /** Hours after a paid share before sharing pays again. 0 pays every share. */
    #[ORM\Column(type: 'integer', options: ['default' => 24])]
    private int $shareRewardCooldownHours = 24;

    /** Reward for each unique visitor who opens a shared link, whole pounds. */
    #[ORM\Column(type: 'integer', options: ['default' => 1000])]
    private int $shareVisitRewardPounds = 1000;

    /** Most visitors one shared link is paid for. Later visitors still count, unpaid. */
    #[ORM\Column(type: 'integer', options: ['default' => 25])]
    private int $shareVisitRewardsPerLink = 25;

    /** Most visitors one owner is paid for per UTC day, across all their links. */
    #[ORM\Column(type: 'integer', options: ['default' => 50])]
    private int $shareVisitRewardsPerDay = 50;

    // ── Guardian Complaints ───────────────────────────────────────────────

    /** Player morale boost when manager convinces a guardian. Default: 5 */
    #[ORM\Column(type: 'integer')]
    private int $guardianConvinceMoraleBoost = 5;

    /** Guardian loyalty increase when manager convinces. Default: 8 */
    #[ORM\Column(type: 'integer')]
    private int $guardianConvinceGuardianLoyaltyBoost = 8;

    /** Guardian demand level increase when manager convinces. Default: 1 */
    #[ORM\Column(type: 'integer')]
    private int $guardianConvinceGuardianDemandIncrease = 1;

    /** Player morale penalty when manager ignores a guardian complaint. Default: 8 */
    #[ORM\Column(type: 'integer')]
    private int $guardianIgnoreMoralePenalty = 8;

    /** Player loyalty trait penalty when manager ignores. Default: 3 */
    #[ORM\Column(type: 'integer')]
    private int $guardianIgnoreLoyaltyTraitPenalty = 3;

    /** Guardian loyalty decrease when manager ignores. Default: 12 */
    #[ORM\Column(type: 'integer')]
    private int $guardianIgnoreGuardianLoyaltyPenalty = 12;

    /** Guardian demand level increase when manager ignores. Default: 2 */
    #[ORM\Column(type: 'integer')]
    private int $guardianIgnoreGuardianDemandIncrease = 2;

    /** Morale penalty applied to surname-matching siblings when manager ignores. Default: 5 */
    #[ORM\Column(type: 'integer')]
    private int $guardianIgnoreSiblingMoralePenalty = 5;

    /** Loyalty trait penalty applied to siblings when manager ignores. Default: 2 */
    #[ORM\Column(type: 'integer')]
    private int $guardianIgnoreSiblingLoyaltyTraitPenalty = 2;

    // ── Getters / Setters ─────────────────────────────────────────────────

    public function getId(): ?int { return $this->id; }

    public function getCliqueRelationshipThreshold(): int { return $this->cliqueRelationshipThreshold; }
    public function setCliqueRelationshipThreshold(int $v): static { $this->cliqueRelationshipThreshold = $v; return $this; }

    public function getCliqueSquadCapPercent(): int { return $this->cliqueSquadCapPercent; }
    public function setCliqueSquadCapPercent(int $v): static { $this->cliqueSquadCapPercent = $v; return $this; }

    public function getCliqueMinTenureWeeks(): int { return $this->cliqueMinTenureWeeks; }
    public function setCliqueMinTenureWeeks(int $v): static { $this->cliqueMinTenureWeeks = $v; return $this; }

    public function getBondMin(): int { return $this->bondMin; }
    public function setBondMin(int $v): static { $this->bondMin = $v; return $this; }

    public function getBondMax(): int { return $this->bondMax; }
    public function setBondMax(int $v): static { $this->bondMax = $v; return $this; }

    public function getBondNegativeDriftPerWeek(): int { return $this->bondNegativeDriftPerWeek; }
    public function setBondNegativeDriftPerWeek(int $v): static { $this->bondNegativeDriftPerWeek = $v; return $this; }

    public function getBondPositiveDecayPerWeek(): int { return $this->bondPositiveDecayPerWeek; }
    public function setBondPositiveDecayPerWeek(int $v): static { $this->bondPositiveDecayPerWeek = $v; return $this; }

    public function getBondDecayFloor(): int { return $this->bondDecayFloor; }
    public function setBondDecayFloor(int $v): static { $this->bondDecayFloor = $v; return $this; }

    public function getBondNeglectWeeks(): int { return $this->bondNeglectWeeks; }
    public function setBondNeglectWeeks(int $v): static { $this->bondNeglectWeeks = $v; return $this; }

    public function getBondNegativeRelationsThreshold(): int { return $this->bondNegativeRelationsThreshold; }
    public function setBondNegativeRelationsThreshold(int $v): static { $this->bondNegativeRelationsThreshold = $v; return $this; }

    public function getBondMoraleDecayPenalty(): int { return $this->bondMoraleDecayPenalty; }
    public function setBondMoraleDecayPenalty(int $v): static { $this->bondMoraleDecayPenalty = $v; return $this; }

    public function getBondOrganicGrowthLoyaltyDivisor(): int { return $this->bondOrganicGrowthLoyaltyDivisor; }
    public function setBondOrganicGrowthLoyaltyDivisor(int $v): static { $this->bondOrganicGrowthLoyaltyDivisor = $v; return $this; }

    public function getBondOrganicGrowthAbilityDivisor(): int { return $this->bondOrganicGrowthAbilityDivisor; }
    public function setBondOrganicGrowthAbilityDivisor(int $v): static { $this->bondOrganicGrowthAbilityDivisor = $v; return $this; }

    public function getBondOrganicGrowthDelta(): int { return $this->bondOrganicGrowthDelta; }
    public function setBondOrganicGrowthDelta(int $v): static { $this->bondOrganicGrowthDelta = $v; return $this; }

    public function getBondManagerAmpDelta(): int { return $this->bondManagerAmpDelta; }
    public function setBondManagerAmpDelta(int $v): static { $this->bondManagerAmpDelta = $v; return $this; }

    public function getBondIncidentNegativeDelta(): int { return $this->bondIncidentNegativeDelta; }
    public function setBondIncidentNegativeDelta(int $v): static { $this->bondIncidentNegativeDelta = $v; return $this; }

    public function getBondIncidentPositiveDelta(): int { return $this->bondIncidentPositiveDelta; }
    public function setBondIncidentPositiveDelta(int $v): static { $this->bondIncidentPositiveDelta = $v; return $this; }

    public function getCoachManagerTrustThreshold(): int { return $this->coachManagerTrustThreshold; }
    public function setCoachManagerTrustThreshold(int $v): static { $this->coachManagerTrustThreshold = $v; return $this; }

    public function getCoachManagerTrustMoralePenalty(): int { return $this->coachManagerTrustMoralePenalty; }
    public function setCoachManagerTrustMoralePenalty(int $v): static { $this->coachManagerTrustMoralePenalty = $v; return $this; }

    public function getBondMoraleDecayChance(): float { return $this->bondMoraleDecayChance; }
    public function setBondMoraleDecayChance(float $v): static { $this->bondMoraleDecayChance = $v; return $this; }

    public function getBondOrganicGrowthBaseChance(): float { return $this->bondOrganicGrowthBaseChance; }
    public function setBondOrganicGrowthBaseChance(float $v): static { $this->bondOrganicGrowthBaseChance = $v; return $this; }

    public function getCoachManagerTrustDecayChance(): float { return $this->coachManagerTrustDecayChance; }
    public function setCoachManagerTrustDecayChance(float $v): static { $this->coachManagerTrustDecayChance = $v; return $this; }

    public function getBaseXP(): int { return $this->baseXP; }
    public function setBaseXP(int $v): static { $this->baseXP = $v; return $this; }

    public function getBaseInjuryProbability(): float { return $this->baseInjuryProbability; }
    public function setBaseInjuryProbability(float $v): static { $this->baseInjuryProbability = $v; return $this; }

    public function getRegressionUpperThreshold(): int { return $this->regressionUpperThreshold; }
    public function setRegressionUpperThreshold(int $v): static { $this->regressionUpperThreshold = $v; return $this; }

    public function getRegressionLowerThreshold(): int { return $this->regressionLowerThreshold; }
    public function setRegressionLowerThreshold(int $v): static { $this->regressionLowerThreshold = $v; return $this; }

    public function getReputationDeltaBase(): float { return $this->reputationDeltaBase; }
    public function setReputationDeltaBase(float $v): static { $this->reputationDeltaBase = $v; return $this; }

    public function getReputationDeltaFacilityMultiplier(): float { return $this->reputationDeltaFacilityMultiplier; }
    public function setReputationDeltaFacilityMultiplier(float $v): static { $this->reputationDeltaFacilityMultiplier = $v; return $this; }

    public function getInjuryMinorWeight(): int { return $this->injuryMinorWeight; }
    public function setInjuryMinorWeight(int $v): static { $this->injuryMinorWeight = $v; return $this; }

    public function getInjuryModerateWeight(): int { return $this->injuryModerateWeight; }
    public function setInjuryModerateWeight(int $v): static { $this->injuryModerateWeight = $v; return $this; }

    public function getInjurySeriousWeight(): int { return $this->injurySeriousWeight; }
    public function setInjurySeriousWeight(int $v): static { $this->injurySeriousWeight = $v; return $this; }

    public function getPotentialOvershootMax(): float { return $this->potentialOvershootMax; }
    public function setPotentialOvershootMax(float $v): static { $this->potentialOvershootMax = max(0.0, $v); return $this; }

    public function getPotentialDecayRate(): float { return $this->potentialDecayRate; }
    public function setPotentialDecayRate(float $v): static { $this->potentialDecayRate = max(0.0, $v); return $this; }

    public function getCoachDevelopmentMaxMultiplier(): float { return $this->coachDevelopmentMaxMultiplier; }
    public function setCoachDevelopmentMaxMultiplier(float $v): static { $this->coachDevelopmentMaxMultiplier = max(0.0, $v); return $this; }

    public function getCoachDevelopmentMinSpecialism(): int { return $this->coachDevelopmentMinSpecialism; }
    public function setCoachDevelopmentMinSpecialism(int $v): static { $this->coachDevelopmentMinSpecialism = max(0, $v); return $this; }

    public function getCoachDevelopmentStackingFactor(): float { return $this->coachDevelopmentStackingFactor; }
    public function setCoachDevelopmentStackingFactor(float $v): static { $this->coachDevelopmentStackingFactor = max(0.0, $v); return $this; }

    public function getCoachMoraleInfluence(): float { return $this->coachMoraleInfluence; }
    public function setCoachMoraleInfluence(float $v): static { $this->coachMoraleInfluence = max(0.0, $v); return $this; }

    public function getFacilityMoraleFmBase(): int { return $this->facilityMoraleFmBase; }
    public function setFacilityMoraleFmBase(int $v): static { $this->facilityMoraleFmBase = max(0, $v); return $this; }

    public function getFacilityMoraleFmPerLevel(): int { return $this->facilityMoraleFmPerLevel; }
    public function setFacilityMoraleFmPerLevel(int $v): static { $this->facilityMoraleFmPerLevel = max(0, $v); return $this; }

    public function getFacilityMoraleNewBuildBonus(): int { return $this->facilityMoraleNewBuildBonus; }
    public function setFacilityMoraleNewBuildBonus(int $v): static { $this->facilityMoraleNewBuildBonus = max(0, $v); return $this; }

    public function getFacilityMoraleStaffShare(): float { return $this->facilityMoraleStaffShare; }
    public function setFacilityMoraleStaffShare(float $v): static { $this->facilityMoraleStaffShare = max(0.0, $v); return $this; }

    public function getFacilityMoraleStartMultiplier(): float { return $this->facilityMoraleStartMultiplier; }
    public function setFacilityMoraleStartMultiplier(float $v): static { $this->facilityMoraleStartMultiplier = max(0.0, $v); return $this; }

    public function getStaffMoraleBandFactorMid(): float { return $this->staffMoraleBandFactorMid; }
    public function setStaffMoraleBandFactorMid(float $v): static { $this->staffMoraleBandFactorMid = max(0.0, $v); return $this; }

    public function getStaffMoraleBandFactorHigh(): float { return $this->staffMoraleBandFactorHigh; }
    public function setStaffMoraleBandFactorHigh(float $v): static { $this->staffMoraleBandFactorHigh = max(0.0, $v); return $this; }

    public function getAttributeHardCap(): int { return $this->attributeHardCap; }
    public function setAttributeHardCap(int $v): static { $this->attributeHardCap = max(0, $v); return $this; }

    public function getPhysicalDegradationAgeThreshold(): int { return $this->physicalDegradationAgeThreshold; }
    public function setPhysicalDegradationAgeThreshold(int $v): static { $this->physicalDegradationAgeThreshold = max(0, $v); return $this; }

    public function getPhysicalDegradationRateMild(): float { return $this->physicalDegradationRateMild; }
    public function setPhysicalDegradationRateMild(float $v): static { $this->physicalDegradationRateMild = max(0.0, $v); return $this; }

    public function getPhysicalDegradationRateModerate(): float { return $this->physicalDegradationRateModerate; }
    public function setPhysicalDegradationRateModerate(float $v): static { $this->physicalDegradationRateModerate = max(0.0, $v); return $this; }

    public function getPhysicalDegradationRateSevere(): float { return $this->physicalDegradationRateSevere; }
    public function setPhysicalDegradationRateSevere(float $v): static { $this->physicalDegradationRateSevere = max(0.0, $v); return $this; }

    public function getPhysicalDegradationPersonalityScale(): float { return $this->physicalDegradationPersonalityScale; }
    public function setPhysicalDegradationPersonalityScale(float $v): static { $this->physicalDegradationPersonalityScale = max(0.0, $v); return $this; }

    public function getFormDevelopmentMatchCount(): int { return $this->formDevelopmentMatchCount; }
    public function setFormDevelopmentMatchCount(int $v): static { $this->formDevelopmentMatchCount = max(0, $v); return $this; }

    public function getFormDevelopmentThreshold(): float { return $this->formDevelopmentThreshold; }
    public function setFormDevelopmentThreshold(float $v): static { $this->formDevelopmentThreshold = max(0.0, $v); return $this; }

    public function getFormDevelopmentMultiplierMid(): float { return $this->formDevelopmentMultiplierMid; }
    public function setFormDevelopmentMultiplierMid(float $v): static { $this->formDevelopmentMultiplierMid = max(0.0, $v); return $this; }

    public function getFormDevelopmentMultiplierLow(): float { return $this->formDevelopmentMultiplierLow; }
    public function setFormDevelopmentMultiplierLow(float $v): static { $this->formDevelopmentMultiplierLow = max(0.0, $v); return $this; }

    public function getFormDevelopmentThresholdLow(): float { return $this->formDevelopmentThresholdLow; }
    public function setFormDevelopmentThresholdLow(float $v): static { $this->formDevelopmentThresholdLow = max(0.0, $v); return $this; }

    public function getScoutMoraleThreshold(): int { return $this->scoutMoraleThreshold; }
    public function setScoutMoraleThreshold(int $v): static { $this->scoutMoraleThreshold = $v; return $this; }

    public function getScoutRevealWeeks(): int { return $this->scoutRevealWeeks; }
    public function setScoutRevealWeeks(int $v): static { $this->scoutRevealWeeks = $v; return $this; }

    public function getScoutAbilityErrorRange(): int { return $this->scoutAbilityErrorRange; }
    public function setScoutAbilityErrorRange(int $v): static { $this->scoutAbilityErrorRange = $v; return $this; }

    public function getScoutMaxAssignments(): int { return $this->scoutMaxAssignments; }
    public function setScoutMaxAssignments(int $v): static { $this->scoutMaxAssignments = $v; return $this; }

    public function getScoutReportValidWeeks(): int { return $this->scoutReportValidWeeks; }
    public function setScoutReportValidWeeks(int $v): void { $this->scoutReportValidWeeks = $v; }

    public function getScoutReportDecayRatePerWeek(): int { return $this->scoutReportDecayRatePerWeek; }
    public function setScoutReportDecayRatePerWeek(int $v): void { $this->scoutReportDecayRatePerWeek = $v; }

    public function getNpcScoutRejectionCooldownWeeks(): int { return $this->npcScoutRejectionCooldownWeeks; }
    public function setNpcScoutRejectionCooldownWeeks(int $v): void { $this->npcScoutRejectionCooldownWeeks = $v; }

    /** @return float[] */
    public function getMissionGemRollThresholds(): array { return $this->missionGemRollThresholds; }
    /** @param float[] $v */
    public function setMissionGemRollThresholds(array $v): static { $this->missionGemRollThresholds = $v; return $this; }

    public function getIncidentLowProfessionalismThreshold(): int { return $this->incidentLowProfessionalismThreshold; }
    public function setIncidentLowProfessionalismThreshold(int $v): static { $this->incidentLowProfessionalismThreshold = $v; return $this; }

    public function getIncidentLowProfessionalismChance(): float { return $this->incidentLowProfessionalismChance; }
    public function setIncidentLowProfessionalismChance(float $v): static { $this->incidentLowProfessionalismChance = $v; return $this; }

    public function getIncidentHighDeterminationThreshold(): int { return $this->incidentHighDeterminationThreshold; }
    public function setIncidentHighDeterminationThreshold(int $v): static { $this->incidentHighDeterminationThreshold = $v; return $this; }

    public function getIncidentHighDeterminationChance(): float { return $this->incidentHighDeterminationChance; }
    public function setIncidentHighDeterminationChance(float $v): static { $this->incidentHighDeterminationChance = $v; return $this; }

    public function getIncidentAltercationBaseChance(): float { return $this->incidentAltercationBaseChance; }
    public function setIncidentAltercationBaseChance(float $v): static { $this->incidentAltercationBaseChance = $v; return $this; }

    public function getIncidentAltercationSeriousBase(): float { return $this->incidentAltercationSeriousBase; }
    public function setIncidentAltercationSeriousBase(float $v): static { $this->incidentAltercationSeriousBase = $v; return $this; }

    public function getIncidentAltercationSeriousTemperamentScale(): float { return $this->incidentAltercationSeriousTemperamentScale; }
    public function setIncidentAltercationSeriousTemperamentScale(float $v): static { $this->incidentAltercationSeriousTemperamentScale = $v; return $this; }

    public function getPlayerFeeMultiplier(): float { return $this->playerFeeMultiplier; }
    public function setPlayerFeeMultiplier(float $v): static { $this->playerFeeMultiplier = $v; return $this; }

    public function getPlayerWageMultiplier(): float { return $this->playerWageMultiplier; }
    public function setPlayerWageMultiplier(float $v): static { $this->playerWageMultiplier = max(0.0, $v); return $this; }

    public function getFreeTransfersPerSeason(): int { return $this->freeTransfersPerSeason; }
    public function setFreeTransfersPerSeason(int $v): static { $this->freeTransfersPerSeason = max(0, $v); return $this; }

    public function getPlayerTransferOutOfReachTierGap(): int { return $this->playerTransferOutOfReachTierGap; }
    public function setPlayerTransferOutOfReachTierGap(int $v): static { $this->playerTransferOutOfReachTierGap = max(1, $v); return $this; }

    public function getPlayerTransferWagePremiumPerTier(): float { return $this->playerTransferWagePremiumPerTier; }
    public function setPlayerTransferWagePremiumPerTier(float $v): static { $this->playerTransferWagePremiumPerTier = max(0.0, $v); return $this; }

    public function getPlayerContractMaxYears(): int { return $this->playerContractMaxYears; }
    public function setPlayerContractMaxYears(int $v): static { $this->playerContractMaxYears = max(1, min(10, $v)); return $this; }

    public function getPlayerContractRenewalCooldownWeeks(): int { return $this->playerContractRenewalCooldownWeeks; }
    public function setPlayerContractRenewalCooldownWeeks(int $v): static { $this->playerContractRenewalCooldownWeeks = max(0, $v); return $this; }

    public function isPaCheatsEnabled(): bool { return $this->paCheatsEnabled; }
    public function setPaCheatsEnabled(bool $v): void { $this->paCheatsEnabled = $v; }
    public function getPaAdviceDailyCallLimit(): int { return $this->paAdviceDailyCallLimit; }
    public function setPaAdviceDailyCallLimit(int $v): void { $this->paAdviceDailyCallLimit = max(0, $v); }
    public function getPaAdviceDailyRequestLimit(): int { return $this->paAdviceDailyRequestLimit; }
    public function setPaAdviceDailyRequestLimit(int $v): void { $this->paAdviceDailyRequestLimit = max(0, $v); }
    public function getPaAdviceGlobalDailyCallLimit(): int { return $this->paAdviceGlobalDailyCallLimit; }
    public function setPaAdviceGlobalDailyCallLimit(int $v): void { $this->paAdviceGlobalDailyCallLimit = max(0, $v); }
    public function isGuideEnabled(): bool { return $this->guideEnabled; }
    public function setGuideEnabled(bool $v): void { $this->guideEnabled = $v; }

    public function isChristmasThemeEnabled(): bool { return $this->christmasThemeEnabled; }
    public function setChristmasThemeEnabled(bool $v): void { $this->christmasThemeEnabled = $v; }
    public function getChristmasThemeFrom(): string { return $this->christmasThemeFrom; }
    public function setChristmasThemeFrom(string $v): void { $this->christmasThemeFrom = self::monthDayOr($v, $this->christmasThemeFrom); }
    public function getChristmasThemeTo(): string { return $this->christmasThemeTo; }
    public function setChristmasThemeTo(string $v): void { $this->christmasThemeTo = self::monthDayOr($v, $this->christmasThemeTo); }

    public function getShareRewardPounds(): int { return $this->shareRewardPounds; }
    public function setShareRewardPounds(int $v): void { $this->shareRewardPounds = max(0, $v); }
    public function getShareRewardCooldownHours(): int { return $this->shareRewardCooldownHours; }
    public function setShareRewardCooldownHours(int $v): void { $this->shareRewardCooldownHours = max(0, $v); }
    public function getShareVisitRewardPounds(): int { return $this->shareVisitRewardPounds; }
    public function setShareVisitRewardPounds(int $v): void { $this->shareVisitRewardPounds = max(0, $v); }
    public function getShareVisitRewardsPerLink(): int { return $this->shareVisitRewardsPerLink; }
    public function setShareVisitRewardsPerLink(int $v): void { $this->shareVisitRewardsPerLink = max(0, $v); }
    public function getShareVisitRewardsPerDay(): int { return $this->shareVisitRewardsPerDay; }
    public function setShareVisitRewardsPerDay(int $v): void { $this->shareVisitRewardsPerDay = max(0, $v); }

    /** A valid "MM-DD" (leading zeros added, 02-29 allowed), else $fallback unchanged. */
    public static function monthDayOr(string $v, string $fallback): string
    {
        if (!preg_match('/^\s*(\d{1,2})-(\d{1,2})\s*$/', $v, $m)) {
            return $fallback;
        }
        $month = (int) $m[1];
        $day = (int) $m[2];
        if (!checkdate($month, $day, 2028)) { // a leap year, so 02-29 passes
            return $fallback;
        }
        return sprintf('%02d-%02d', $month, $day);
    }

    public function getPaAdviceTimeoutSeconds(): int { return $this->paAdviceTimeoutSeconds; }
    public function setPaAdviceTimeoutSeconds(int $v): void { $this->paAdviceTimeoutSeconds = max(1, min(30, $v)); }

    public function getDefaultMoraleMin(): int { return $this->defaultMoraleMin; }
    public function setDefaultMoraleMin(int $v): static { $this->defaultMoraleMin = $v; return $this; }

    public function getDefaultMoraleMax(): int { return $this->defaultMoraleMax; }
    public function setDefaultMoraleMax(int $v): static { $this->defaultMoraleMax = $v; return $this; }

    public function getGuardianConvinceMoraleBoost(): int { return $this->guardianConvinceMoraleBoost; }
    public function setGuardianConvinceMoraleBoost(int $v): static { $this->guardianConvinceMoraleBoost = $v; return $this; }

    public function getGuardianConvinceGuardianLoyaltyBoost(): int { return $this->guardianConvinceGuardianLoyaltyBoost; }
    public function setGuardianConvinceGuardianLoyaltyBoost(int $v): static { $this->guardianConvinceGuardianLoyaltyBoost = $v; return $this; }

    public function getGuardianConvinceGuardianDemandIncrease(): int { return $this->guardianConvinceGuardianDemandIncrease; }
    public function setGuardianConvinceGuardianDemandIncrease(int $v): static { $this->guardianConvinceGuardianDemandIncrease = $v; return $this; }

    public function getGuardianIgnoreMoralePenalty(): int { return $this->guardianIgnoreMoralePenalty; }
    public function setGuardianIgnoreMoralePenalty(int $v): static { $this->guardianIgnoreMoralePenalty = $v; return $this; }

    public function getGuardianIgnoreLoyaltyTraitPenalty(): int { return $this->guardianIgnoreLoyaltyTraitPenalty; }
    public function setGuardianIgnoreLoyaltyTraitPenalty(int $v): static { $this->guardianIgnoreLoyaltyTraitPenalty = $v; return $this; }

    public function getGuardianIgnoreGuardianLoyaltyPenalty(): int { return $this->guardianIgnoreGuardianLoyaltyPenalty; }
    public function setGuardianIgnoreGuardianLoyaltyPenalty(int $v): static { $this->guardianIgnoreGuardianLoyaltyPenalty = $v; return $this; }

    public function getGuardianIgnoreGuardianDemandIncrease(): int { return $this->guardianIgnoreGuardianDemandIncrease; }
    public function setGuardianIgnoreGuardianDemandIncrease(int $v): static { $this->guardianIgnoreGuardianDemandIncrease = $v; return $this; }

    public function getGuardianIgnoreSiblingMoralePenalty(): int { return $this->guardianIgnoreSiblingMoralePenalty; }
    public function setGuardianIgnoreSiblingMoralePenalty(int $v): static { $this->guardianIgnoreSiblingMoralePenalty = $v; return $this; }

    public function getGuardianIgnoreSiblingLoyaltyTraitPenalty(): int { return $this->guardianIgnoreSiblingLoyaltyTraitPenalty; }
    public function setGuardianIgnoreSiblingLoyaltyTraitPenalty(int $v): static { $this->guardianIgnoreSiblingLoyaltyTraitPenalty = $v; return $this; }

    // ── League Finances ───────────────────────────────────────────────────

    /** Per-season income range for SMALL company sponsors (pence). Default: 0 */
    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    private int $smallSponsorMin = 0;

    /**
     * Flat weekly wage for a player SIGNED below the first-team age — an academy scholarship.
     *
     * PENCE, like the sponsor bands above: the admin panel labels it "£" and multiplies by
     * 100 on save, so never convert at the read. 25000 = £250/week.
     *
     * Does NOT apply to academy INTAKE players, who arrive on wage 0 and only reach a real
     * wage when they turn 16. A scholar is paid from day one because the club went and got
     * them. Flat on purpose — a club does not bid against itself for a thirteen-year-old.
     *
     * Default mirrors the app's own DEFAULT_GAME_CONFIG, which is what clients use until this
     * field reaches them; the two must not drift.
     *
     * The default lives in DEFAULT_YOUTH_SCHOLARSHIP_WAGE_PENCE and every other place that
     * needs it READS it — the column default, SyncService's no-config branch, the admin
     * form's fallback. It cannot be restated, because 0 is a legitimate setting here and so
     * a wrong default does not announce itself: it just makes scholars cheap or free.
     */
    #[ORM\Column(type: 'integer', options: ['default' => self::DEFAULT_YOUTH_SCHOLARSHIP_WAGE_PENCE])]
    private int $youthScholarshipWagePence = self::DEFAULT_YOUTH_SCHOLARSHIP_WAGE_PENCE;

    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    private int $smallSponsorMax = 0;

    /** Per-season income range for MEDIUM company sponsors (pence). Default: 0 */
    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    private int $mediumSponsorMin = 0;

    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    private int $mediumSponsorMax = 0;

    /** Per-season income range for LARGE company sponsors (pence). Default: 0 */
    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    private int $largeSponsorMin = 0;

    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    private int $largeSponsorMax = 0;

    /**
     * % reduction per finishing position for leaguePositionPot distribution.
     * e.g. 5 = each position gets 5% less than the one above. Default: 5
     */
    #[ORM\Column(type: 'smallint', options: ['default' => 5])]
    private int $leaguePositionDecreasePercent = 5;

    public function getYouthScholarshipWagePence(): int { return $this->youthScholarshipWagePence; }
    /** Floored at 0: a negative wage would pay the club to sign a child. */
    public function setYouthScholarshipWagePence(int $v): static { $this->youthScholarshipWagePence = max(0, $v); return $this; }

    public function getSmallSponsorMin(): int { return $this->smallSponsorMin; }
    public function setSmallSponsorMin(int $v): static { $this->smallSponsorMin = $v; return $this; }

    public function getSmallSponsorMax(): int { return $this->smallSponsorMax; }
    public function setSmallSponsorMax(int $v): static { $this->smallSponsorMax = $v; return $this; }

    public function getMediumSponsorMin(): int { return $this->mediumSponsorMin; }
    public function setMediumSponsorMin(int $v): static { $this->mediumSponsorMin = $v; return $this; }

    public function getMediumSponsorMax(): int { return $this->mediumSponsorMax; }
    public function setMediumSponsorMax(int $v): static { $this->mediumSponsorMax = $v; return $this; }

    public function getLargeSponsorMin(): int { return $this->largeSponsorMin; }
    public function setLargeSponsorMin(int $v): static { $this->largeSponsorMin = $v; return $this; }

    public function getLargeSponsorMax(): int { return $this->largeSponsorMax; }
    public function setLargeSponsorMax(int $v): static { $this->largeSponsorMax = $v; return $this; }

    public function getLeaguePositionDecreasePercent(): int { return $this->leaguePositionDecreasePercent; }
    public function setLeaguePositionDecreasePercent(int $v): static { $this->leaguePositionDecreasePercent = $v; return $this; }

    /**
     * The GLOBAL parachute schedule, used by any league with no override of its own.
     *
     * The other half of `League::$parachute`'s `league ?? gameConfig` resolution, and served
     * through exactly the same verbatim passthrough — the backend stores it, picks which one
     * applies, and publishes it without reading inside. The reasoning is on that property.
     *
     * SHIPS AS NULL, WHICH IS THE INERT STATE. A league with no override and no global default
     * publishes `parachute: null`, so an old build sees a key it does not read and a new build
     * sees "no parachute scheme configured" — not an empty one it might try to pay out.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $leagueParachute = null;

    /** @return array<string, mixed>|null */
    public function getLeagueParachute(): ?array { return $this->leagueParachute; }

    /** @param array<string, mixed>|null $v */
    public function setLeagueParachute(?array $v): static
    {
        // `[]` to null, same reasoning as League::setParachute(): an empty schedule and "no
        // schedule" are indistinguishable, and only one of them is a thing to author.
        $this->leagueParachute = ($v === null || $v === []) ? null : $v;

        return $this;
    }

    // ── Financial Penalties ───────────────────────────────────────────────────

    /**
     * JSON array of deficit tiers for points deduction at season end.
     * Each tier: { "deficitMin": int, "deficitMax": int|null, "points": int }
     * deficitMin/Max in pence. deficitMax null = no upper bound.
     * Evaluated in order — first matching tier wins.
     * Default: 3 tiers (small/medium/large deficit)
     */
    #[ORM\Column(type: 'json')]
    private array $bankruptcyDeductionTiers = [
        ['deficitMin' => 1,       'deficitMax' => 200000,  'points' => 3],
        ['deficitMin' => 200001,  'deficitMax' => 500000,  'points' => 6],
        ['deficitMin' => 500001,  'deficitMax' => null,    'points' => 10],
    ];

    /**
     * Whether points deductions are enabled. Set to false to disable
     * the mechanic entirely without removing config.
     * Default: true
     */
    #[ORM\Column(type: 'boolean')]
    private bool $bankruptcyDeductionsEnabled = true;

    /**
     * Game over: with the club balance below zero and fan morale (0-100) below this, the app warns
     * on Advance that the club will be liquidated; confirming ends the save. Default: 30
     */
    #[ORM\Column(type: 'integer', options: ['default' => 30])]
    private int $gameOverFanMoraleThreshold = 30;

    /**
     * Days a liquidated club is kept before app:clubs:purge-liquidated deletes it. Default: 30
     */
    #[ORM\Column(type: 'integer', options: ['default' => 30])]
    private int $liquidatedClubDeleteAfterDays = 30;

    /**
     * Days without a sync after which an owned plot is sold back to the game automatically
     * (app:plots:dormancy-reclaim), paying what a sell-back pays. Warnings go out 7 days and 1
     * day before. Default: 30
     */
    #[ORM\Column(type: 'integer', options: ['default' => 30])]
    private int $plotDormancyReclaimDays = 30;

    /**
     * Inactive account cleanup (app:users:prune-inactive): 'off', 'dry_run' or 'live'.
     * Deletes ONLY in 'live' AND when the command is given --live; the nightly cron passes
     * --live, so this switch is the per-environment control (dev and prod have separate DBs).
     * Default: off
     */
    #[ORM\Column(length: 10, options: ['default' => 'off'])]
    private string $inactiveAccountPruneMode = 'off';

    /** Days an account must be both old and unseen before it is warned. Minimum 30. Default: 90 */
    #[ORM\Column(type: 'integer', options: ['default' => 90])]
    private int $inactiveAccountPruneDays = 90;

    /** Days between the warning email and deletion. Minimum 1. Default: 14 */
    #[ORM\Column(type: 'integer', options: ['default' => 14])]
    private int $inactiveAccountPruneWarningDays = 14;

    /** Most warnings sent, and most accounts deleted, in one run. Default: 50 */
    #[ORM\Column(type: 'integer', options: ['default' => 50])]
    private int $inactiveAccountPruneMaxPerRun = 50;

    /** Emails (one per line or comma separated) that are never warned or deleted. */
    #[ORM\Column(type: 'text', options: ['default' => ''])]
    private string $inactiveAccountPruneProtectedEmails = '';

    /**
     * The deficit ladder expressed in WEEKS OF THE CLUB'S OWN WAGE BILL. Null = app default.
     *
     * ── WHY A SECOND LADDER RATHER THAN FIXING THE FIRST ──────────────────────────────────
     *
     * `bankruptcyDeductionTiers` below is flat pence. Wages scale by country, by tier, by
     * inflation and by the wage model; the thresholds do not, so the moment any of those moves
     * the two decouple and nothing announces it. Measured against the authored England ladder,
     * the entire five-rung ladder is traversed in **0.01 weeks** of unpaid wages at tier 1 —
     * the mechanic is not "a graduated penalty", it is "any deficit at all = maximum penalty".
     *
     * Weeks survive all four of those moves without re-authoring, because each one moves the
     * numerator and the denominator together. `npcSolvencyThresholds` already works this way
     * and is the template.
     *
     * ── WHY THE BACKEND CANNOT SIMPLY COMPUTE IT ──────────────────────────────────────────
     *
     * It does not know a club's wage bill — the roster lives on the device, which is the same
     * reason `POST /api/club/fund`'s projection is "half a projection, honestly labelled". The
     * app knows it exactly. Weeks-of-wages is therefore the one unit **both sides can agree on
     * without the backend needing data it does not have**, and it is a sentence a player
     * understands: *"you are three weeks' wages in the red."*
     *
     * ── SHIPS AS NULL, AND NULL IS LOAD-BEARING ───────────────────────────────────────────
     *
     * The app carries this ladder as a built-in constant. **Null means "use yours"**, so an
     * unauthored backend changes nothing — and `[]` collapses to null for the same reason
     * `leagueParachute` does: an empty ladder and "no ladder" are indistinguishable, and only
     * one of them is a thing somebody authors. A `[]` that survived would switch the mechanic
     * off entirely while looking like configuration.
     *
     * ── THE ROW CONTRACT IS CONTIGUOUS, NOT MERELY NON-OVERLAPPING ────────────────────────
     *
     * `weeksMin` of each row equals `weeksMax` of the one before it, so the upper bound reads
     * as exclusive and every deficit lands in exactly one row. That is stronger than "they do
     * not overlap" and it is what makes the first-match-wins question on the pence ladder stop
     * mattering here. `normaliseDeductionWeeks()` enforces it; the gate reports what it cannot.
     *
     * @var list<array{weeksMin: int, weeksMax: int|null, points: int}>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $bankruptcyDeductionWeeks = null;

    /** @return list<array{weeksMin: int, weeksMax: int|null, points: int}>|null */
    public function getBankruptcyDeductionWeeks(): ?array { return $this->bankruptcyDeductionWeeks; }

    /** @param array<array-key, mixed>|null $v */
    public function setBankruptcyDeductionWeeks(?array $v): static
    {
        if ($v === null || $v === []) {
            $this->bankruptcyDeductionWeeks = null;

            return $this;
        }

        $rows = self::normaliseDeductionWeeks($v);

        // Everything dropped as malformed is the same answer as nothing authored. Returning []
        // here would publish an empty ladder, which the app would read as a real one.
        $this->bankruptcyDeductionWeeks = $rows === [] ? null : $rows;

        return $this;
    }

    /**
     * Coerces a submitted weeks ladder into a contiguous, ascending one.
     *
     * HAND-EDITED JSON IS THE INPUT, so every step here is a state an operator can actually
     * produce, not a hypothetical: a transposed pair, a row out of order, a duplicate bound, a
     * second unbounded row, a string where an int belongs, a key typo.
     *
     * DROPS RATHER THAN THROWS, the same trade `setEconomyStaffRoleBandsPence()` makes: a
     * malformed row must not take the whole ladder — or a season transition — down with it.
     *
     * MUST BE IDEMPOTENT. `ConfigImportExportCoverageTest::testDefaultsRoundTripUnchanged`
     * exports, re-imports and re-exports; a normaliser that kept moving would fail it. Running
     * this on its own output is a no-op by construction, because the output is already sorted,
     * contiguous and single-unbounded.
     *
     * @param  array<array-key, mixed> $values
     * @return list<array{weeksMin: int, weeksMax: int|null, points: int}>
     */
    private static function normaliseDeductionWeeks(array $values): array
    {
        $rows = [];

        foreach ($values as $row) {
            if (!is_array($row) || !isset($row['weeksMin']) || !is_numeric($row['weeksMin'])) {
                continue;
            }

            $min = max(0, (int) $row['weeksMin']);
            $max = array_key_exists('weeksMax', $row) && is_numeric($row['weeksMax'])
                ? max(0, (int) $row['weeksMax'])
                : null;

            // A transposed pair is a legitimate state of a hand-edited column — same reasoning
            // as the staff role bands. An equal pair is an empty window, so it is dropped.
            if ($max !== null) {
                [$min, $max] = [min($min, $max), max($min, $max)];

                if ($min === $max) {
                    continue;
                }
            }

            $rows[] = [
                'weeksMin' => $min,
                'weeksMax' => $max,
                'points'   => isset($row['points']) && is_numeric($row['points']) ? max(0, (int) $row['points']) : 0,
            ];
        }

        if ($rows === []) {
            return [];
        }

        // Unbounded rows last, then ascending. usort is not stable across equal keys in a way
        // worth relying on, so the unbounded flag is folded into the comparison rather than
        // left to a second pass.
        usort($rows, static function (array $a, array $b): int {
            if (($a['weeksMax'] === null) !== ($b['weeksMax'] === null)) {
                return $a['weeksMax'] === null ? 1 : -1;
            }

            return $a['weeksMin'] <=> $b['weeksMin'];
        });

        $out      = [];
        $previous = null;

        foreach ($rows as $row) {
            // One unbounded row, and it ends the ladder: anything behind it is unreachable
            // under any resolution rule, which is the defect the pence ladder already has.
            if ($previous !== null && $previous['weeksMax'] === null) {
                break;
            }

            // Contiguity. A row starting before the previous one ended is pulled forward; the
            // previous row's end is pushed back to meet it. Either way every week belongs to
            // exactly one row afterwards.
            if ($previous !== null) {
                $row['weeksMin'] = max($row['weeksMin'], $previous['weeksMin'] + 1);

                if ($row['weeksMax'] !== null && $row['weeksMax'] <= $row['weeksMin']) {
                    continue;
                }

                $out[count($out) - 1]['weeksMax'] = $row['weeksMin'];
            }

            $out[]    = $row;
            $previous = $row;
        }

        return $out;
    }

    /** @return array<array{deficitMin: int, deficitMax: int|null, points: int}> */
    public function getBankruptcyDeductionTiers(): array { return $this->bankruptcyDeductionTiers; }
    /** @param array<array{deficitMin: int, deficitMax: int|null, points: int}> $v */
    public function setBankruptcyDeductionTiers(array $v): static { $this->bankruptcyDeductionTiers = $v; return $this; }

    public function isBankruptcyDeductionsEnabled(): bool { return $this->bankruptcyDeductionsEnabled; }
    public function setBankruptcyDeductionsEnabled(bool $v): static { $this->bankruptcyDeductionsEnabled = $v; return $this; }

    public function getGameOverFanMoraleThreshold(): int { return $this->gameOverFanMoraleThreshold; }
    public function setGameOverFanMoraleThreshold(int $v): static { $this->gameOverFanMoraleThreshold = max(0, min(100, $v)); return $this; }

    public function getLiquidatedClubDeleteAfterDays(): int { return $this->liquidatedClubDeleteAfterDays; }
    public function setLiquidatedClubDeleteAfterDays(int $v): static { $this->liquidatedClubDeleteAfterDays = max(0, $v); return $this; }

    public const INACTIVE_PRUNE_MODES = ['off', 'dry_run', 'live'];

    public function getInactiveAccountPruneMode(): string { return $this->inactiveAccountPruneMode; }
    public function setInactiveAccountPruneMode(string $v): static
    {
        // Anything unrecognised falls back to off: a typo must never switch deletion on.
        $this->inactiveAccountPruneMode = in_array($v, self::INACTIVE_PRUNE_MODES, true) ? $v : 'off';
        return $this;
    }
    public function getInactiveAccountPruneDays(): int { return $this->inactiveAccountPruneDays; }
    public function setInactiveAccountPruneDays(int $v): static { $this->inactiveAccountPruneDays = max(30, $v); return $this; }
    public function getInactiveAccountPruneWarningDays(): int { return $this->inactiveAccountPruneWarningDays; }
    public function setInactiveAccountPruneWarningDays(int $v): static { $this->inactiveAccountPruneWarningDays = max(1, $v); return $this; }
    public function getInactiveAccountPruneMaxPerRun(): int { return $this->inactiveAccountPruneMaxPerRun; }
    public function setInactiveAccountPruneMaxPerRun(int $v): static { $this->inactiveAccountPruneMaxPerRun = max(0, $v); return $this; }
    public function getInactiveAccountPruneProtectedEmails(): string { return $this->inactiveAccountPruneProtectedEmails; }
    public function setInactiveAccountPruneProtectedEmails(string $v): static { $this->inactiveAccountPruneProtectedEmails = trim($v); return $this; }

    /** @return list<string> lower-cased */
    public function getInactiveAccountPruneProtectedEmailList(): array
    {
        $parts = preg_split('/[\s,;]+/', strtolower($this->inactiveAccountPruneProtectedEmails)) ?: [];

        return array_values(array_filter($parts, static fn (string $e): bool => $e !== ''));
    }

    public function getPlotDormancyReclaimDays(): int { return $this->plotDormancyReclaimDays; }
    /** At least 2 days, so the one-day warning always lands before the reclaim. */
    public function setPlotDormancyReclaimDays(int $v): static { $this->plotDormancyReclaimDays = max(2, $v); return $this; }

    // ── Sponsor & Investor Offer Probabilities ────────────────────────────

    /** Weekly probability of receiving a LOCAL-tier sponsor offer. Default: 0.30 */
    #[ORM\Column(type: 'float', options: ['default' => 0.30])]
    private float $sponsorProbabilityLocal = 0.30;

    /** Weekly probability of receiving a REGIONAL-tier sponsor offer. Default: 0.20 */
    #[ORM\Column(type: 'float', options: ['default' => 0.20])]
    private float $sponsorProbabilityRegional = 0.20;

    /** Weekly probability of receiving a NATIONAL-tier sponsor offer. Default: 0.10 */
    #[ORM\Column(type: 'float', options: ['default' => 0.10])]
    private float $sponsorProbabilityNational = 0.10;

    /** Weekly probability of receiving an ELITE-tier sponsor offer. Default: 0.05 */
    #[ORM\Column(type: 'float', options: ['default' => 0.05])]
    private float $sponsorProbabilityElite = 0.05;

    /** Weekly probability of receiving a LOCAL-tier investor offer. Default: 0.20 */
    #[ORM\Column(type: 'float', options: ['default' => 0.20])]
    private float $investorProbabilityLocal = 0.20;

    /** Weekly probability of receiving a REGIONAL-tier investor offer. Default: 0.12 */
    #[ORM\Column(type: 'float', options: ['default' => 0.12])]
    private float $investorProbabilityRegional = 0.12;

    /** Weekly probability of receiving a NATIONAL-tier investor offer. Default: 0.06 */
    #[ORM\Column(type: 'float', options: ['default' => 0.06])]
    private float $investorProbabilityNational = 0.06;

    /** Weekly probability of receiving an ELITE-tier investor offer. Default: 0.02 */
    #[ORM\Column(type: 'float', options: ['default' => 0.02])]
    private float $investorProbabilityElite = 0.02;

    public function getSponsorProbabilityLocal(): float { return $this->sponsorProbabilityLocal; }
    public function setSponsorProbabilityLocal(float $v): static { $this->sponsorProbabilityLocal = $v; return $this; }

    public function getSponsorProbabilityRegional(): float { return $this->sponsorProbabilityRegional; }
    public function setSponsorProbabilityRegional(float $v): static { $this->sponsorProbabilityRegional = $v; return $this; }

    public function getSponsorProbabilityNational(): float { return $this->sponsorProbabilityNational; }
    public function setSponsorProbabilityNational(float $v): static { $this->sponsorProbabilityNational = $v; return $this; }

    public function getSponsorProbabilityElite(): float { return $this->sponsorProbabilityElite; }
    public function setSponsorProbabilityElite(float $v): static { $this->sponsorProbabilityElite = $v; return $this; }

    public function getInvestorProbabilityLocal(): float { return $this->investorProbabilityLocal; }
    public function setInvestorProbabilityLocal(float $v): static { $this->investorProbabilityLocal = $v; return $this; }

    public function getInvestorProbabilityRegional(): float { return $this->investorProbabilityRegional; }
    public function setInvestorProbabilityRegional(float $v): static { $this->investorProbabilityRegional = $v; return $this; }

    public function getInvestorProbabilityNational(): float { return $this->investorProbabilityNational; }
    public function setInvestorProbabilityNational(float $v): static { $this->investorProbabilityNational = $v; return $this; }

    public function getInvestorProbabilityElite(): float { return $this->investorProbabilityElite; }
    public function setInvestorProbabilityElite(float $v): static { $this->investorProbabilityElite = $v; return $this; }

    // ── Sponsor & Investor Limits ─────────────────────────────────────────

    /**
     * Maximum active sponsor contracts per reputation tier.
     * Keys match ReputationTier string values.
     * Default: local=3, regional=5, national=7, elite=10
     */
    #[ORM\Column(type: 'json')]
    private array $maxSponsorsByTier = [
        'local'    => 5,
        'regional' => 5,
        'national' => 5,
        'elite'    => 5,
    ];

    /**
     * Maximum active investors per reputation tier.
     * Keys match ReputationTier string values.
     * Default: local=3, regional=5, national=7, elite=10
     */
    #[ORM\Column(type: 'json')]
    private array $maxInvestorsByTier = [
        'local'    => 2,
        'regional' => 2,
        'national' => 2,
        'elite'    => 3,
    ];

    public function getMaxSponsorsByTier(): array { return $this->maxSponsorsByTier; }
    public function setMaxSponsorsByTier(array $v): void { $this->maxSponsorsByTier = $v; }

    public function getMaxInvestorsByTier(): array { return $this->maxInvestorsByTier; }
    public function setMaxInvestorsByTier(array $v): void { $this->maxInvestorsByTier = $v; }

    // ── Staff Limits Per Club ─────────────────────────────────────────────

    /** Maximum coaches (StaffRole::COACH) allowed at a single club. Default: 15 */
    #[ORM\Column(type: 'smallint', options: ['default' => 15])]
    private int $maxCoachesPerClub = 15;

    /** Maximum managers (StaffRole::MANAGER) allowed at a single club. Default: 1 */
    #[ORM\Column(type: 'smallint', options: ['default' => 1])]
    private int $maxManagersPerClub = 1;

    /** Maximum directors of football (StaffRole::DIRECTOR_OF_FOOTBALL) allowed at a single club. Default: 1 */
    #[ORM\Column(type: 'smallint', options: ['default' => 1])]
    private int $maxDirectorsOfFootballPerClub = 1;

    /** Maximum facility managers (StaffRole::FACILITY_MANAGER) allowed at a single club. Default: 1 */
    #[ORM\Column(type: 'smallint', options: ['default' => 1])]
    private int $maxFacilityManagersPerClub = 1;

    /** Maximum chairmen (StaffRole::CHAIRMAN) allowed at a single club. Default: 1 */
    #[ORM\Column(type: 'smallint', options: ['default' => 1])]
    private int $maxChairmensPerClub = 1;

    /** Maximum scouts (Scout entity) allowed at a single club. Default: 3 */
    #[ORM\Column(type: 'smallint', options: ['default' => 3])]
    private int $maxScoutsPerClub = 3;

    /**
     * Minimum sign-on fee as a % of the overall contract offer value. Default: 0
     */
    #[ORM\Column(type: 'smallint', options: ['default' => 0, 'unsigned' => true])]
    private int $signOnFeePercentMin = 0;

    /**
     * Maximum sign-on fee as a % of the overall contract offer value. Default: 10
     */
    #[ORM\Column(type: 'smallint', options: ['default' => 10, 'unsigned' => true])]
    private int $signOnFeePercentMax = 10;

    public function getMaxCoachesPerClub(): int { return $this->maxCoachesPerClub; }
    public function setMaxCoachesPerClub(int $v): static { $this->maxCoachesPerClub = $v; return $this; }

    public function getMaxManagersPerClub(): int { return $this->maxManagersPerClub; }
    public function setMaxManagersPerClub(int $v): static { $this->maxManagersPerClub = $v; return $this; }

    public function getMaxDirectorsOfFootballPerClub(): int { return $this->maxDirectorsOfFootballPerClub; }
    public function setMaxDirectorsOfFootballPerClub(int $v): static { $this->maxDirectorsOfFootballPerClub = $v; return $this; }

    public function getMaxFacilityManagersPerClub(): int { return $this->maxFacilityManagersPerClub; }
    public function setMaxFacilityManagersPerClub(int $v): static { $this->maxFacilityManagersPerClub = $v; return $this; }

    public function getMaxChairmensPerClub(): int { return $this->maxChairmensPerClub; }
    public function setMaxChairmensPerClub(int $v): static { $this->maxChairmensPerClub = $v; return $this; }

    public function getMaxScoutsPerClub(): int { return $this->maxScoutsPerClub; }
    public function setMaxScoutsPerClub(int $v): static { $this->maxScoutsPerClub = $v; return $this; }

    public function getSignOnFeePercentMin(): int { return $this->signOnFeePercentMin; }
    public function setSignOnFeePercentMin(int $v): static { $this->signOnFeePercentMin = max(0, min(100, $v)); return $this; }

    public function getSignOnFeePercentMax(): int { return $this->signOnFeePercentMax; }
    public function setSignOnFeePercentMax(int $v): static { $this->signOnFeePercentMax = max(0, min(100, $v)); return $this; }

    // ── Facility Income ───────────────────────────────────────────────────

    /**
     * Percentage of a facility's matchday income that is also earned on non-match weeks.
     * Range 0–100. Default: 0
     */
    #[ORM\Column(type: 'smallint', options: ['default' => 0, 'unsigned' => true])]
    private int $nonMatchFacilityIncomePercent = 0;

    public function getNonMatchFacilityIncomePercent(): int { return $this->nonMatchFacilityIncomePercent; }
    public function setNonMatchFacilityIncomePercent(int $v): static { $this->nonMatchFacilityIncomePercent = max(0, min(100, $v)); return $this; }

    // ── Facility Construction ─────────────────────────────────────────────

    /**
     * Global multiplier applied to all facility construction times.
     * constructionWeeks = baseConstructionWeeks * level^decayBase * multiplier
     * Default: 1.0
     */
    #[ORM\Column(type: 'float')]
    private float $constructionTimeMultiplier = 1.0;

    /**
     * Probability (0.0–1.0) that a construction project encounters a
     * failure event during any given week.
     * Default: 0.05 (5%)
     */
    #[ORM\Column(type: 'float')]
    private float $facilityConstructionFailureChance = 0.05;

    /**
     * Minimum additional cost triggered by a construction failure, expressed as a
     * percentage of the total upgrade cost (e.g. 5.0 = 5% on top of the upgrade price).
     * Default: 5.0
     */
    #[ORM\Column(type: 'float')]
    private float $facilityConstructionFailureCostMin = 5.0;

    /**
     * Maximum additional cost triggered by a construction failure, expressed as a
     * percentage of the total upgrade cost (e.g. 20.0 = 20% on top of the upgrade price).
     * Default: 20.0
     */
    #[ORM\Column(type: 'float')]
    private float $facilityConstructionFailureCostMax = 20.0;

    /**
     * Minimum number of weeks added to construction time on failure.
     * Default: 2
     */
    #[ORM\Column(type: 'integer')]
    private int $facilityConstructionFailureTimeMin = 2;

    /**
     * Maximum number of weeks added to construction time on failure.
     * Default: 6
     */
    #[ORM\Column(type: 'integer')]
    private int $facilityConstructionFailureTimeMax = 6;

    public function getConstructionTimeMultiplier(): float { return $this->constructionTimeMultiplier; }
    public function setConstructionTimeMultiplier(float $v): static { $this->constructionTimeMultiplier = max(0.0, $v); return $this; }

    public function getFacilityConstructionFailureChance(): float { return $this->facilityConstructionFailureChance; }
    public function setFacilityConstructionFailureChance(float $v): static { $this->facilityConstructionFailureChance = max(0.0, $v); return $this; }

    public function getFacilityConstructionFailureCostMin(): float { return $this->facilityConstructionFailureCostMin; }
    public function setFacilityConstructionFailureCostMin(float $v): static { $this->facilityConstructionFailureCostMin = max(0.0, $v); return $this; }

    public function getFacilityConstructionFailureCostMax(): float { return $this->facilityConstructionFailureCostMax; }
    public function setFacilityConstructionFailureCostMax(float $v): static { $this->facilityConstructionFailureCostMax = max(0.0, $v); return $this; }

    public function getFacilityConstructionFailureTimeMin(): int { return $this->facilityConstructionFailureTimeMin; }
    public function setFacilityConstructionFailureTimeMin(int $v): static { $this->facilityConstructionFailureTimeMin = max(0, $v); return $this; }

    public function getFacilityConstructionFailureTimeMax(): int { return $this->facilityConstructionFailureTimeMax; }
    public function setFacilityConstructionFailureTimeMax(int $v): static { $this->facilityConstructionFailureTimeMax = max(0, $v); return $this; }

    // ── Playing Style Influence ───────────────────────────────────────────

    /**
     * Maps each playing style to the player attributes it emphasises during match simulation.
     * Keys: POSSESSION | DIRECT | COUNTER | HIGH_PRESS
     * Values: subset of [pace, technical, vision, power, stamina, heart]
     *
     * @var array<string, string[]>
     */
    #[ORM\Column(type: 'json')]
    private array $playingStyleInfluence = [
        'POSSESSION' => [],
        'DIRECT'     => [],
        'COUNTER'    => [],
        'HIGH_PRESS' => [],
    ];

    /** @return array<string, string[]> */
    public function getPlayingStyleInfluence(): array { return $this->playingStyleInfluence; }
    /** @param array<string, string[]> $v */
    public function setPlayingStyleInfluence(array $v): static { $this->playingStyleInfluence = $v; return $this; }

    // ── Player Retirement ─────────────────────────────────────────────────

    /** Minimum player age at which retirement becomes possible. Default: 16 */
    #[ORM\Column(type: 'smallint', options: ['default' => 16])]
    private int $retirementMinAge = 30;

    /** Maximum player age at which retirement is guaranteed. Default: 21 */
    #[ORM\Column(type: 'smallint', options: ['default' => 21])]
    private int $retirementMaxAge = 38;

    /**
     * Weekly probability that an eligible player (age >= retirementMinAge) retires.
     * Probability scales linearly from 0 at minAge to this value at maxAge. Default: 0.5
     */
    #[ORM\Column(type: 'float', options: ['default' => 0.5])]
    private float $retirementChance = 0.35;

    public function getRetirementMinAge(): int { return $this->retirementMinAge; }
    public function setRetirementMinAge(int $v): static { $this->retirementMinAge = $v; return $this; }

    public function getRetirementMaxAge(): int { return $this->retirementMaxAge; }
    public function setRetirementMaxAge(int $v): static { $this->retirementMaxAge = $v; return $this; }

    public function getRetirementChance(): float { return $this->retirementChance; }
    public function setRetirementChance(float $v): static { $this->retirementChance = max(0.0, min(1.0, $v)); return $this; }

    // ── Attendance Ranges ─────────────────────────────────────────────────

    /**
     * Attendance as a % of stadium capacity per reputation tier (0–100).
     * The engine picks a random value in [min, max] each matchday.
     */

    #[ORM\Column(type: 'smallint', options: ['default' => 10])]
    private int $attendanceLocalMin = 10;

    #[ORM\Column(type: 'smallint', options: ['default' => 30])]
    private int $attendanceLocalMax = 30;

    #[ORM\Column(type: 'smallint', options: ['default' => 30])]
    private int $attendanceRegionalMin = 30;

    #[ORM\Column(type: 'smallint', options: ['default' => 55])]
    private int $attendanceRegionalMax = 55;

    #[ORM\Column(type: 'smallint', options: ['default' => 55])]
    private int $attendanceNationalMin = 55;

    #[ORM\Column(type: 'smallint', options: ['default' => 80])]
    private int $attendanceNationalMax = 80;

    #[ORM\Column(type: 'smallint', options: ['default' => 80])]
    private int $attendanceEliteMin = 80;

    #[ORM\Column(type: 'smallint', options: ['default' => 100])]
    private int $attendanceEliteMax = 100;

    public function getAttendanceLocalMin(): int { return $this->attendanceLocalMin; }
    public function setAttendanceLocalMin(int $v): static { $this->attendanceLocalMin = max(0, min(100, $v)); return $this; }

    public function getAttendanceLocalMax(): int { return $this->attendanceLocalMax; }
    public function setAttendanceLocalMax(int $v): static { $this->attendanceLocalMax = max(0, min(100, $v)); return $this; }

    public function getAttendanceRegionalMin(): int { return $this->attendanceRegionalMin; }
    public function setAttendanceRegionalMin(int $v): static { $this->attendanceRegionalMin = max(0, min(100, $v)); return $this; }

    public function getAttendanceRegionalMax(): int { return $this->attendanceRegionalMax; }
    public function setAttendanceRegionalMax(int $v): static { $this->attendanceRegionalMax = max(0, min(100, $v)); return $this; }

    public function getAttendanceNationalMin(): int { return $this->attendanceNationalMin; }
    public function setAttendanceNationalMin(int $v): static { $this->attendanceNationalMin = max(0, min(100, $v)); return $this; }

    public function getAttendanceNationalMax(): int { return $this->attendanceNationalMax; }
    public function setAttendanceNationalMax(int $v): static { $this->attendanceNationalMax = max(0, min(100, $v)); return $this; }

    public function getAttendanceEliteMin(): int { return $this->attendanceEliteMin; }
    public function setAttendanceEliteMin(int $v): static { $this->attendanceEliteMin = max(0, min(100, $v)); return $this; }

    public function getAttendanceEliteMax(): int { return $this->attendanceEliteMax; }
    public function setAttendanceEliteMax(int $v): static { $this->attendanceEliteMax = max(0, min(100, $v)); return $this; }

    // ── App Links ─────────────────────────────────────────────────────────

    /** Google Play / APK download URL for the Android build. Nullable — omit button if empty. */
    #[ORM\Column(type: 'string', length: 500, nullable: true)]
    private ?string $androidDownloadUrl = null;

    /** App Store URL for the iOS build. Nullable — omit button if empty. */
    #[ORM\Column(type: 'string', length: 500, nullable: true)]
    private ?string $iosDownloadUrl = null;

    /** The live Google Play listing. The public site uses it whenever the admin link is blank. */
    public const ANDROID_STORE_URL = 'https://play.google.com/store/apps/details?id=com.buildmyclub';

    public function getAndroidDownloadUrl(): ?string { return $this->androidDownloadUrl; }
    public function setAndroidDownloadUrl(?string $v): static { $this->androidDownloadUrl = $v ?: null; return $this; }

    public function getIosDownloadUrl(): ?string { return $this->iosDownloadUrl; }
    public function setIosDownloadUrl(?string $v): static { $this->iosDownloadUrl = $v ?: null; return $this; }

    #[ORM\Column(nullable: true)]
    private ?string $facebookPageUrl = null;

    #[ORM\Column(nullable: true)]
    private ?string $xProfileUrl = null;

    /**
     * YouTube channel ID (the UC... form, not the @handle).
     *
     * YouTubeFeedService reads the public RSS feed at
     * /feeds/videos.xml?channel_id=..., which only accepts the UC form — resolve
     * a handle to its channel ID before pasting it here. Empty disables the
     * featured-video section on the landing page.
     */
    #[ORM\Column(type: 'string', length: 64, nullable: true, options: ['default' => 'UC_NapTnWVJf_XSDbiGbLMBA'])]
    private ?string $youtubeChannelId = 'UC_NapTnWVJf_XSDbiGbLMBA';

    public function getYoutubeChannelId(): ?string { return $this->youtubeChannelId; }
    public function setYoutubeChannelId(?string $v): static { $this->youtubeChannelId = $v ?: null; return $this; }

    public function getFacebookPageUrl(): ?string { return $this->facebookPageUrl; }
    public function setFacebookPageUrl(?string $v): static { $this->facebookPageUrl = $v ?: null; return $this; }

    public function getXProfileUrl(): ?string { return $this->xProfileUrl; }
    public function setXProfileUrl(?string $v): static { $this->xProfileUrl = $v ?: null; return $this; }

    /** Email address that receives beta access request notifications. */
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $betaRequestEmail = null;

    /** Google reCAPTCHA v2 site key (public — embedded in frontend HTML). */
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $recaptchaSiteKey = null;

    /** Google reCAPTCHA v2 secret key (private — used for server-side verification). */
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $recaptchaSecretKey = null;

    public function getBetaRequestEmail(): ?string { return $this->betaRequestEmail; }
    public function setBetaRequestEmail(?string $v): static { $this->betaRequestEmail = $v ?: null; return $this; }

    public function getRecaptchaSiteKey(): ?string { return $this->recaptchaSiteKey; }
    public function setRecaptchaSiteKey(?string $v): static { $this->recaptchaSiteKey = $v ?: null; return $this; }

    public function getRecaptchaSecretKey(): ?string { return $this->recaptchaSecretKey; }
    public function setRecaptchaSecretKey(?string $v): static { $this->recaptchaSecretKey = $v ?: null; return $this; }

    // ── Economy model ─────────────────────────────────────────────────────
    //
    // EVERY DEFAULT IN THIS BLOCK MEANS "BEHAVE EXACTLY AS BEFORE". The wage model is `legacy`,
    // every tier factor is parity, and the inflation rate is zero, so applying the migration
    // that adds these columns cannot change a single generated figure. That is the same
    // compatibility mechanism `starter_config.max_enrichment_requests_per_user` uses
    // (0 = unlimited), and for the same reason: the backend ships ahead of the app, so a new
    // knob has to arrive switched off and be turned on deliberately, per country, by an
    // operator looking at a calibration preview.
    //
    // THE EXCEPTION IS `economyBaselineTurnoverPence`, WHICH SHIPS AS ZEROS AND IS NOT A
    // USABLE CONFIGURATION. Zero turnover makes the turnover model undefined rather than
    // harmless, so EconomyScaleResolver refuses it instead of dividing by it. That is
    // deliberate: an unset turnover table must not silently resolve to free players, and the
    // only way to reach the turnover model is to author the table first.

    /** Which formula prices generated wages. Ships as LEGACY — see the enum. */
    #[ORM\Column(type: 'string', length: 16, enumType: EconomyWageModel::class, options: ['default' => 'legacy'])]
    private EconomyWageModel $economyWageModel = EconomyWageModel::LEGACY;

    /**
     * Per-tier economic scale in basis points, index 0 = tier 1. 10000 = parity.
     *
     * The TIER half of the country x tier chain, where `country_profile.economy_factor_bp` is
     * the country half. Separate from `economyBaselineTurnoverPence` because they answer
     * different questions: turnover says what a division is worth in money, this says how the
     * non-wage figures derived from it (the fines, floors and caps Pyramid Investigations will
     * later express the same way) step between tiers. The season-investment ceiling no longer
     * reads it except as a fallback while the turnover table is unauthored — it steps by
     * turnover share instead (owner ruling 2026-11-27).
     *
     * RAW ROW INDEXING: tier t reads index t-1, with no stretching for a shallow pyramid. A
     * 4-tier country uses rows 1-4. See getNpcClubBalanceRangeForTier(), which this convention
     * was aligned to.
     *
     * @var list<int>
     */
    #[ORM\Column(type: 'json')]
    private array $economyTierFactorsBp = [10000, 10000, 10000, 10000, 10000, 10000, 10000, 10000];

    /**
     * Baseline-year season turnover per tier in PENCE, index 0 = tier 1, for the baseline country.
     *
     * A CONFIGURED NUMBER, NOT A MEASUREMENT. It is deliberately not derived from live club
     * revenue: the backend is a data pool and has no revenue to read (the device owns a club's
     * money), and a wage anchored to live revenue would drift with every sync. This is the
     * fixed post the wage scale is nailed to, in base-year terms, and the app applies inflation
     * to anything it derives from it.
     *
     * SHIPS AS ZEROS, which is an unauthored table rather than a free world — see the block
     * comment above.
     *
     * @var list<int>
     */
    #[ORM\Column(type: 'json')]
    private array $economyBaselineTurnoverPence = [0, 0, 0, 0, 0, 0, 0, 0];

    /** Share of a tier's baseline turnover that goes on wages, in basis points. 6000 = 60%. */
    #[ORM\Column(type: 'integer', options: ['default' => 6000])]
    private int $economyWageToTurnoverRatioBp = 6000;

    /**
     * Exponent of the ability curve, in basis points. 25000 = 2.5.
     *
     * BASIS POINTS FOR AN EXPONENT LOOKS ODD AND IS STILL RIGHT. It keeps the admin form and
     * the config export dealing in integers like every other figure in this block, and the one
     * place it becomes a float is the single pow() inside EconomyScaleResolver, which is also
     * the only place the chain rounds. A float column would put a second rounding step in the
     * middle of an otherwise exact integer chain.
     */
    #[ORM\Column(type: 'integer', options: ['default' => 25000])]
    private int $economyWageCurveExponentBp = 25000;

    /** Share of the wage budget taken by staff rather than players, in basis points. 2500 = 25%. */
    #[ORM\Column(type: 'integer', options: ['default' => 2500])]
    private int $economyStaffWageShareBp = 2500;

    /**
     * Weeks a season pays wages for.
     *
     * 46, BECAUSE THE APP IS THE PAYER. The reference-squad calibration only means anything if
     * the number of weeks the server divides by is the number of weeks the device actually
     * charges for, and the device's paid season is 46 weeks.
     *
     * The backend has no financial year of its own: the server-side year-end processing that
     * ran on a 52-week year was removed 2026-11-25, so this is the only season length the
     * server prices against.
     */
    #[ORM\Column(type: 'smallint', options: ['default' => 46])]
    private int $economyWeeksPerSeason = 46;

    /**
     * How far a club's reputation moves a wage either side of its tier's scale, in basis points.
     *
     * SHIPS AT 0, so the modifier is a flat 1.0 and a tier's wage depends on ability alone.
     * The calibration is derived at modifier 1.0, so a non-zero spread REDISTRIBUTES a tier's
     * wage bill between its clubs rather than inflating it — worth stating, because the
     * obvious reading of "reputation raises wages" is that the bill goes up.
     */
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $economyReputationSpreadBp = 0;

    /**
     * Inflation per season in basis points. SHIPS AT 0.
     *
     * THE BACKEND HOLDS THE RATE AND NOTHING ELSE. It is never applied to a generated row, a
     * stored value, or a world pack — the pack cache is keyed (country, tier) with no season
     * dimension, so baking an index into pack content would make a pack silently wrong for
     * every save at a different season. Every money figure the backend publishes is base-year,
     * and the app applies the index.
     *
     * The one server-side use is the season-investment ceiling, which has to be checked against
     * the season the claim is for. See EconomyScaleResolver::inflationIndexBp().
     *
     * Every change is also appended to inflation_rate_history, because a rate is the one
     * economy figure whose PAST values stay meaningful after it is changed.
     */
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $inflationRatePerSeasonBp = 0;

    /**
     * The BASE one-season owner investment ceiling, in pence, before country and tier scaling.
     *
     * SHIPS AT 0, WHICH MAKES THE WHOLE FEATURE UNREACHABLE. A ceiling of zero means every
     * investment is above it, so `POST /api/club/season-investment` refuses with 422 and the
     * two new error codes are unreachable until an operator authors a figure. That is the same
     * compatibility mechanism `max_enrichment_requests_per_user` uses in reverse: a new limit
     * arrives in the position that changes nothing, and turning it on is a form.
     *
     * THE BASE IS THE TIER 1 MAXIMUM (owner ruling 2026-11-27). The resolved ceiling is
     * `base x countryFactor x (turnover[tier] / turnover[1]) x inflationIndex(season)` —
     * see EconomyScaleResolver::seasonInvestmentCeilingPence(). Base-year pence; the index is
     * the one place the backend applies inflation itself, because a ceiling has to be checked
     * against the season being claimed for.
     */
    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    private int $economySeasonInvestmentBasePence = 0;

    /**
     * Owner season investment share of the tier 1 ceiling, per tier, in PARTS PER MILLION.
     * Index 0 = tier 1; 1000000 = the full base. Courtney, 2026-11-28: the turnover-share
     * decay was too steep (tier 8 got 0.06% of tier 1), so owner investment gets its own
     * tunable curve, independent of the turnover table.
     *
     * A NULL ROW FOLLOWS TURNOVER. Each row that is null (blank in the admin) keeps the
     * previous rule, `turnover[tier] / turnover[1]` (or the tier factor while turnover is
     * unauthored), so this column ships as all nulls and deploying it changes nothing. A row
     * above 1000000 is capped there: the base is the tier 1 MAXIMUM by ruling.
     *
     * Same raw row indexing as the tier factors: tier t reads index t-1, after clamping the
     * tier to the country's own depth. See EconomyScaleResolver::seasonInvestmentTierSharePpm().
     *
     * @var list<int|null>
     */
    #[ORM\Column(type: 'json', options: ['default' => '[null,null,null,null,null,null,null,null]'])]
    private array $economySeasonInvestmentTierSharePpm = [null, null, null, null, null, null, null, null];

    /**
     * Ceiling on a youth scholarship, as a share of the tier's WORST first-team wage. 5000 = 50%.
     *
     * ── THE DEFECT THIS FIXES ─────────────────────────────────────────────────────────────
     *
     * `youthScholarshipWagePence` is a FLAT £250/week, and the turnover model makes an average
     * England tier-8 first-team wage about £127/week. So a thirteen-year-old scholar was set to
     * out-earn an average first-team player by nearly 2x, and at tier 7 by half. The legacy
     * model never inverts (tier 8 averages ~£480 there), so this is a consequence of the
     * overhaul rather than a pre-existing bug — found by the step-8 threshold review.
     *
     * ── WHY A CAP AND NOT A REPLACEMENT ───────────────────────────────────────────────────
     *
     * The flat figure is right at tiers 1-6 and wrong at 7-8. Expressing the whole scholarship
     * as a share of the band would have re-priced every tier to fix two of them, and thrown
     * away a hand-authored number that works. A cap changes only the tiers where the flat
     * figure is implausible and leaves an operator's intent intact everywhere else:
     *
     *     scholarship = min(youthScholarshipWagePence, bottomOfBandWage x capBp)
     *
     * ── ANCHORED TO THE TIER AVERAGE, AND THIS WAS CHANGED ────────────────────────────────
     *
     * It was first written against the WORST first-team wage, on the reasoning that a scholar
     * must cost less than the cheapest professional at the club. Measuring the real ladder
     * killed that: England tier 8's cheapest professional earns **£12.84/week**, because
     * ability 2 at the bottom of a 2-7 band through a 2.5 exponent is a rounding error. Half
     * of that is £6.42, so the rule did not produce "cheaper than a professional" at the
     * bottom — it produced a scholar who is free, which `youthScholarshipPence()` then had to
     * floor at 1p to keep meaningful.
     *
     * So the anchor is the tier's AVERAGE first-team wage, which is also the comparison the
     * gate command actually reports ("MORE than an average first-team wage"). The invariant is
     * now sayable in one line: **a scholar never earns more than `capBp` of an average
     * professional at their tier.** At tier 8 that is £63.47 rather than £6.42.
     *
     * The cost of the change, stated rather than buried: at a tier whose band is as wide as
     * tier 8's, a scholarship can exceed the single cheapest professional's wage. That is
     * accepted, because £12.84/week is an artefact of the ability curve rather than a wage
     * anybody authored — and it is logged as its own finding in
     * `docs/economy-threshold-review.md`, not papered over here.
     *
     * Safe to redefine rather than add a second column: the cap is gated on `turnover`, which
     * is off on every deployed box, so it has never applied to a published figure.
     *
     * ── WHY A NON-ZERO DEFAULT IS STILL INERT ─────────────────────────────────────────────
     *
     * 50% rather than the usual zero-means-off, and it is still a provable no-op today: the cap
     * is computed from the TURNOVER model's band wage, and under `legacy` — or with the
     * turnover table unauthored, which is the shipped state — there is no band wage to cap
     * against, so the flat figure stands untouched.
     *
     * That is better than shipping it off: a cap that has to be remembered at flip time is a
     * cap that gets forgotten, and the whole point is that the inversion cannot reach a player.
     * Zero here still means "no cap", for an operator who wants the flat figure whatever
     * happens.
     */
    #[ORM\Column(type: 'integer', options: ['default' => 5000])]
    private int $economyYouthScholarshipCapBp = 5000;

    public function getEconomyYouthScholarshipCapBp(): int { return $this->economyYouthScholarshipCapBp; }

    /** Floored at 0 ("no cap") and capped at 10000: a scholar paid MORE than a professional is the defect. */
    public function setEconomyYouthScholarshipCapBp(int $v): static
    {
        $this->economyYouthScholarshipCapBp = max(0, min(10000, $v));

        return $this;
    }

    /**
     * What a youth scholar costs at TIER 1, in pence per week. 0 = off (the flat figure stands).
     *
     * ── WHY A FLAT SCHOLARSHIP IS WRONG IN BOTH DIRECTIONS ────────────────────────────────
     *
     * The cap above fixed the end that was visibly broken — a tier-8 scholar out-earning a
     * professional — and left the other end alone, on the docblock's claim that "the flat
     * figure is right at tiers 1-6". Measuring it showed that claim was about plausibility,
     * not proportion. Against the authored England ladder, £250/week is **0.19% of an average
     * tier-1 first-team wage**: not a cheap academy, a rounding error. A single absolute
     * figure cannot be right at both ends of a ladder that spans 1,047x.
     *
     * ── ONE KNOB, NOT A TABLE ─────────────────────────────────────────────────────────────
     *
     * An operator authors what a scholar costs at the TOP, and every lower tier follows the
     * wage ladder in the same proportion:
     *
     *     scholarship(tier) = anchor x averageWage(tier) / averageWage(1)
     *
     * Not an eight-row table, because the per-tier shape is already expressed by the turnover
     * ladder and authoring it twice invites the two to disagree — the same reason sponsorship
     * takes the country factor but not the tier factor. And not scaled by `S_tier`, which
     * carries almost none of the spread (1.72x against the wage ladder's 1,047x) and would put
     * a tier-8 scholar on £687 against an average professional's £100 — 6.9x worse than the
     * defect being fixed. Measured, not reasoned about.
     *
     * ── IT NEEDS A FLOOR, WHICH IS THE WHOLE REASON THE PAIR EXISTS ───────────────────────
     *
     * A pure proportion is as broken at the bottom as a flat figure is at the top: anchored at
     * £1,500, tier 7 comes out at £4.08 and tier 8 at £1.13. Free is a different mechanic from
     * cheap, so `economyYouthScholarshipFloorPence` holds the bottom up and the cap above
     * still bounds the top. See that column for the resulting ladder.
     *
     * Zero-means-off, so this ships inert and an operator opts in — unlike the cap, which is
     * a safety rail and therefore defaults on.
     */
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $economyYouthScholarshipTier1Pence = 0;

    public function getEconomyYouthScholarshipTier1Pence(): int { return $this->economyYouthScholarshipTier1Pence; }

    /** Floored at 0, which means "off" — fall back to the flat figure and its cap. */
    public function setEconomyYouthScholarshipTier1Pence(int $v): static
    {
        $this->economyYouthScholarshipTier1Pence = max(0, $v);

        return $this;
    }

    /**
     * The least a youth scholar can cost per week, in pence. 0 = no floor.
     *
     * Only reachable through the anchored ladder above, and the reason that ladder is usable at
     * all. Measured against the authored England table, with the anchor at £1,500 and this at
     * £25:
     *
     *     tier   scholarship   % of an average professional at that tier
     *     1      £1,500.00     1.1%
     *     2      £554.79       1.1%
     *     3      £187.14       1.1%
     *     4      £110.41       1.1%
     *     5      £45.12        1.1%
     *     6      £25.00        1.5%   <- floored
     *     7      £25.00        5.6%   <- floored
     *     8      £25.00        19.7%  <- floored
     *
     * Tiers 1-5 ride the proportion; 6-8 sit on the floor, which is what stops a scholarship
     * decaying into nothing where the wage ladder does. The cap is still the outer bound, so
     * raising this cannot produce a scholar who out-earns an average professional — it is
     * clamped, not merely defaulted.
     */
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $economyYouthScholarshipFloorPence = 0;

    public function getEconomyYouthScholarshipFloorPence(): int { return $this->economyYouthScholarshipFloorPence; }

    /** Floored at 0, which means "no floor". */
    public function setEconomyYouthScholarshipFloorPence(int $v): static
    {
        $this->economyYouthScholarshipFloorPence = max(0, $v);

        return $this;
    }

    /**
     * Per-tier sponsor bands, in pence per season. `[]` or a missing tier = use the flat columns.
     *
     * ── WHY PER TIER AT ALL ───────────────────────────────────────────────────────────────
     *
     * The six flat `smallSponsorMin`-style columns are one band for every division, scaled only
     * by the country factor. A tier-8 club and a tier-1 club in the same country therefore draw
     * sponsorship from an identical pot, and the only thing separating them is how many
     * sponsors their league has. That was tolerable while the whole economy was flat; against
     * a turnover ladder spanning 2,357x it is not.
     *
     * ── EIGHT AUTHORED ROWS, NOT A FACTOR ─────────────────────────────────────────────────
     *
     * Deliberately NOT `baseBand x tierFactor`, which would be fewer figures to author and is
     * what the wage chain does. The owner chose direct per-tier control, and the reason holds:
     * sponsorship is not a derivative of the wage ladder, it is a separate revenue line that an
     * operator tunes against matchday and TV. Tying it to `economyTierFactorsBp` would mean a
     * wage retune silently re-priced every sponsor in the world.
     *
     * The cost of that choice, stated: eight rows per country-independent table instead of one,
     * and nothing stops them being authored in a non-monotonic order. The gate reports it
     * rather than the setter forbidding it — a tier-6 cup run paying better than tier 5 might
     * be deliberate.
     *
     * ── THE COUNTRY FACTOR STILL APPLIES ON TOP ───────────────────────────────────────────
     *
     * These are base-year figures like everything else in this chain. `SponsorBandResolver`
     * scales whichever band it resolves — flat or per-tier — by the country factor afterwards,
     * so a per-tier table does not have to be re-authored per country.
     *
     * Shape: `{"1": {"small": [min, max], "medium": [...], "large": [...]}, ...}`.
     *
     * KEYS ARE INTS IN PHP AND OBJECT KEYS IN JSON. PHP coerces a numeric string array key to
     * an integer, so `['3' => ...]` is `[3 => ...]` and the setter cannot prevent it. It still
     * encodes as a JSON object rather than a list because the keys start at 1, never 0 — which
     * is also why tier 0 is dropped rather than clamped: a 0 key would make the whole table
     * encode as an array and change the published shape.
     *
     * @var array<int, array<string, array{0:int, 1:int}>>
     */
    #[ORM\Column(type: 'json')]
    private array $economySponsorBandsPerTierPence = [];

    /** @return array<string, array<string, array{0:int, 1:int}>> */
    public function getEconomySponsorBandsPerTierPence(): array { return $this->economySponsorBandsPerTierPence; }

    /** @param array<array-key, mixed> $v */
    public function setEconomySponsorBandsPerTierPence(array $v): static
    {
        $out = [];

        foreach ($v as $tier => $row) {
            $t = (int) $tier;

            if ($t < 1 || $t > 8 || !is_array($row)) {
                continue;
            }

            $sizes = [];

            foreach (['small', 'medium', 'large'] as $size) {
                $band = $row[$size] ?? null;

                if (!is_array($band) || !isset($band[0], $band[1]) || !is_numeric($band[0]) || !is_numeric($band[1])) {
                    continue;
                }

                $lo = max(0, (int) $band[0]);
                $hi = max(0, (int) $band[1]);

                // Both halves are authored independently, so a transposed pair is a real state
                // of the row — normalised here exactly as bandFor() does on read.
                $sizes[$size] = [min($lo, $hi), max($lo, $hi)];
            }

            // A tier must carry all three sizes or none. A partial row would silently fall back
            // for one size and not the others, which is the hardest kind of band to debug.
            if (count($sizes) === 3) {
                $out[(string) $t] = $sizes;
            }
        }

        ksort($out, SORT_NUMERIC);

        $this->economySponsorBandsPerTierPence = $out;

        return $this;
    }

    /**
     * Base ticket price per tier, in pence. 0 = unset, use the app's own figure.
     *
     * NEW, WITH NO FLAT PREDECESSOR — the backend has never held a ticket price. The app
     * computes matchday income and will keep doing so; this exists so the price per division is
     * an operator figure rather than a constant compiled into a release, the same reason
     * `matchdayFoodUptakePercent` and `npcSolvencyThresholds` live here.
     *
     * PUBLISHED, NOT CONSUMED. Nothing server-side reads it. Scaling it per country is the
     * client's business too — it already receives `economyTierBaseline` for that.
     *
     * Zero-means-unset per tier rather than null for the whole list, so an operator can author
     * the divisions they care about and leave the rest to the app.
     *
     * @var list<int>
     */
    #[ORM\Column(type: 'json')]
    private array $economyTicketPricePerTierPence = [0, 0, 0, 0, 0, 0, 0, 0];

    /** @return list<int> */
    public function getEconomyTicketPricePerTierPence(): array { return $this->economyTicketPricePerTierPence; }

    /** @param array<array-key, mixed> $v */
    public function setEconomyTicketPricePerTierPence(array $v): static
    {
        $this->economyTicketPricePerTierPence = self::normaliseTierBpList($v, 0);

        return $this;
    }

    /**
     * Sponsor-band ratio per tier, in basis points of the TIER-1 band. 10000 = parity.
     *
     * ── WHY A RATIO TABLE WHEN `economySponsorBandsPerTierPence` ALREADY EXISTS ────────────
     *
     * The explicit per-tier table is eight rows x three sizes x two halves — 48 figures to
     * author before a pyramid is priced, and every one of them has to be re-derived by hand
     * when the tier-1 band moves. This is the same shape expressed as a tier-1 base (the six
     * flat columns) plus eight ratios: nine figures, and a retune of the base carries the
     * whole ladder with it.
     *
     * Both live. The explicit table stays the OVERRIDE — see `SponsorBandResolver::bandFor()`
     * for the resolution order — so a division somebody has already authored by hand keeps the
     * figures it was authored with, and the ratio prices everything else.
     *
     * ── DELIBERATELY NOT `economyTierFactorsBp` ───────────────────────────────────────────
     *
     * A separate table from the wage factors, for the reason
     * `economySponsorBandsPerTierPence` already states and
     * `SponsorBandResolverTest::testTheTierFactorIsDeliberatelyNOTApplied()` pins: sponsorship
     * is a revenue line an operator tunes against TV and matchday, not a derivative of the
     * wage ladder. Sharing the table would mean a wage retune silently re-priced every sponsor
     * in the world. The cost of keeping them apart is one more table to author; the cost of
     * sharing them is a change nobody can see coming.
     *
     * INDEX 0 IS TIER 1, so index 0 is the base and is 10000 by construction — a value other
     * than parity there scales the base against itself, which the gate reports rather than the
     * setter forbidding it (nothing here forbids a deliberate oddity).
     *
     * SHIPS AT PARITY, which is inert: every tier resolves the flat band exactly as it did
     * before this column existed.
     *
     * @var list<int>
     */
    #[ORM\Column(type: 'json')]
    private array $economySponsorTierRatioBp = [10000, 10000, 10000, 10000, 10000, 10000, 10000, 10000];

    /** @return list<int> */
    public function getEconomySponsorTierRatioBp(): array { return $this->economySponsorTierRatioBp; }

    /** @param array<array-key, mixed> $v */
    public function setEconomySponsorTierRatioBp(array $v): static
    {
        $this->economySponsorTierRatioBp = self::normaliseTierBpList($v, 10000);

        return $this;
    }

    /**
     * Ticket-price ratio per tier, in basis points of `economyTicketPriceTier1Pence`.
     *
     * The ticket half of the same idea, and the only way the lower divisions get a price at
     * all without authoring eight of them: one believable tier-1 gate price and a ladder down.
     *
     * SEPARATE FROM THE SPONSOR RATIOS, not one shared "tier shape". A ticket and a shirt
     * sponsor do not fall off at the same rate down a pyramid — a tier-8 crowd still pays a
     * recognisable fraction of a tier-1 gate price, while a tier-8 shirt is worth almost
     * nothing — and sharing one table would force a retune of one to re-price the other.
     *
     * INDEX 0 IS TIER 1 and is the base, as with the sponsor ratios. Parity everywhere is the
     * shipped state, and with a tier-1 base of 0 the whole ladder resolves to 0, which is
     * "unauthored, use your own figure" per `economyTicketPricePerTierPence`.
     *
     * @var list<int>
     */
    #[ORM\Column(type: 'json')]
    private array $economyTicketPriceTierRatioBp = [10000, 10000, 10000, 10000, 10000, 10000, 10000, 10000];

    /** @return list<int> */
    public function getEconomyTicketPriceTierRatioBp(): array { return $this->economyTicketPriceTierRatioBp; }

    /** @param array<array-key, mixed> $v */
    public function setEconomyTicketPriceTierRatioBp(array $v): static
    {
        $this->economyTicketPriceTierRatioBp = self::normaliseTierBpList($v, 10000);

        return $this;
    }

    /**
     * Tier-1 base ticket price, in BASE-YEAR pence. 0 = unauthored, and that is the shipped
     * state.
     *
     * The one authored figure the whole ticket ladder hangs off, held here rather than as
     * `economyTicketPricePerTierPence[0]` because the ratio table needs a base that is not
     * itself a resolved row — reading the base out of the override table would make clearing
     * tier 1 clear every tier.
     *
     * 0 PROPAGATES. `TicketPriceResolver` returns 0 for every tier while this is 0, whatever
     * the ratios say, so authoring a ladder before a base changes nothing — which is what
     * makes the ratio table safe to ship ahead of the figure.
     *
     * BASE-YEAR, like every money figure on this entity: the app compounds
     * `inflationRatePerSeasonBp` itself.
     */
    #[ORM\Column(type: 'bigint')]
    private int $economyTicketPriceTier1Pence = 0;

    public function getEconomyTicketPriceTier1Pence(): int { return $this->economyTicketPriceTier1Pence; }
    public function setEconomyTicketPriceTier1Pence(int $v): static { $this->economyTicketPriceTier1Pence = max(0, $v); return $this; }

    /**
     * Tier-1 base champion's prize, in BASE-YEAR pence. 0 = unauthored, and that is the
     * shipped state.
     *
     * Held here rather than as `leagueTierDefaults['1']['prizeMoney']` for exactly the reason
     * `economyTicketPriceTier1Pence` is held apart from `economyTicketPricePerTierPence[0]`:
     * the ratio table needs a base that is not itself a resolved row. The tier-defaults row is
     * what the bulk-apply screen WRITES ONTO LEAGUES, so reading the base out of it would mean
     * clearing tier 1's default silently unprices every division in the world, and authoring
     * tier 1's default would create an override on every tier-1 league as a side effect.
     *
     * 0 PROPAGATES. `LeaguePayoutResolver` returns null for every tier while this is 0,
     * whatever the ratios say — so the ratio ladder is safe to author before the base figure is
     * agreed, and the shipped state publishes exactly what it published before.
     *
     * BASE-YEAR, like every money figure here: the app compounds `inflationRatePerSeasonBp`.
     */
    #[ORM\Column(type: 'bigint')]
    private int $economyLeaguePrizeTier1Pence = 0;

    public function getEconomyLeaguePrizeTier1Pence(): int { return $this->economyLeaguePrizeTier1Pence; }
    public function setEconomyLeaguePrizeTier1Pence(int $v): static { $this->economyLeaguePrizeTier1Pence = max(0, $v); return $this; }

    /**
     * Tier-1 base FIRST-PLACE position amount, in BASE-YEAR pence. 0 = unauthored.
     *
     * The base of the position ladder, held apart from the tier-defaults row for the reason
     * `economyLeaguePrizeTier1Pence` gives. Note what this figure IS: not a pool, but what the
     * club finishing FIRST is paid. The division's whole position bill is this times the sum of
     * the taper multipliers — 5.5x at the authored 10% taper, for any league of 11 clubs or
     * more. So a change here moves five and a half times as much money as it looks like it does.
     */
    #[ORM\Column(type: 'bigint')]
    private int $economyLeaguePositionPotTier1Pence = 0;

    public function getEconomyLeaguePositionPotTier1Pence(): int { return $this->economyLeaguePositionPotTier1Pence; }
    public function setEconomyLeaguePositionPotTier1Pence(int $v): static { $this->economyLeaguePositionPotTier1Pence = max(0, $v); return $this; }

    /**
     * Champion prize ratio per tier, in PARTS PER MILLION of the tier-1 prize. 1000000 = parity.
     *
     * ── WHY THIS LADDER EXISTS ────────────────────────────────────────────────────────────
     *
     * `League::$prizeMoney` is a per-club figure sized as though it were a pool. Measured
     * against the turnover ladder authored on dev 2026-11-13, the EN ladder INVERTED at tier 3:
     * tier 1 paid its champion 0.2573x that tier's authored turnover, tier 7 paid 17.16x and
     * tier 8 paid 30.33x (£5,000,000 against £164,852). A tier-8 club therefore had more
     * financial reason to win its division than to be promoted out of it. The same figure was
     * cascaded byte-identically to all 24 eight-tier countries, so nothing about it was ever
     * country-specific either.
     *
     * This is the sponsor/ticket shape applied to the prize: one tier-1 base plus eight ratios,
     * so the ladder is nine figures rather than eight hand-derived absolutes per country.
     *
     * ── PARTS PER MILLION, NOT BASIS POINTS ───────────────────────────────────────────────
     *
     * This ladder is far steeper than the sponsor one, and bp cannot hold it. Tier 8 over
     * tier 1 is 424 ppm — 4.24 bp — so an integer bp table would store 4, a 5.7% error, and
     * ONE BP STEP WOULD BE 23.6% OF THE VALUE: the bottom of the ladder could not be nudged at
     * all. ppm gives a 0.236% step and keeps every row inside 0.036% of its target. (The
     * authored sponsor ratios bottom out at 96 bp, where bp is still fine — this ladder is 23x
     * steeper.)
     *
     * ── DELIBERATELY NOT `economyBaselineTurnoverPence`, AND NOT `economyTierFactorsBp` ────
     *
     * The proposed values were DERIVED from the turnover ladder once and then stand alone, for
     * the reason `economySponsorTierRatioBp` already gives: a later turnover or wage retune
     * must not silently re-price a prize. The cost is that re-authoring turnover means
     * re-deriving this table by hand — which `docs/deploy/economy-rollout.md` says in terms.
     *
     * SEPARATE FROM `economyPositionPotTierRatioPpm` even though the two ship with identical
     * values. A champion's prize and a league-wide placement pot are two design dials; one
     * shared column would mean retuning either one retuned both, and no reading of the data
     * would tell you that had happened.
     *
     * INDEX 0 IS TIER 1, so index 0 is the base and is 1000000 by construction — a value other
     * than parity there scales the base against itself, which the gate and the admin preview
     * report rather than the setter forbidding it.
     *
     * RAW ROW INDEXING: tier t reads index t-1, with no stretching for a shallow pyramid. A
     * 4-tier country uses rows 1-4 and never reads rows 5-8.
     *
     * SHIPS AT PARITY, which is inert: every tier resolves the tier-1 base exactly as the
     * cascaded column did before this table existed.
     *
     * @var list<int>
     */
    #[ORM\Column(type: 'json')]
    private array $economyPrizeTierRatioPpm = [1000000, 1000000, 1000000, 1000000, 1000000, 1000000, 1000000, 1000000];

    /** @return list<int> */
    public function getEconomyPrizeTierRatioPpm(): array { return $this->economyPrizeTierRatioPpm; }

    /** @param array<array-key, mixed> $v */
    public function setEconomyPrizeTierRatioPpm(array $v): static
    {
        $this->economyPrizeTierRatioPpm = self::normaliseTierBpList($v, self::TIER_RATIO_PPM_PARITY);

        return $this;
    }

    /**
     * Position-pot ratio per tier, in PARTS PER MILLION of the tier-1 pot. 1000000 = parity.
     *
     * `League::$leaguePositionPot` is read by the app as the FIRST-PLACE amount: a club
     * finishing position p is paid `pot x (1 - decreasePercent/100 x (p - 1))`, floored at 0.
     * At the authored 10% taper that pays the top half of the division and the league as a
     * whole is paid 5.5x the pot, whatever its size above 11 clubs.
     *
     * So this table is the steepest lever in the league economy, and it had the same inversion
     * as the prize: tier 8's pot was 12.13x its authored turnover (about £2.0m), which paid out
     * about £11m a year against £2,967,328 of combined authored turnover across 18 clubs.
     *
     * Parts per million and raw row indexing for the reasons `economyPrizeTierRatioPpm` gives
     * at length, and a SEPARATE table from it for the reason stated there.
     *
     * SHIPS AT PARITY, which is inert.
     *
     * @var list<int>
     */
    #[ORM\Column(type: 'json')]
    private array $economyPositionPotTierRatioPpm = [1000000, 1000000, 1000000, 1000000, 1000000, 1000000, 1000000, 1000000];

    /** @return list<int> */
    public function getEconomyPositionPotTierRatioPpm(): array { return $this->economyPositionPotTierRatioPpm; }

    /** @param array<array-key, mixed> $v */
    public function setEconomyPositionPotTierRatioPpm(array $v): static
    {
        $this->economyPositionPotTierRatioPpm = self::normaliseTierBpList($v, self::TIER_RATIO_PPM_PARITY);

        return $this;
    }

    public function getEconomySeasonInvestmentBasePence(): int { return $this->economySeasonInvestmentBasePence; }
    public function setEconomySeasonInvestmentBasePence(int $v): static { $this->economySeasonInvestmentBasePence = max(0, $v); return $this; }

    /** @return list<int|null> */
    public function getEconomySeasonInvestmentTierSharePpm(): array
    {
        $raw = array_values($this->economySeasonInvestmentTierSharePpm);
        $out = [];

        for ($i = 0; $i < 8; $i++) {
            $out[] = isset($raw[$i]) && is_numeric($raw[$i]) ? max(0, min(1_000_000, (int) $raw[$i])) : null;
        }

        return $out;
    }

    /** @param array<int|null> $v Read by index; null (or a non-number) = follow turnover for that tier. */
    public function setEconomySeasonInvestmentTierSharePpm(array $v): static
    {
        $out = [];

        for ($i = 0; $i < 8; $i++) {
            $out[] = isset($v[$i]) && is_numeric($v[$i]) ? max(0, min(1_000_000, (int) $v[$i])) : null;
        }

        $this->economySeasonInvestmentTierSharePpm = $out;

        return $this;
    }

    public function getEconomyWageModel(): EconomyWageModel { return $this->economyWageModel; }
    public function setEconomyWageModel(EconomyWageModel $v): static { $this->economyWageModel = $v; return $this; }

    /** @return list<int> */
    public function getEconomyTierFactorsBp(): array { return $this->economyTierFactorsBp; }
    /** @param list<int> $v */
    public function setEconomyTierFactorsBp(array $v): static { $this->economyTierFactorsBp = self::normaliseTierBpList($v, 10000); return $this; }

    /** @return list<int> */
    public function getEconomyBaselineTurnoverPence(): array { return $this->economyBaselineTurnoverPence; }
    /** @param list<int> $v */
    public function setEconomyBaselineTurnoverPence(array $v): static { $this->economyBaselineTurnoverPence = self::normaliseTierBpList($v, 0); return $this; }

    public function getEconomyWageToTurnoverRatioBp(): int { return $this->economyWageToTurnoverRatioBp; }
    public function setEconomyWageToTurnoverRatioBp(int $v): static { $this->economyWageToTurnoverRatioBp = max(0, $v); return $this; }

    public function getEconomyWageCurveExponentBp(): int { return $this->economyWageCurveExponentBp; }
    /** Floored at 1bp: a zero exponent makes every ability cost the same, which is not a curve. */
    public function setEconomyWageCurveExponentBp(int $v): static { $this->economyWageCurveExponentBp = max(1, $v); return $this; }

    public function getEconomyStaffWageShareBp(): int { return $this->economyStaffWageShareBp; }
    /** Capped below 10000: at 100% the player budget is zero and every player is free. */
    public function setEconomyStaffWageShareBp(int $v): static { $this->economyStaffWageShareBp = max(0, min(9999, $v)); return $this; }

    public function getEconomyWeeksPerSeason(): int { return $this->economyWeeksPerSeason; }
    public function setEconomyWeeksPerSeason(int $v): static { $this->economyWeeksPerSeason = max(1, min(104, $v)); return $this; }

    public function getEconomyReputationSpreadBp(): int { return $this->economyReputationSpreadBp; }
    public function setEconomyReputationSpreadBp(int $v): static { $this->economyReputationSpreadBp = max(0, $v); return $this; }

    /**
     * What share of a matchday crowd buys food, as a whole percent.
     *
     * PUBLISHED, NOT CONSUMED HERE. The backend has no matchday — the device simulates the
     * game and takes the income — so this is a constant the app reads, in the same family as
     * `capacityCalculation` and `seasonTicketHolderPercent`. It lives on the backend so an
     * operator can retune matchday revenue without an app release, which is the whole point
     * of `/api/game-config`.
     */
    #[ORM\Column(type: 'smallint', options: ['default' => 35])]
    private int $matchdayFoodUptakePercent = 35;

    /**
     * The three week-counts at which an insolvent NPC club escalates: `[warn, crisis, folded]`.
     *
     * A LIST, NOT THREE COLUMNS, because the app walks it as an ordered ladder and a fourth
     * rung is a config change rather than a migration. Weeks in deficit, not money — which is
     * what keeps it insulated from the scaling problem the absolute-pence thresholds have
     * (see `bankruptcyDeductionTiers`, reviewed in step 8 of this work).
     *
     * @var list<int>
     */
    #[ORM\Column(type: 'json')]
    private array $npcSolvencyThresholds = [4, 12, 26];

    /**
     * Wage-bill-to-turnover ratios at which a Director of Football starts objecting, as
     * FRACTIONS (0.40 = 40%).
     *
     * FRACTIONS RATHER THAN BASIS POINTS, AND THAT IS DELIBERATE INCONSISTENCY WITH THE
     * ECONOMY BLOCK ABOVE. Basis points exist there because those figures are links in an
     * integer chain that ends in pence and must not round mid-way. These are thresholds the
     * app compares a ratio against — nothing multiplies them into money — so they are stored
     * in the units the client already compares in, and converting them twice would be the
     * error-prone choice. Matches `missionGemRollThresholds`, which is a float list for the
     * same reason.
     *
     * @var list<float>
     */
    #[ORM\Column(type: 'json')]
    private array $dofWageBillThresholdPct = [0.40, 0.50, 0.60, 0.70];

    /**
     * A sponsor's WEEKLY payment in pence.
     *
     * ⚠️ WEEKLY, WHERE `smallSponsorMin`/`Max` AND THE OTHER FOUR SPONSOR BANDS ARE PER
     * SEASON. Two sponsor money figures in the same config in different time units is a trap,
     * so the unit is in the column name, in this docblock, and in `docs/api/economy-config.md`.
     * The bands are a season's total income for a league sponsor rolled at pack-build time;
     * this is a per-week figure the app pays out on the weekly tick. They are not convertible
     * into each other by dividing by a season length — they describe different deals.
     *
     * Defaults to 0, which means "no weekly sponsor income" and is the inert state: an old
     * build does not read this key at all, and a new one reading 0 behaves as though the
     * mechanic is off.
     */
    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    private int $sponsorWeeklyPence = 0;

    /**
     * Weekly pence band per staff role: `{role => [min, max]}`.
     *
     * MOVED OUT OF CODE, NOT INVENTED. These were hardcoded `random_int()` literals inside
     * `StaffGenerationService::build()`, with a SECOND, DIFFERENT set in
     * `GenerateMarketDataCommand` — the two disagreed about a coach (2000-8000 against
     * 4000-10000), so the same role cost different money depending on which path created it.
     * The values seeded here are StaffGenerationService's, because that is the path that
     * generates the world.
     *
     * THE BAND DOES TWO JOBS UNDER THE TURNOVER MODEL, which is why it was worth lifting rather
     * than replacing. Its MIDPOINT is the role's weight — what a chairman costs relative to a
     * facility manager — and its SPREAD is how ability moves pay within the role. Both were
     * already tuned by hand; deriving either from a new config knob would have thrown that away
     * and asked an operator to re-tune five roles from nothing.
     *
     * @var array<string, array{int, int}>
     */
    #[ORM\Column(type: 'json')]
    private array $economyStaffRoleBandsPence = [
        'coach'                => [2000, 8000],
        'manager'              => [10000, 30000],
        'director_of_football' => [12000, 35000],
        'facility_manager'     => [3000, 8500],
        'chairman'             => [20000, 60000],
    ];

    /**
     * Whether a staff member's pay is scaled DOWN by how far below the top tier their club is.
     *
     * The role bands above are a single absolute figure per role, which can only ever be right
     * at one tier — the same defect the youth scholarship had, where a flat £250 was 1.97x an
     * average tier-8 wage AND 0.19% of an average tier-1 wage. For staff it surfaced as a
     * tier-8 club paying ~£1,000/wk in staff against ~£165/wk for its entire squad: players are
     * priced off an ability band that IS per-tier, staff were not priced by tier at all.
     *
     * ON by default, because the un-scaled behaviour is agreed to be wrong rather than merely
     * un-tuned. It is a column rather than a constant so it can be switched off on a box that
     * needs the old figures back without a deploy — and the switch is what keeps this
     * reversible, since the scaling is baked into cached world packs.
     *
     * Applies to the LEGACY model only. Under `turnover`, `turnoverStaffPence()` already scales
     * the band by the tier's real turnover, which is strictly better; this is the ladder that
     * lets `legacy` behave sanely until that model is switched on.
     */
    #[ORM\Column(options: ['default' => true])]
    private bool $economyStaffTierScalingEnabled = true;

    public function isEconomyStaffTierScalingEnabled(): bool { return $this->economyStaffTierScalingEnabled; }
    public function setEconomyStaffTierScalingEnabled(bool $v): static { $this->economyStaffTierScalingEnabled = $v; return $this; }

    /**
     * The least a staff member may be paid per week once the tier ladder has been applied, in
     * pence. Default £5/week.
     *
     * Without it the bottom of the coach band at tier 8 lands near £1.38/week, which reads as
     * broken rather than as cheap. Floor before cap, for the reason the youth scholarship
     * records: the floor is a preference and the cap is the invariant.
     *
     * 0 disables the floor rather than flooring at nothing.
     */
    #[ORM\Column(type: 'integer', options: ['default' => 500])]
    private int $economyStaffTierFloorPence = 500;

    public function getEconomyStaffTierFloorPence(): int { return $this->economyStaffTierFloorPence; }
    public function setEconomyStaffTierFloorPence(int $v): static { $this->economyStaffTierFloorPence = max(0, $v); return $this; }

    /** @return array<string, array{int, int}> */
    public function getEconomyStaffRoleBandsPence(): array { return $this->economyStaffRoleBandsPence; }

    /**
     * Normalised on write: each band is clamped to two non-negative integers in order.
     *
     * A transposed pair is a legitimate state of a hand-edited JSON column, and an inverted
     * band would make ability pay LESS the better a staff member is — monotonicity is the
     * property the funding projection leans on, so it is enforced here rather than hoped for.
     * Unknown roles are dropped: the key is a StaffRole value and a typo must not become a
     * silent sixth role nothing ever reads.
     *
     * @param array<string, array{int, int}> $v
     */
    public function setEconomyStaffRoleBandsPence(array $v): static
    {
        $valid = array_column(\App\Enum\StaffRole::cases(), 'value');
        $out   = [];

        foreach ($v as $role => $band) {
            if (!in_array((string) $role, $valid, true) || !is_array($band)) {
                continue;
            }

            $lo = max(0, (int) ($band[0] ?? 0));
            $hi = max(0, (int) ($band[1] ?? 0));

            $out[(string) $role] = [min($lo, $hi), max($lo, $hi)];
        }

        $this->economyStaffRoleBandsPence = $out;

        return $this;
    }

    public function getMatchdayFoodUptakePercent(): int { return $this->matchdayFoodUptakePercent; }
    public function setMatchdayFoodUptakePercent(int $v): static { $this->matchdayFoodUptakePercent = max(0, min(100, $v)); return $this; }

    /** @return list<int> */
    public function getNpcSolvencyThresholds(): array { return $this->npcSolvencyThresholds; }

    /**
     * Sorted ascending on write. The app walks it as a ladder, so an out-of-order row would
     * make a later, harsher rung unreachable — the same failure mode as an unordered
     * `bankruptcyDeductionTiers`, which is first-match-wins over hand-ordered rows.
     *
     * @param list<int> $v
     */
    public function setNpcSolvencyThresholds(array $v): static
    {
        $weeks = array_values(array_map(static fn ($w) => max(0, (int) $w), array_filter($v, 'is_numeric')));
        sort($weeks);
        $this->npcSolvencyThresholds = $weeks;

        return $this;
    }

    /** @return list<float> */
    public function getDofWageBillThresholdPct(): array { return $this->dofWageBillThresholdPct; }

    /**
     * Sorted ascending, same ladder reasoning as npcSolvencyThresholds.
     *
     * @param list<float> $v
     */
    public function setDofWageBillThresholdPct(array $v): static
    {
        $pcts = array_values(array_map(static fn ($p) => max(0.0, (float) $p), array_filter($v, 'is_numeric')));
        sort($pcts);
        $this->dofWageBillThresholdPct = $pcts;

        return $this;
    }

    public function getSponsorWeeklyPence(): int { return $this->sponsorWeeklyPence; }
    public function setSponsorWeeklyPence(int $v): static { $this->sponsorWeeklyPence = max(0, $v); return $this; }

    public function getInflationRatePerSeasonBp(): int { return $this->inflationRatePerSeasonBp; }

    /**
     * Floored at 0 — DEFLATION IS NOT SUPPORTED, and that is a decision rather than an omission.
     * The index is compounded over a club's season count and then used as a CEILING multiplier;
     * a negative rate makes a long-running save's ceiling approach zero, so an owner who has
     * played longest could invest least. If deflation is ever wanted it needs its own floor on
     * the index, not just a negative rate here.
     */
    public function setInflationRatePerSeasonBp(int $v): static { $this->inflationRatePerSeasonBp = max(0, $v); return $this; }

    /**
     * Coerces a submitted per-tier list to exactly eight integers.
     *
     * EIGHT ALWAYS, whatever arrives. These are read by index and a short list would make a
     * deep country's lower tiers resolve to null mid-chain — an error that surfaces as a wage
     * of zero rather than as an exception. A long list is truncated for the same reason the
     * tier columns are capped at 8 everywhere else: there is no ninth tier to read it.
     *
     * @param  array<array-key, mixed> $values
     * @return list<int>
     */
    private static function normaliseTierBpList(array $values, int $pad): array
    {
        $out = [];
        $raw = array_values($values);

        for ($i = 0; $i < 8; $i++) {
            $out[] = isset($raw[$i]) && is_numeric($raw[$i]) ? max(0, (int) $raw[$i]) : $pad;
        }

        return $out;
    }

    // ── NPC Club Finances ─────────────────────────────────────────────────

    /**
     * Starting balance range per tier (tiers 1–8, index 0 = tier 1).
     * Each element: {min: <pence>, max: <pence>}.
     * Defaults match the legacy formula: tier-1 ~£40m–£60m, halving each tier down to tier-8 ~£312k–£469k.
     * @var array<array{min:int,max:int}>
     */
    #[ORM\Column(type: 'json')]
    private array $npcClubBalanceRanges = [
        ['min' => 4_000_000_000, 'max' => 6_000_000_000],
        ['min' => 2_000_000_000, 'max' => 3_000_000_000],
        ['min' => 1_000_000_000, 'max' => 1_500_000_000],
        ['min' =>   500_000_000, 'max' =>   750_000_000],
        ['min' =>   250_000_000, 'max' =>   375_000_000],
        ['min' =>   125_000_000, 'max' =>   187_500_000],
        ['min' =>    62_500_000, 'max' =>    93_750_000],
        ['min' =>    31_250_000, 'max' =>    46_875_000],
    ];

    /** @return array<array{min:int,max:int}> */
    public function getNpcClubBalanceRanges(): array { return $this->npcClubBalanceRanges; }

    /** @param array<array{min:int,max:int}> $ranges */
    public function setNpcClubBalanceRanges(array $ranges): static { $this->npcClubBalanceRanges = $ranges; return $this; }

    /**
     * Returns the {min, max} range for a given tier (1–8). Tier t reads row t.
     *
     * RAW ROW INDEXING SINCE 2026-11-12, AND THIS REVERSED AN EXPLICIT EARLIER DECISION. The
     * stored ranges used to be treated as eight rungs of a ladder that a shallower pyramid was
     * STRETCHED across (via a since-removed scaleTierToEight()), so a 4-tier country's bottom
     * division drew the tier-8-of-8 band rather than the tier-4 one. The argument for that was
     * real — a bottom division should scrape the floor wherever it sits — but it cannot survive
     * the economy scaling chain: country x tier factors, baseline turnover and the wage scale
     * are all raw per-tier tables, and one link stretching while the others do not is how a
     * Scottish bottom-tier club ends up with a tier-8 budget and tier-4 wages.
     *
     * One convention, applied everywhere, chosen over two defensible conventions disagreeing.
     * Every new game is a fresh start, so re-scaling generated NPC balances for shallow
     * countries costs nobody a save.
     *
     * STILL ASYMMETRIC WITH REPUTATION, deliberately and worth knowing:
     * NpcClubGenerationService::reputationForTier() interpolates across the country's own depth
     * and was left alone. It is a continuous interpolation rather than a row lookup, so it has
     * no row to index raw, and reputation is not part of the money chain.
     *
     * @return array{min:int,max:int}
     */
    public function getNpcClubBalanceRangeForTier(int $tier): array
    {
        $idx = max(1, min(8, $tier)) - 1;

        return $this->npcClubBalanceRanges[$idx] ?? ['min' => 31_250_000, 'max' => 46_875_000];
    }

    // ── League Tier Defaults ───────────────────────────────────────────────

    /**
     * Per-tier League defaults (pence), keyed by tier "1".."8". Single source of truth for
     * both LeagueService::generateLeaguesForCountry() (applied to brand-new League rows) and
     * the admin "League Tier Defaults" bulk-edit screen (admin_leagues_overview — can also
     * cascade these values onto already-existing League rows on demand). Replaces what used
     * to be LeagueService::LEAGUE_TIER_DEFAULTS, a hardcoded const that only ever fed
     * newly-generated leagues and couldn't be edited without a code change.
     *
     * @var array<string, array{promotionSpots:?int,tvDeal:?int,tvPoolPence:?int,prizeMoney:?int,leaguePositionPot:?int,leaguePositionDecreasePercent:?int,sponsorCount:int,trophy:?array,parachute:?array}>
     */
    #[ORM\Column(type: 'json')]
    private array $leagueTierDefaults = [
        '1' => ['promotionSpots' => null, 'tvDeal' => 1_000_000_000, 'prizeMoney' => 1_000_000_000, 'leaguePositionPot' => 1_000_000_000, 'sponsorCount' => 0, 'trophy' => null, 'tvPoolPence' => null, 'leaguePositionDecreasePercent' => null, 'parachute' => null],
        '2' => ['promotionSpots' => 2,    'tvDeal' =>   100_000_000, 'prizeMoney' =>   100_000_000, 'leaguePositionPot' =>   100_000_000, 'sponsorCount' => 0, 'trophy' => null, 'tvPoolPence' => null, 'leaguePositionDecreasePercent' => null, 'parachute' => null],
        '3' => ['promotionSpots' => 2,    'tvDeal' =>    50_000_000, 'prizeMoney' =>    50_000_000, 'leaguePositionPot' =>    50_000_000, 'sponsorCount' => 0, 'trophy' => null, 'tvPoolPence' => null, 'leaguePositionDecreasePercent' => null, 'parachute' => null],
        '4' => ['promotionSpots' => 2,    'tvDeal' =>    30_000_000, 'prizeMoney' =>    30_000_000, 'leaguePositionPot' =>    30_000_000, 'sponsorCount' => 0, 'trophy' => null, 'tvPoolPence' => null, 'leaguePositionDecreasePercent' => null, 'parachute' => null],
        '5' => ['promotionSpots' => 2,    'tvDeal' =>    10_000_000, 'prizeMoney' =>    10_000_000, 'leaguePositionPot' =>    10_000_000, 'sponsorCount' => 0, 'trophy' => null, 'tvPoolPence' => null, 'leaguePositionDecreasePercent' => null, 'parachute' => null],
        '6' => ['promotionSpots' => 2,    'tvDeal' =>     3_000_000, 'prizeMoney' =>     3_000_000, 'leaguePositionPot' =>     3_000_000, 'sponsorCount' => 0, 'trophy' => null, 'tvPoolPence' => null, 'leaguePositionDecreasePercent' => null, 'parachute' => null],
        '7' => ['promotionSpots' => 2,    'tvDeal' =>     1_000_000, 'prizeMoney' =>     1_000_000, 'leaguePositionPot' =>     1_000_000, 'sponsorCount' => 0, 'trophy' => null, 'tvPoolPence' => null, 'leaguePositionDecreasePercent' => null, 'parachute' => null],
        '8' => ['promotionSpots' => 2,    'tvDeal' =>       500_000, 'prizeMoney' =>       500_000, 'leaguePositionPot' =>       500_000, 'sponsorCount' => 0, 'trophy' => null, 'tvPoolPence' => null, 'leaguePositionDecreasePercent' => null, 'parachute' => null],
    ];

    /**
     * Every row is normalised on the way out (see normaliseTierRow), so the admin
     * bulk-edit screen never has to know the retired trophy keys existed.
     *
     * @return array<string, array{promotionSpots:?int,tvDeal:?int,tvPoolPence:?int,prizeMoney:?int,leaguePositionPot:?int,leaguePositionDecreasePercent:?int,sponsorCount:int,trophy:?array,parachute:?array}>
     */
    public function getLeagueTierDefaults(): array
    {
        return array_map(
            static fn (mixed $row): array => is_array($row) ? self::normaliseTierRow($row) : [],
            $this->leagueTierDefaults,
        );
    }

    /**
     * Normalised on write too, so a saved config converges on the new shape and
     * the legacy fold becomes dead weight rather than a permanent read-time cost.
     *
     * @param array<string, array{promotionSpots:?int,tvDeal:?int,tvPoolPence:?int,prizeMoney:?int,leaguePositionPot:?int,leaguePositionDecreasePercent:?int,sponsorCount:int,trophy:?array,parachute:?array}> $v
     */
    public function setLeagueTierDefaults(array $v): static
    {
        $this->leagueTierDefaults = array_map(
            static fn (mixed $row): array => is_array($row) ? self::normaliseTierRow($row) : [],
            $v,
        );

        return $this;
    }

    /**
     * @return array{promotionSpots:?int,tvDeal:?int,tvPoolPence:?int,prizeMoney:?int,leaguePositionPot:?int,leaguePositionDecreasePercent:?int,sponsorCount:int,trophy:?array,parachute:?array}
     */
    public function getLeagueTierDefaultsForTier(int $tier): array
    {
        $tier = max(1, min(8, $tier));

        $row = $this->leagueTierDefaults[(string) $tier] ?? null;
        if (is_array($row)) {
            return self::normaliseTierRow($row);
        }

        // EVERY KEY normaliseTierRow() CAN RETURN HAS TO BE HERE. This branch answers for a
        // tier that was never saved, and its consumers read keys off the result directly
        // (LeagueService::generateLeaguesForCountry(), LeagueAdminController's bulk apply,
        // LeagueTierDefaultDiff) — a missing key is an undefined-index warning that surfaces
        // as a league created with no TV money rather than as an error.
        return [
            'promotionSpots' => 2, 'tvDeal' => null, 'tvPoolPence' => null, 'prizeMoney' => null,
            'leaguePositionPot' => null, 'leaguePositionDecreasePercent' => null,
            'sponsorCount' => 0, 'trophy' => null, 'parachute' => null,
        ];
    }

    /**
     * Fold a stored tier row's retired `trophyImage`/`trophyColour` pair into the
     * single `trophy` config the new trophy sprite takes.
     *
     * This column is plain stored JSON, so a row written before the trophy
     * component was replaced still carries the old pair — as does any config
     * export file taken back then, and admins are told those files are safe to
     * commit and re-import (see ConfigImportExportService). Converting on read
     * rather than only in the migration means neither quietly loses its trophy.
     *
     * @param array<string, mixed> $row
     * @return array{promotionSpots:?int,tvDeal:?int,tvPoolPence:?int,prizeMoney:?int,leaguePositionPot:?int,leaguePositionDecreasePercent:?int,sponsorCount:int,trophy:?array,parachute:?array}
     */
    private static function normaliseTierRow(array $row): array
    {
        $trophy = TrophyConfigFactory::validateNullable($row['trophy'] ?? null);

        if ($trophy === null && array_key_exists('trophyImage', $row)) {
            $trophy = TrophyConfigFactory::fromLegacy(
                is_string($row['trophyImage']) ? $row['trophyImage'] : null,
                is_string($row['trophyColour'] ?? null) ? $row['trophyColour'] : null,
            );
        }

        unset($row['trophyImage'], $row['trophyColour']);
        $row['trophy'] = $trophy;

        // DEFAULTED RATHER THAN ASSUMED PRESENT. This column is plain stored JSON, so a row
        // saved before the TV pool existed — or any config export taken back then, which
        // admins are told is safe to re-import — carries neither key. Filling them here is
        // what keeps the returned shape total for every caller that reads keys off it.
        $row['tvPoolPence'] ??= null;
        $row['leaguePositionDecreasePercent'] ??= null;
        $row['parachute'] ??= null;

        return $row;
    }

    // ── NPC Facility Level Ranges ─────────────────────────────────────────

    /**
     * Starting facility level range per tier band, per facility slug.
     * 4 bands (index 0–3): band 0 = tiers 1–2, band 1 = tiers 3–4, band 2 = tiers 5–6, band 3 = tiers 7–8. Bands are read by the country's economy ladder row (EconomyScaleResolver::ladderRowFor), which is the tier under TOP anchoring.
     * Each band is a map of slug → {min: int, max: int}.
     * Empty array (default) = fall back to the hardcoded FACILITY_LEVELS constants in NpcClubGenerationService.
     *
     * @var array<int, array<string, array{min: int, max: int}>>
     */
    #[ORM\Column(type: 'json')]
    private array $npcFacilityLevelRanges = [];

    /** @return array<int, array<string, array{min: int, max: int}>> */
    public function getNpcFacilityLevelRanges(): array { return $this->npcFacilityLevelRanges; }

    /** @param array<int, array<string, array{min: int, max: int}>> $v */
    public function setNpcFacilityLevelRanges(array $v): static { $this->npcFacilityLevelRanges = $v; return $this; }

    /** Returns null when no override is configured (caller should use its own default). */
    public function getNpcFacilityLevelRangeForSlugAndBand(string $slug, int $bandIndex): ?array
    {
        return $this->npcFacilityLevelRanges[$bandIndex][$slug] ?? null;
    }

    // ── NPC Club Size Weights ──────────────────────────────────────────────

    /**
     * Weighting (%) of BIG/MEDIUM/SMALL city picks, anchored at tier 1 and tier 8.
     * Tiers 2–7 linearly interpolate between the two anchor rows.
     * Percentages need not sum to 100 — the consumer normalizes.
     * @var array{tier1: array{big:int,medium:int,small:int}, tier8: array{big:int,medium:int,small:int}}
     */
    #[ORM\Column(type: 'json')]
    private array $npcClubSizeWeights = [
        'tier1' => ['big' => 70, 'medium' => 25, 'small' => 5],
        'tier8' => ['big' => 5,  'medium' => 25, 'small' => 70],
    ];

    /** @return array{tier1: array{big:int,medium:int,small:int}, tier8: array{big:int,medium:int,small:int}} */
    public function getNpcClubSizeWeights(): array { return $this->npcClubSizeWeights; }

    /** @param array{tier1: array{big:int,medium:int,small:int}, tier8: array{big:int,medium:int,small:int}} $v */
    public function setNpcClubSizeWeights(array $v): static { $this->npcClubSizeWeights = $v; return $this; }

    /**
     * Interpolated {big, medium, small} weight percentages for a given tier (1–8, clamped).
     * @return array{big:float,medium:float,small:float}
     */
    public function getNpcClubSizeWeightsForTier(int $tier, int $tierCount = 8): array
    {
        $tierCount = max(1, min(8, $tierCount));
        $tier      = max(1, min($tierCount, $tier));
        $tier1     = $this->npcClubSizeWeights['tier1'] ?? ['big' => 70, 'medium' => 25, 'small' => 5];
        $tier8     = $this->npcClubSizeWeights['tier8'] ?? ['big' => 5, 'medium' => 25, 'small' => 70];

        // Interpolated across the country's own depth, so its bottom division reaches the
        // small-town end of the scale. Dividing by a fixed 7 would leave a 3-tier country
        // only 28% of the way there — every club in a big city, nothing grassroots.
        $fraction = $tierCount === 1 ? 0.0 : ($tier - 1) / ($tierCount - 1);

        $result = [];
        foreach (['big', 'medium', 'small'] as $bucket) {
            $start = (float) ($tier1[$bucket] ?? 0);
            $end   = (float) ($tier8[$bucket] ?? 0);
            $result[$bucket] = $start + $fraction * ($end - $start);
        }

        return $result;
    }

    // ── Squad Configuration ───────────────────────────────────────────────

    /** Minimum number of players required in a club's active squad. Default: 11 */
    #[ORM\Column(type: 'smallint', options: ['default' => 11])]
    private int $squadSizeMin = 11;

    /** Maximum number of players allowed in a club's active squad. Default: 25 */
    #[ORM\Column(type: 'smallint', options: ['default' => 25])]
    private int $squadSizeMax = 25;

    public function getSquadSizeMin(): int { return $this->squadSizeMin; }
    public function setSquadSizeMin(int $v): static { $this->squadSizeMin = max(1, $v); return $this; }

    public function getSquadSizeMax(): int { return $this->squadSizeMax; }
    public function setSquadSizeMax(int $v): static { $this->squadSizeMax = max(1, $v); return $this; }

    // ── Squad Roles ───────────────────────────────────────────────────────────

    /**
     * Minimum appearances per season expected for each squad role.
     * Used by the frontend to evaluate whether a player is getting
     * sufficient game time for their role, driving morale and
     * development consequences.
     * Keys must match the six role slugs exactly.
     * Default values represent a 38-game season.
     */
    #[ORM\Column(type: 'json')]
    private array $squadRoleAppearanceExpectations = [
        'star_player'  => 0.90,  // 90% of season matches
        'important'    => 0.75,  // 75%
        'first_team'   => 0.60,  // 60%
        'squad_player' => 0.40,  // 40%
        'backup'       => 0.20,  // 20%
        'prospect'     => 0.0,   // no expectation
    ];

    /**
     * Morale delta applied per week when a player is not meeting
     * their role's appearance expectation.
     * Negative value = morale decreases.
     * Keys match the six role slugs.
     */
    #[ORM\Column(type: 'json')]
    private array $squadRoleMoraleDecayPerWeek = [
        'star_player'  => -3,
        'important'    => -2,
        'first_team'   => -2,
        'squad_player' => -1,
        'backup'       => 0,
        'prospect'     => 0,
    ];

    /**
     * Morale delta applied per week when a player exceeds their
     * role's appearance expectation (overperforming their role).
     * Positive value = morale boost.
     */
    #[ORM\Column(type: 'json')]
    private array $squadRoleMoraleBoostPerWeek = [
        'star_player'  => 0,
        'important'    => 1,
        'first_team'   => 1,
        'squad_player' => 2,
        'backup'       => 2,
        'prospect'     => 3,
    ];

    /**
     * Overall rating thresholds used to auto-assign squad roles
     * during world pack generation. A player is assigned the
     * highest role whose threshold they meet.
     * Values are overallRating (0-100).
     */
    #[ORM\Column(type: 'json')]
    private array $squadRoleAutoAssignThresholds = [
        'star_player'  => 80,
        'important'    => 65,
        'first_team'   => 50,
        'squad_player' => 35,
        'backup'       => 20,
        'prospect'     => 0,
    ];

    /** @return array<string, int> */
    public function getSquadRoleAppearanceExpectations(): array { return $this->squadRoleAppearanceExpectations; }
    /** @param array<string, int> $v */
    public function setSquadRoleAppearanceExpectations(array $v): static { $this->squadRoleAppearanceExpectations = $v; return $this; }

    /** @return array<string, int> */
    public function getSquadRoleMoraleDecayPerWeek(): array { return $this->squadRoleMoraleDecayPerWeek; }
    /** @param array<string, int> $v */
    public function setSquadRoleMoraleDecayPerWeek(array $v): static { $this->squadRoleMoraleDecayPerWeek = $v; return $this; }

    /** @return array<string, int> */
    public function getSquadRoleMoraleBoostPerWeek(): array { return $this->squadRoleMoraleBoostPerWeek; }
    /** @param array<string, int> $v */
    public function setSquadRoleMoraleBoostPerWeek(array $v): static { $this->squadRoleMoraleBoostPerWeek = $v; return $this; }

    /** @return array<string, int> */
    public function getSquadRoleAutoAssignThresholds(): array { return $this->squadRoleAutoAssignThresholds; }
    /** @param array<string, int> $v */
    public function setSquadRoleAutoAssignThresholds(array $v): static { $this->squadRoleAutoAssignThresholds = $v; return $this; }

    // ── League Player Ability Ranges — REMOVED 2026-11-13 ─────────────────
    //
    // `leaguePlayerAbilityRanges` lived here as a second, independently authored ability table
    // that NOTHING on the server read: not the generator, not the wage model, not the admin
    // preview. The table that prices and generates players is
    // `starter_config.league_ability_ranges`, and the two disagreed at every England tier
    // (55-95 against 40-90 at tier 1, 5-15 against 2-7 at tier 8). The app had nine readers
    // keyed off the published copy, so squads were generated from one table and judged against
    // the other — and its economy gate was built on this one and had to withdraw its verdict.
    //
    // The published KEY of the same name is unchanged and still served; it now comes from
    // `EconomyConfigPublisher::leaguePlayerAbilityRanges()`, which reads the authored table.
    // Only this column is gone, so there is one place to author a band and no way for the two
    // to drift again. Dropped by Version20261113160000.

    // ── Inbox / Notification Frequencies ─────────────────────────────────

    /**
     * How often (in weeks) the system sends a facility maintenance reminder to the inbox.
     * Range 1–52. Default: 4
     */
    #[ORM\Column(type: 'smallint', options: ['unsigned' => true, 'default' => 4])]
    private int $facilityMaintenanceFrequencyWeeks = 4;

    /**
     * How often (in weeks) the system sends general status / digest notifications to the inbox.
     * Range 1–52. Default: 8
     */
    #[ORM\Column(type: 'smallint', options: ['unsigned' => true, 'default' => 8])]
    private int $systemNotificationFrequencyWeeks = 8;

    public function getFacilityMaintenanceFrequencyWeeks(): int { return $this->facilityMaintenanceFrequencyWeeks; }
    public function setFacilityMaintenanceFrequencyWeeks(int $v): static { $this->facilityMaintenanceFrequencyWeeks = max(1, min(52, $v)); return $this; }

    public function getSystemNotificationFrequencyWeeks(): int { return $this->systemNotificationFrequencyWeeks; }
    public function setSystemNotificationFrequencyWeeks(int $v): static { $this->systemNotificationFrequencyWeeks = max(1, min(52, $v)); return $this; }

    // ── Client version gate ───────────────────────────────────────────────

    /**
     * The oldest client API version the server still talks to. Every app build sends its
     * version in the `X-Client-Api-Version` header; a build too old to send one counts as 1.
     * A request from an older build gets 426 `update_required` and touches nothing (see
     * ClientVersionGateSubscriber). 0 turns the gate off. Raised to 2 at go-live, so that
     * master-era builds stop syncing clubs the go-live buyout has deleted.
     */
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $minClientApiVersion = 0;

    public function getMinClientApiVersion(): int { return $this->minClientApiVersion; }
    public function setMinClientApiVersion(int $v): static { $this->minClientApiVersion = max(0, min(1000, $v)); return $this; }

    /**
     * The oldest app store release ("1.3.2") allowed to use the API. Every release from 1.3.2
     * sends `X-App-Version`; a request with an older version, or with none (1.3.1 and before),
     * gets the same 426 `update_required` as the API contract gate, which every release since
     * go-live shows as the UPDATE REQUIRED screen. Null/empty = off. Only raise it once that
     * release is live in both stores, or nobody can play.
     */
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $minAppVersion = null;

    public function getMinAppVersion(): ?string { return $this->minAppVersion; }
    public function setMinAppVersion(?string $v): static
    {
        $v = trim((string) $v);
        $this->minAppVersion = \App\Service\AppVersion::normalise($v);
        return $this;
    }

    // ── Developer / Debug ─────────────────────────────────────────────────

    /** When true, the in-app debug log panel is visible to users. Default: false */
    #[ORM\Column(type: 'boolean')]
    private bool $debugLoggingEnabled = false;

    public function isDebugLoggingEnabled(): bool { return $this->debugLoggingEnabled; }
    public function setDebugLoggingEnabled(bool $v): static { $this->debugLoggingEnabled = $v; return $this; }

    // ── Wage Multiplier Tiers ─────────────────────────────────────────────

    /**
     * Ability-based wage multiplier tiers applied when generating player/staff contracts.
     * Tiers are evaluated in order; the first entry whose maxAbility > entity's currentAbility wins.
     * A null maxAbility means "all remaining" (i.e. the default/highest tier).
     *
     * ⚠️ **THE LAST ROW IS THE CATCH-ALL WHETHER OR NOT ITS maxAbility IS NULL — A24,
     * 2026-11-20.** The default below carries the null; the LIVE table does not (an admin edit
     * replaced it with a bounded 60), and 22.34% of all staff already resolve through
     * WageModelResolver::multipliersFor()'s trailing fallback as a result. Stated here so the
     * contract matches the code rather than the code depending on an emergent branch. See that
     * method's docblock and band-ceiling-finding.md; re-banding 60-95 is calibration and is not
     * A24's to do.
     *
     * contractValue = currentAbility × rand(contractValueRandMin, contractValueRandMax) × playerMultiplier
     *
     * @var array<array{maxAbility: int|null, playerMultiplier: float, staffMultiplier: float}>
     */
    #[ORM\Column(type: 'json')]
    private array $wageMultiplierTiers = [
        ['maxAbility' => 25,   'playerMultiplier' => 0.5, 'staffMultiplier' => 0.6],
        ['maxAbility' => 50,   'playerMultiplier' => 1.0, 'staffMultiplier' => 1.0],
        ['maxAbility' => 75,   'playerMultiplier' => 2.5, 'staffMultiplier' => 2.0],
        ['maxAbility' => null, 'playerMultiplier' => 5.0, 'staffMultiplier' => 4.0],
    ];

    /**
     * Minimum random multiplier in the contract value formula:
     * contractValue = currentAbility × rand(min, max) × wageMultiplier
     * Default: 10
     */
    #[ORM\Column(type: 'integer', options: ['default' => 10])]
    private int $contractValueRandMin = 10;

    /**
     * Maximum random multiplier in the contract value formula.
     * Default: 40
     */
    #[ORM\Column(type: 'integer', options: ['default' => 40])]
    private int $contractValueRandMax = 40;

    /** @return array<array{maxAbility: int|null, playerMultiplier: float, staffMultiplier: float}> */
    public function getWageMultiplierTiers(): array { return self::sortWageMultiplierTiers($this->wageMultiplierTiers); }
    /** @param array<array{maxAbility: int|null, playerMultiplier: float, staffMultiplier: float}> $v */
    public function setWageMultiplierTiers(array $v): static { $this->wageMultiplierTiers = self::sortWageMultiplierTiers($v); return $this; }

    /**
     * @param array<array{fromAbility: int|string, playerMultiplier: float|string, staffMultiplier: float|string}> $rows
     * @return array<array{maxAbility: int|null, playerMultiplier: float, staffMultiplier: float}>
     */
    public static function wageTiersFromMinimums(array $rows): array
    {
        // The admin form edits FROM ability (a floor, owner's ask 2026-11-26); storage, the API
        // and both engines keep the exclusive `maxAbility` ceiling. Each row's ceiling is the
        // next higher row's floor, and the highest floor becomes the `null` catch-all, so the
        // top row can no longer be left bounded. The lowest row also covers every ability below
        // its floor, exactly as the lowest ceiling row always has.
        $rows = array_values($rows);
        usort($rows, static fn (array $a, array $b): int => ((int) $a['fromAbility']) <=> ((int) $b['fromAbility']));

        $tiers = [];
        $n = count($rows);
        for ($i = 0; $i < $n; $i++) {
            $tiers[] = [
                'maxAbility'       => $i + 1 < $n ? (int) $rows[$i + 1]['fromAbility'] : null,
                'playerMultiplier' => (float) $rows[$i]['playerMultiplier'],
                'staffMultiplier'  => (float) $rows[$i]['staffMultiplier'],
            ];
        }

        return $tiers;
    }

    /**
     * ORDER-PROOF: every reader walks the table first-match on `ability < maxAbility`
     * (WageModelResolver::multipliersFor(), the app's resolveWageTier()), so a table saved
     * highest-first would price everyone below the top bound at the TOP multiplier. The admin
     * form shows the ladder highest-first (owner's ask, 2026-11-25), so the order is fixed
     * here rather than trusted: ascending by maxAbility, the `null` catch-all last. Applied on
     * write and on read, so the API, the resolver and the form all see the same order.
     *
     * @param array<array{maxAbility: int|null, playerMultiplier: float, staffMultiplier: float}> $tiers
     * @return array<array{maxAbility: int|null, playerMultiplier: float, staffMultiplier: float}>
     */
    public static function sortWageMultiplierTiers(array $tiers): array
    {
        $tiers = array_values($tiers);
        $keyed = [];
        foreach ($tiers as $i => $t) { $keyed[] = [$t, $i]; }
        usort($keyed, static function (array $a, array $b): int {
            $ma = $a[0]['maxAbility'] ?? null;
            $mb = $b[0]['maxAbility'] ?? null;
            if ($ma === null && $mb === null) { return $a[1] <=> $b[1]; }
            if ($ma === null) { return 1; }
            if ($mb === null) { return -1; }
            return [$ma, $a[1]] <=> [$mb, $b[1]];
        });

        return array_map(static fn (array $p): array => $p[0], $keyed);
    }

    public function getContractValueRandMin(): int { return $this->contractValueRandMin; }
    public function setContractValueRandMin(int $v): static { $this->contractValueRandMin = max(1, $v); return $this; }

    public function getContractValueRandMax(): int { return $this->contractValueRandMax; }
    public function setContractValueRandMax(int $v): static { $this->contractValueRandMax = max(1, $v); return $this; }

    // ── Capacity Calculation ──────────────────────────────────────────────

    /** Multiplier used when calculating stadium capacity from fan base. Default: 100 */
    #[ORM\Column(type: 'integer', options: ['default' => 100])]
    private int $capacityCalculation = 100;

    public function getCapacityCalculation(): int { return $this->capacityCalculation; }
    public function setCapacityCalculation(int $v): static { $this->capacityCalculation = max(1, $v); return $this; }

    // ── Season Ticket Holders (Club Development) ──────────────────────────

    /**
     * Percentage of matchday attendance made up of season-ticket holders.
     * Range 0–100. Default: 60
     */
    #[ORM\Column(type: 'smallint', options: ['default' => 60, 'unsigned' => true])]
    private int $seasonTicketHolderPercent = 60;

    public function getSeasonTicketHolderPercent(): int { return $this->seasonTicketHolderPercent; }
    public function setSeasonTicketHolderPercent(int $v): static { $this->seasonTicketHolderPercent = max(0, min(100, $v)); return $this; }

    // ── Manager Dividend & Transfer Budget ───────────────────────────────────

    /** Percentage of season profit paid to the manager as a personal dividend at financial year end. Default: 5.0 */
    #[ORM\Column(type: 'float', options: ['default' => 5.0])]
    private float $managerDividendPercent = 5.0;

    /** Transfer budget as a percentage of the club's current balance, recalculated each season. Default: 20.0 */
    #[ORM\Column(type: 'float', options: ['default' => 20.0])]
    private float $transferBudgetPercent = 20.0;

    public function getManagerDividendPercent(): float { return $this->managerDividendPercent; }
    public function setManagerDividendPercent(float $v): static { $this->managerDividendPercent = max(0.0, min(100.0, $v)); return $this; }

    public function getTransferBudgetPercent(): float { return $this->transferBudgetPercent; }
    public function setTransferBudgetPercent(float $v): static { $this->transferBudgetPercent = max(0.0, min(100.0, $v)); return $this; }

    // ── Manager Sacking ───────────────────────────────────────────────────

    /**
     * Win ratio below which fan sacking demand fires.
     * e.g. 0.20 = triggered when win% < 20%. Default: 0.20
     */
    #[ORM\Column(type: 'float', options: ['default' => 0.20])]
    private float $managerSackingWinRatioTrigger = 0.20;

    /**
     * Win ratio above which an active sacking demand is resolved.
     * Must be >= managerSackingWinRatioTrigger. Default: 0.25
     */
    #[ORM\Column(type: 'float', options: ['default' => 0.25])]
    private float $managerSackingWinRatioRecovery = 0.25;

    /**
     * Minimum games played before the sacking trigger can fire.
     * Prevents early-season noise. Default: 30
     */
    #[ORM\Column(type: 'integer', options: ['default' => 30])]
    private int $managerSackingMinGames = 30;

    /**
     * Weekly attendance multiplier penalty while a sacking demand is active.
     * e.g. 0.05 = 5% drop per week. Default: 0.05
     */
    #[ORM\Column(type: 'float', options: ['default' => 0.05])]
    private float $managerSackingAttendancePenaltyPerWeek = 0.05;

    public function getManagerSackingWinRatioTrigger(): float { return $this->managerSackingWinRatioTrigger; }
    public function setManagerSackingWinRatioTrigger(float $v): static { $this->managerSackingWinRatioTrigger = max(0.0, min(1.0, $v)); return $this; }

    public function getManagerSackingWinRatioRecovery(): float { return $this->managerSackingWinRatioRecovery; }
    public function setManagerSackingWinRatioRecovery(float $v): static { $this->managerSackingWinRatioRecovery = max(0.0, min(1.0, $v)); return $this; }

    public function getManagerSackingMinGames(): int { return $this->managerSackingMinGames; }
    public function setManagerSackingMinGames(int $v): static { $this->managerSackingMinGames = max(0, $v); return $this; }

    public function getManagerSackingAttendancePenaltyPerWeek(): float { return $this->managerSackingAttendancePenaltyPerWeek; }
    public function setManagerSackingAttendancePenaltyPerWeek(float $v): static { $this->managerSackingAttendancePenaltyPerWeek = max(0.0, $v); return $this; }

    // ── Cards & Discipline ────────────────────────────────────────────────────

    /**
     * Base probability per player per match of receiving a yellow card.
     * Modified by player temperament trait on the frontend.
     * Default: 0.08 (8%)
     */
    #[ORM\Column(type: 'float')]
    private float $yellowCardBaseChance = 0.08;

    /**
     * Base probability per player per match of receiving a direct red card
     * (independent of yellows).
     * Modified by player temperament trait on the frontend.
     * Default: 0.01 (1%)
     */
    #[ORM\Column(type: 'float')]
    private float $redCardBaseChance = 0.01;

    /**
     * Number of yellow cards accumulated across a season that triggers
     * an automatic one-match suspension.
     * Default: 5
     */
    #[ORM\Column(type: 'integer')]
    private int $yellowCardAccumulationThreshold = 5;

    /**
     * Number of matches suspended for a direct red card.
     * Default: 1
     */
    #[ORM\Column(type: 'integer')]
    private int $redCardSuspensionMatches = 1;

    /**
     * Temperament trait scaling factor for card probability.
     * Higher = more volatile players are significantly more card-prone.
     * cardChance = baseChance * (1 + (20 - temperament) / 20 * temperamentCardScale)
     * Default: 1.0
     */
    #[ORM\Column(type: 'float')]
    private float $temperamentCardScale = 1.0;

    /** Max card-probability multiplier for a team losing by losingTeamCardGoalDiffCap or more. Default: 1.5 */
    #[ORM\Column(type: 'float')]
    private float $losingTeamCardMultiplierMax = 1.5;

    /** Goal deficit at which the losing-team card multiplier reaches its max. Default: 3 */
    #[ORM\Column(type: 'integer')]
    private int $losingTeamCardGoalDiffCap = 3;

    public function getYellowCardBaseChance(): float { return $this->yellowCardBaseChance; }
    public function setYellowCardBaseChance(float $v): static { $this->yellowCardBaseChance = max(0.0, $v); return $this; }

    public function getRedCardBaseChance(): float { return $this->redCardBaseChance; }
    public function setRedCardBaseChance(float $v): static { $this->redCardBaseChance = max(0.0, $v); return $this; }

    public function getYellowCardAccumulationThreshold(): int { return $this->yellowCardAccumulationThreshold; }
    public function setYellowCardAccumulationThreshold(int $v): static { $this->yellowCardAccumulationThreshold = max(0, $v); return $this; }

    public function getRedCardSuspensionMatches(): int { return $this->redCardSuspensionMatches; }
    public function setRedCardSuspensionMatches(int $v): static { $this->redCardSuspensionMatches = max(0, $v); return $this; }

    public function getTemperamentCardScale(): float { return $this->temperamentCardScale; }
    public function setTemperamentCardScale(float $v): static { $this->temperamentCardScale = max(0.0, $v); return $this; }

    public function getLosingTeamCardMultiplierMax(): float { return $this->losingTeamCardMultiplierMax; }
    public function setLosingTeamCardMultiplierMax(float $v): static { $this->losingTeamCardMultiplierMax = max(1.0, $v); return $this; }

    public function getLosingTeamCardGoalDiffCap(): int { return $this->losingTeamCardGoalDiffCap; }
    public function setLosingTeamCardGoalDiffCap(int $v): static { $this->losingTeamCardGoalDiffCap = max(1, $v); return $this; }

    // ── Competition History ───────────────────────────────────────────────────

    /**
     * Points awarded for winning each league tier (1–8), used to calculate
     * a club's all-time competition history score. Keyed by tier number (1 = top flight).
     * The 10× reduction per tier ensures one League 1 title outweighs any number
     * of lower-division wins (e.g. T1=10M > 2 × T2=2M).
     * Default: T1=10,000,000 … T8=1
     */
    #[ORM\Column(type: 'json')]
    private array $leagueWinPoints = [
        1 => 10000000,
        2 => 1000000,
        3 => 100000,
        4 => 10000,
        5 => 1000,
        6 => 100,
        7 => 10,
        8 => 1,
    ];

    public function getLeagueWinPoints(): array { return $this->leagueWinPoints; }
    public function setLeagueWinPoints(array $v): static { $this->leagueWinPoints = $v; return $this; }

    // ── Player Development Schedule ───────────────────────────────────────────

    /**
     * How many in-game weeks between each player development pass.
     * Default: 1 (every week)
     */
    #[ORM\Column(type: 'integer', options: ['default' => 1])]
    private int $developmentTickFrequencyWeeks = 1;

    // ── Feature Cooldowns ─────────────────────────────────────────────────────

    /** Weeks between Address Squad interactions. Default: 4 */
    #[ORM\Column(type: 'integer', options: ['default' => 4])]
    private int $addressSquadCooldownWeeks = 4;

    /** Weeks between fan event triggers. Default: 2 */
    #[ORM\Column(type: 'integer', options: ['default' => 2])]
    private int $fanEventCooldownWeeks = 2;

    /** Weeks before another sponsor offer can be generated. Default: 8 */
    #[ORM\Column(type: 'integer', options: ['default' => 8])]
    private int $sponsorOfferCooldownWeeks = 8;

    /** Weeks before another investor offer can be generated. Default: 12 */
    #[ORM\Column(type: 'integer', options: ['default' => 12])]
    private int $investorOfferCooldownWeeks = 12;

    /** Weeks between scout report requests. Default: 2 */
    #[ORM\Column(type: 'integer', options: ['default' => 2])]
    private int $scoutReportCooldownWeeks = 2;

    /** Weeks between youth intake windows. Default: 12 */
    #[ORM\Column(type: 'integer', options: ['default' => 12])]
    private int $youthIntakeCooldownWeeks = 12;

    /** Weeks between support/punish interactions per individual player. Default: 2 */
    #[ORM\Column(type: 'integer', options: ['default' => 2])]
    private int $playerInteractionCooldownWeeks = 2;

    /** Weeks between staff meeting interactions. Default: 4 */
    #[ORM\Column(type: 'integer', options: ['default' => 4])]
    private int $staffMeetingCooldownWeeks = 4;

    public function getDevelopmentTickFrequencyWeeks(): int { return $this->developmentTickFrequencyWeeks; }
    public function setDevelopmentTickFrequencyWeeks(int $v): static { $this->developmentTickFrequencyWeeks = max(1, $v); return $this; }

    public function getAddressSquadCooldownWeeks(): int { return $this->addressSquadCooldownWeeks; }
    public function setAddressSquadCooldownWeeks(int $v): static { $this->addressSquadCooldownWeeks = max(1, $v); return $this; }

    public function getFanEventCooldownWeeks(): int { return $this->fanEventCooldownWeeks; }
    public function setFanEventCooldownWeeks(int $v): static { $this->fanEventCooldownWeeks = max(1, $v); return $this; }

    public function getSponsorOfferCooldownWeeks(): int { return $this->sponsorOfferCooldownWeeks; }
    public function setSponsorOfferCooldownWeeks(int $v): static { $this->sponsorOfferCooldownWeeks = max(1, $v); return $this; }

    public function getInvestorOfferCooldownWeeks(): int { return $this->investorOfferCooldownWeeks; }
    public function setInvestorOfferCooldownWeeks(int $v): static { $this->investorOfferCooldownWeeks = max(1, $v); return $this; }

    public function getScoutReportCooldownWeeks(): int { return $this->scoutReportCooldownWeeks; }
    public function setScoutReportCooldownWeeks(int $v): static { $this->scoutReportCooldownWeeks = max(1, $v); return $this; }

    public function getYouthIntakeCooldownWeeks(): int { return $this->youthIntakeCooldownWeeks; }
    public function setYouthIntakeCooldownWeeks(int $v): static { $this->youthIntakeCooldownWeeks = max(1, $v); return $this; }

    public function getPlayerInteractionCooldownWeeks(): int { return $this->playerInteractionCooldownWeeks; }
    public function setPlayerInteractionCooldownWeeks(int $v): static { $this->playerInteractionCooldownWeeks = max(1, $v); return $this; }

    public function getStaffMeetingCooldownWeeks(): int { return $this->staffMeetingCooldownWeeks; }
    public function setStaffMeetingCooldownWeeks(int $v): static { $this->staffMeetingCooldownWeeks = max(1, $v); return $this; }

    // ── Pyramid News ──────────────────────────────────────────────────────────

    #[ORM\Column(type: 'integer')]
    private int $pyramidNewsFrequencyWeeks = 4;

    /**
     * Per-page-type config for pyramid news generation.
     * usedCacheClearAfterEditions — how many editions a club can appear in a
     * preventDuplicate page before becoming eligible again.
     */
    #[ORM\Column(type: 'json')]
    private array $pyramidNewsConfig = [
        'financial_turmoil'    => ['usedCacheClearAfterEditions' => 5],
        'top_goalscorer'       => ['usedCacheClearAfterEditions' => 10],
        'top_assists'          => ['usedCacheClearAfterEditions' => 10],
        'most_on_form_player'  => ['usedCacheClearAfterEditions' => 10],
        'best_game_most_goals' => ['usedCacheClearAfterEditions' => 10],
        'best_game_biggest_win'=> ['usedCacheClearAfterEditions' => 10],
        'biggest_upset'        => ['usedCacheClearAfterEditions' => 5],
        'on_the_rise'          => ['usedCacheClearAfterEditions' => 5],
        'outperforming_critics'=> ['usedCacheClearAfterEditions' => 3],
        'season_predictions'   => ['usedCacheClearAfterEditions' => 20],
    ];

    public function getPyramidNewsFrequencyWeeks(): int { return $this->pyramidNewsFrequencyWeeks; }
    public function setPyramidNewsFrequencyWeeks(int $v): static { $this->pyramidNewsFrequencyWeeks = max(1, $v); return $this; }

    public function getPyramidNewsConfig(): array { return $this->pyramidNewsConfig; }
    public function setPyramidNewsConfig(array $v): static { $this->pyramidNewsConfig = $v; return $this; }

    // ── Social Posting ───────────────────────────────────────────────────

    /**
     * Per-period round-robin cursor for app:post-community-stat, keyed by
     * StatsPeriod::value => StatCategory::value. Each period tier (last_6_hours,
     * last_24_hours, week, month, ...) advances through StatCategory::cases()
     * independently of every other period.
     */
    #[ORM\Column(type: 'json')]
    private array $statPostRotation = [];

    public function getLastPostedCategoryForPeriod(StatsPeriod $period): ?StatCategory
    {
        $value = $this->statPostRotation[$period->value] ?? null;

        return $value !== null ? StatCategory::from($value) : null;
    }

    public function setLastPostedCategoryForPeriod(StatsPeriod $period, StatCategory $category): static
    {
        // Reassign a new array rather than mutate in place — Doctrine's json-column
        // change-tracking needs a new array instance to notice the field changed at all.
        $map = $this->statPostRotation;
        $map[$period->value] = $category->value;
        $this->statPostRotation = $map;

        return $this;
    }

    /** Clears rotation state for every period — test/ops convenience, not used by the cron path itself. */
    public function resetStatPostRotation(): static
    {
        $this->statPostRotation = [];

        return $this;
    }

    /**
     * Admin-editable auto-post schedule per period tier, keyed by StatsPeriod::value
     * => {enabled: bool, intervalHours: int}. Checked by app:post-community-stat-tick
     * (run frequently by cron) against statPostLastRunAt to decide whether a period
     * is due — this is what lets cadence change from the admin UI without a redeploy;
     * the OS crontab itself only ever invokes the tick command on a fixed, fine-grained
     * schedule (see Dockerfile).
     */
    #[ORM\Column(type: 'json')]
    private array $statPostSchedule = [];

    /**
     * Last time app:post-community-stat-tick actually ran (attempted) app:post-community-stat
     * for each period, keyed by StatsPeriod::value => ISO 8601 string. Recorded regardless of
     * whether that attempt found active connections or posted successfully — a transient
     * failure should wait a full interval before retrying, same as any other tick.
     */
    #[ORM\Column(type: 'json')]
    private array $statPostLastRunAt = [];

    /**
     * Plain accessor pair for ConfigImportExportService — unlike statPostRotation/
     * statPostLastRunAt (pure runtime state, denied from export), statPostSchedule is a
     * deliberate admin choice and belongs in a config export/import round-trip like any
     * other setting.
     */
    public function getStatPostSchedule(): array { return $this->statPostSchedule; }
    public function setStatPostSchedule(array $v): static { $this->statPostSchedule = $v; return $this; }

    public function isAutoPostEnabled(StatsPeriod $period): bool
    {
        return (bool) ($this->statPostSchedule[$period->value]['enabled'] ?? false);
    }

    public function getAutoPostIntervalHours(StatsPeriod $period): int
    {
        return (int) ($this->statPostSchedule[$period->value]['intervalHours'] ?? 24);
    }

    public function setAutoPostSchedule(StatsPeriod $period, bool $enabled, int $intervalHours): static
    {
        $schedule = $this->statPostSchedule;
        $schedule[$period->value] = ['enabled' => $enabled, 'intervalHours' => max(1, $intervalHours)];
        $this->statPostSchedule = $schedule;

        return $this;
    }

    public function getLastAutoPostRunAt(StatsPeriod $period): ?\DateTimeImmutable
    {
        $value = $this->statPostLastRunAt[$period->value] ?? null;

        return $value !== null ? new \DateTimeImmutable($value) : null;
    }

    public function markAutoPostRun(StatsPeriod $period, \DateTimeImmutable $at): static
    {
        $map = $this->statPostLastRunAt;
        $map[$period->value] = $at->format(DATE_ATOM);
        $this->statPostLastRunAt = $map;

        return $this;
    }

    /** True if this period is enabled and its configured interval has elapsed since it last ran. */
    public function isAutoPostDue(StatsPeriod $period, \DateTimeImmutable $now): bool
    {
        if (!$this->isAutoPostEnabled($period)) {
            return false;
        }

        $lastRun = $this->getLastAutoPostRunAt($period);
        if ($lastRun === null) {
            return true;
        }

        return $lastRun->modify('+' . $this->getAutoPostIntervalHours($period) . ' hours') <= $now;
    }

    /** Clears schedule + last-run state for every period — test/ops convenience. */
    public function resetAutoPostSchedule(): static
    {
        $this->statPostSchedule = [];
        $this->statPostLastRunAt = [];

        return $this;
    }

    // ── Morale / Motivation ───────────────────────────────────────────────
    //
    // Engine constants for the client's weekly morale drift and motivation tick. Each
    // field is served under the identical key by GET /api/game-config; the client falls
    // back to its own DEFAULT_GAME_CONFIG for anything absent, so these defaults mirror
    // those and changing nothing here changes nothing in the game.

    /** Morale a player drifts back to each week. Default: 65 */
    #[ORM\Column(type: 'integer', options: ['default' => 65])]
    private int $moraleNormalLevel = 65;

    /** Share of the gap to normal a player ABOVE normal loses each week (0–1). Default: 0.15 */
    #[ORM\Column(type: 'float', options: ['default' => 0.15])]
    private float $moraleDriftAboveNormalPerWeek = 0.15;

    /** Share of the gap to normal a player BELOW normal recovers each week (0–1). Default: 0.05 */
    #[ORM\Column(type: 'float', options: ['default' => 0.05])]
    private float $moraleDriftBelowNormalPerWeek = 0.05;

    /** Share of the gap to a player's personality baseline motivation that closes each week (0–1). Default: 0.12 */
    #[ORM\Column(type: 'float', options: ['default' => 0.12])]
    private float $motivationReversionPerWeek = 0.12;

    /** Weekly motivation for a regular starter, scaled down for fewer starts. Default: 1.6 */
    #[ORM\Column(type: 'float', options: ['default' => 1.6])]
    private float $motivationGameTimeBonus = 1.6;

    /** Share of the season's matches started that earns the full bonus (0–1). Default: 0.75 */
    #[ORM\Column(type: 'float', options: ['default' => 0.75])]
    private float $motivationGameTimeBonusFullShare = 0.75;

    /** How many recent results make up team form. Default: 5 */
    #[ORM\Column(type: 'integer', options: ['default' => 5])]
    private int $motivationTeamFormMatches = 5;

    /** Weekly motivation for a perfect run of form. Default: 1.5 */
    #[ORM\Column(type: 'float', options: ['default' => 1.5])]
    private float $motivationTeamFormMaxBonus = 1.5;

    /** Weekly motivation lost for a run with no points. Default: 1.0 */
    #[ORM\Column(type: 'float', options: ['default' => 1.0])]
    private float $motivationTeamFormMaxPenalty = 1.0;

    /** Points share (0–1) where team form is neither a lift nor a drain. Default: 1/3 (a point a game) */
    #[ORM\Column(type: 'float', options: ['default' => 0.3333])]
    private float $motivationTeamFormNeutralPpg = 0.3333;

    /** Fit the squad's role expectations into the 11 starts a match offers. Default: true */
    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $motivationShareStartsAcrossSquad = true;

    /**
     * Share (0–1) of the weekly "short of minutes" motivation drain each squad role takes.
     * Keys must match the six role slugs exactly.
     */
    #[ORM\Column(type: 'json')]
    private array $motivationGameTimePenaltyWeightByRole = self::DEFAULT_MOTIVATION_GAME_TIME_PENALTY_WEIGHT_BY_ROLE;

    public const DEFAULT_MOTIVATION_GAME_TIME_PENALTY_WEIGHT_BY_ROLE = [
        'star_player'  => 1.0,
        'important'    => 1.0,
        'first_team'   => 1.0,
        'squad_player' => 0.5,
        'backup'       => 0.0,
        'prospect'     => 0.0,
    ];

    /** Motivation lift when any promise is made to a player, at ambition 1. Default: 30 */
    #[ORM\Column(type: 'integer', options: ['default' => 30])]
    private int $playerPromiseGrantMotivationMin = 30;

    /** Motivation lift when any promise is made to a player, at ambition 20. Default: 40 */
    #[ORM\Column(type: 'integer', options: ['default' => 40])]
    private int $playerPromiseGrantMotivationMax = 40;

    /** Motivation lost when a game-time promise is broken. Default: -40 */
    #[ORM\Column(type: 'integer', options: ['default' => -40])]
    private int $gametimePromiseBrokenMotivationDelta = -40;

    /** Motivation lost when a contract promise to a player is broken. Default: -40 */
    #[ORM\Column(type: 'integer', options: ['default' => -40])]
    private int $playerContractPromiseBrokenMotivationDelta = -40;

    public function getMoraleNormalLevel(): int { return $this->moraleNormalLevel; }
    public function setMoraleNormalLevel(int $v): static { $this->moraleNormalLevel = max(0, min(100, $v)); return $this; }
    public function getMoraleDriftAboveNormalPerWeek(): float { return $this->moraleDriftAboveNormalPerWeek; }
    public function setMoraleDriftAboveNormalPerWeek(float $v): static { $this->moraleDriftAboveNormalPerWeek = max(0.0, min(1.0, $v)); return $this; }
    public function getMoraleDriftBelowNormalPerWeek(): float { return $this->moraleDriftBelowNormalPerWeek; }
    public function setMoraleDriftBelowNormalPerWeek(float $v): static { $this->moraleDriftBelowNormalPerWeek = max(0.0, min(1.0, $v)); return $this; }
    public function getMotivationReversionPerWeek(): float { return $this->motivationReversionPerWeek; }
    public function setMotivationReversionPerWeek(float $v): static { $this->motivationReversionPerWeek = max(0.0, min(1.0, $v)); return $this; }
    public function getMotivationGameTimeBonus(): float { return $this->motivationGameTimeBonus; }
    public function setMotivationGameTimeBonus(float $v): static { $this->motivationGameTimeBonus = max(0.0, min(10.0, $v)); return $this; }
    public function getMotivationGameTimeBonusFullShare(): float { return $this->motivationGameTimeBonusFullShare; }
    public function setMotivationGameTimeBonusFullShare(float $v): static { $this->motivationGameTimeBonusFullShare = max(0.01, min(1.0, $v)); return $this; }
    public function getMotivationTeamFormMatches(): int { return $this->motivationTeamFormMatches; }
    public function setMotivationTeamFormMatches(int $v): static { $this->motivationTeamFormMatches = max(1, min(20, $v)); return $this; }
    public function getMotivationTeamFormMaxBonus(): float { return $this->motivationTeamFormMaxBonus; }
    public function setMotivationTeamFormMaxBonus(float $v): static { $this->motivationTeamFormMaxBonus = max(0.0, min(10.0, $v)); return $this; }
    public function getMotivationTeamFormMaxPenalty(): float { return $this->motivationTeamFormMaxPenalty; }
    public function setMotivationTeamFormMaxPenalty(float $v): static { $this->motivationTeamFormMaxPenalty = max(0.0, min(10.0, $v)); return $this; }
    public function getMotivationTeamFormNeutralPpg(): float { return $this->motivationTeamFormNeutralPpg; }
    public function setMotivationTeamFormNeutralPpg(float $v): static { $this->motivationTeamFormNeutralPpg = max(0.01, min(0.99, $v)); return $this; }
    public function isMotivationShareStartsAcrossSquad(): bool { return $this->motivationShareStartsAcrossSquad; }
    public function setMotivationShareStartsAcrossSquad(bool $v): static { $this->motivationShareStartsAcrossSquad = $v; return $this; }

    /** @return array<string, float> always all six roles, missing ones at their default */
    public function getMotivationGameTimePenaltyWeightByRole(): array
    {
        $out = [];
        foreach (self::DEFAULT_MOTIVATION_GAME_TIME_PENALTY_WEIGHT_BY_ROLE as $role => $default) {
            $out[$role] = (float) ($this->motivationGameTimePenaltyWeightByRole[$role] ?? $default);
        }
        return $out;
    }

    /** @param array<string, mixed> $v unknown keys are dropped; each weight is clamped to 0–1 */
    public function setMotivationGameTimePenaltyWeightByRole(array $v): static
    {
        $clean = [];
        foreach (self::DEFAULT_MOTIVATION_GAME_TIME_PENALTY_WEIGHT_BY_ROLE as $role => $default) {
            $clean[$role] = isset($v[$role]) && is_numeric($v[$role])
                ? max(0.0, min(1.0, (float) $v[$role]))
                : $default;
        }
        $this->motivationGameTimePenaltyWeightByRole = $clean;
        return $this;
    }

    public function getPlayerPromiseGrantMotivationMin(): int { return $this->playerPromiseGrantMotivationMin; }
    public function setPlayerPromiseGrantMotivationMin(int $v): static { $this->playerPromiseGrantMotivationMin = max(0, min(100, $v)); return $this; }
    public function getPlayerPromiseGrantMotivationMax(): int { return $this->playerPromiseGrantMotivationMax; }
    public function setPlayerPromiseGrantMotivationMax(int $v): static { $this->playerPromiseGrantMotivationMax = max(0, min(100, $v)); return $this; }
    public function getGametimePromiseBrokenMotivationDelta(): int { return $this->gametimePromiseBrokenMotivationDelta; }
    public function setGametimePromiseBrokenMotivationDelta(int $v): static { $this->gametimePromiseBrokenMotivationDelta = max(-100, min(0, $v)); return $this; }
    public function getPlayerContractPromiseBrokenMotivationDelta(): int { return $this->playerContractPromiseBrokenMotivationDelta; }
    public function setPlayerContractPromiseBrokenMotivationDelta(int $v): static { $this->playerContractPromiseBrokenMotivationDelta = max(-100, min(0, $v)); return $this; }

    // ── Morale / Motivation: effects, promises, staff ─────────────────────
    //
    // The rest of the client's morale and motivation dials, so every one of them is tunable
    // from the Morale / Motivation group in Game config. Served under identical keys by
    // GET /api/game-config; defaults mirror DEFAULT_GAME_CONFIG, so nothing moves until an
    // admin changes a value.

    /** Morale at or above which development runs at full rate (×1). Default: 60 */
    #[ORM\Column(type: 'integer', options: ['default' => 60])]
    private int $moraleDevelopmentThresholdFull = 60;

    /** Morale at or above which the mid multiplier applies. Default: 35 */
    #[ORM\Column(type: 'integer', options: ['default' => 35])]
    private int $moraleDevelopmentThresholdMid = 35;

    /** Development multiplier between the mid and full thresholds. Default: 0.6 */
    #[ORM\Column(type: 'float', options: ['default' => 0.6])]
    private float $moraleDevelopmentMultiplierMid = 0.6;

    /** Development multiplier below the mid threshold. Default: 0.2 */
    #[ORM\Column(type: 'float', options: ['default' => 0.2])]
    private float $moraleDevelopmentMultiplierLow = 0.2;

    /** Motivation at or above which the high multipliers apply. Default: 75 */
    #[ORM\Column(type: 'integer', options: ['default' => 75])]
    private int $motivationHighThreshold = 75;

    /** Motivation at or above which the mid multipliers apply. Default: 40 */
    #[ORM\Column(type: 'integer', options: ['default' => 40])]
    private int $motivationMidThreshold = 40;

    /** Development multiplier when motivation is high. Default: 1.2 */
    #[ORM\Column(type: 'float', options: ['default' => 1.2])]
    private float $motivationHighMultiplier = 1.2;

    /** Development multiplier when motivation is mid. Default: 1.0 */
    #[ORM\Column(type: 'float', options: ['default' => 1.0])]
    private float $motivationMidMultiplier = 1.0;

    /** Development multiplier when motivation is below the mid threshold. Default: 0.75 */
    #[ORM\Column(type: 'float', options: ['default' => 0.75])]
    private float $motivationLowMultiplier = 0.75;

    /** Match performance multiplier cap for very high motivation. Default: 1.15 */
    #[ORM\Column(type: 'float', options: ['default' => 1.15])]
    private float $motivationPerformanceHighMultiplier = 1.15;

    /** Match performance multiplier for low motivation. Default: 0.85 */
    #[ORM\Column(type: 'float', options: ['default' => 0.85])]
    private float $motivationPerformanceLowMultiplier = 0.85;

    /** Match performance multiplier for very low motivation. Default: 0.70 */
    #[ORM\Column(type: 'float', options: ['default' => 0.7])]
    private float $motivationPerformanceVeryLowMultiplier = 0.7;

    /** Motivation gained when a game-time promise is honoured. Default: 8 */
    #[ORM\Column(type: 'integer', options: ['default' => 8])]
    private int $gametimePromiseKeptMotivationDelta = 8;

    /** Morale gained when a game-time promise is kept. Default: 10 */
    #[ORM\Column(type: 'integer', options: ['default' => 10])]
    private int $gametimePromiseKeptMoraleDelta = 10;

    /** Morale change when a game-time promise is broken. Default: -20 */
    #[ORM\Column(type: 'integer', options: ['default' => -20])]
    private int $gametimePromiseBrokenMoraleDelta = -20;

    /** Weekly motivation change while a contract role guarantee is in breach, before ambition scaling. Default: -2 */
    #[ORM\Column(type: 'integer', options: ['default' => -2])]
    private int $contractBreachMotivationDelta = -2;

    /** Share (0–1) of a disgruntled player's motivation hit that spreads to the rest of their clique. Default: 0.3 */
    #[ORM\Column(type: 'float', options: ['default' => 0.3])]
    private float $cliqueMotivationBleedShare = 0.3;

    /** Staff morale gained on a win while morale is in the low band. Default: 10 */
    #[ORM\Column(type: 'integer', options: ['default' => 10])]
    private int $staffResultMoraleWinLow = 10;

    /** Staff morale gained on a win while morale is in the mid band. Default: 5 */
    #[ORM\Column(type: 'integer', options: ['default' => 5])]
    private int $staffResultMoraleWinMid = 5;

    /** Staff morale gained on a win above the mid band. Default: 2 */
    #[ORM\Column(type: 'integer', options: ['default' => 2])]
    private int $staffResultMoraleWinHigh = 2;

    /** Staff morale gained on a draw while morale is in the low band. Default: 5 */
    #[ORM\Column(type: 'integer', options: ['default' => 5])]
    private int $staffResultMoraleDrawLow = 5;

    /** Staff morale gained on a draw while morale is in the mid band. Default: 3 */
    #[ORM\Column(type: 'integer', options: ['default' => 3])]
    private int $staffResultMoraleDrawMid = 3;

    /** Staff morale gained on a draw above the mid band. Default: 1 */
    #[ORM\Column(type: 'integer', options: ['default' => 1])]
    private int $staffResultMoraleDrawHigh = 1;

    /** Highest morale (inclusive) that counts as the low band. Default: 50 */
    #[ORM\Column(type: 'integer', options: ['default' => 50])]
    private int $staffResultMoraleLowBandMax = 50;

    /** Highest morale (inclusive) that counts as the mid band. Default: 80 */
    #[ORM\Column(type: 'integer', options: ['default' => 80])]
    private int $staffResultMoraleMidBandMax = 80;

    /** Manager motivation the weekly drift pulls back toward. Default: 60 */
    #[ORM\Column(type: 'integer', options: ['default' => 60])]
    private int $managerMotivationBaseline = 60;

    /** Points of manager motivation recovered or shed toward the baseline each week. Default: 2 */
    #[ORM\Column(type: 'integer', options: ['default' => 2])]
    private int $managerMotivationWeeklyDrift = 2;

    public function getMoraleDevelopmentThresholdFull(): int { return $this->moraleDevelopmentThresholdFull; }
    public function setMoraleDevelopmentThresholdFull(int $v): static { $this->moraleDevelopmentThresholdFull = max(0, min(100, $v)); return $this; }
    public function getMoraleDevelopmentThresholdMid(): int { return $this->moraleDevelopmentThresholdMid; }
    public function setMoraleDevelopmentThresholdMid(int $v): static { $this->moraleDevelopmentThresholdMid = max(0, min(100, $v)); return $this; }
    public function getMoraleDevelopmentMultiplierMid(): float { return $this->moraleDevelopmentMultiplierMid; }
    public function setMoraleDevelopmentMultiplierMid(float $v): static { $this->moraleDevelopmentMultiplierMid = max(0.0, min(2.0, $v)); return $this; }
    public function getMoraleDevelopmentMultiplierLow(): float { return $this->moraleDevelopmentMultiplierLow; }
    public function setMoraleDevelopmentMultiplierLow(float $v): static { $this->moraleDevelopmentMultiplierLow = max(0.0, min(2.0, $v)); return $this; }
    public function getMotivationHighThreshold(): int { return $this->motivationHighThreshold; }
    public function setMotivationHighThreshold(int $v): static { $this->motivationHighThreshold = max(0, min(100, $v)); return $this; }
    public function getMotivationMidThreshold(): int { return $this->motivationMidThreshold; }
    public function setMotivationMidThreshold(int $v): static { $this->motivationMidThreshold = max(0, min(100, $v)); return $this; }
    public function getMotivationHighMultiplier(): float { return $this->motivationHighMultiplier; }
    public function setMotivationHighMultiplier(float $v): static { $this->motivationHighMultiplier = max(0.0, min(3.0, $v)); return $this; }
    public function getMotivationMidMultiplier(): float { return $this->motivationMidMultiplier; }
    public function setMotivationMidMultiplier(float $v): static { $this->motivationMidMultiplier = max(0.0, min(3.0, $v)); return $this; }
    public function getMotivationLowMultiplier(): float { return $this->motivationLowMultiplier; }
    public function setMotivationLowMultiplier(float $v): static { $this->motivationLowMultiplier = max(0.0, min(3.0, $v)); return $this; }
    public function getMotivationPerformanceHighMultiplier(): float { return $this->motivationPerformanceHighMultiplier; }
    public function setMotivationPerformanceHighMultiplier(float $v): static { $this->motivationPerformanceHighMultiplier = max(0.0, min(2.0, $v)); return $this; }
    public function getMotivationPerformanceLowMultiplier(): float { return $this->motivationPerformanceLowMultiplier; }
    public function setMotivationPerformanceLowMultiplier(float $v): static { $this->motivationPerformanceLowMultiplier = max(0.0, min(2.0, $v)); return $this; }
    public function getMotivationPerformanceVeryLowMultiplier(): float { return $this->motivationPerformanceVeryLowMultiplier; }
    public function setMotivationPerformanceVeryLowMultiplier(float $v): static { $this->motivationPerformanceVeryLowMultiplier = max(0.0, min(2.0, $v)); return $this; }
    public function getGametimePromiseKeptMotivationDelta(): int { return $this->gametimePromiseKeptMotivationDelta; }
    public function setGametimePromiseKeptMotivationDelta(int $v): static { $this->gametimePromiseKeptMotivationDelta = max(0, min(100, $v)); return $this; }
    public function getGametimePromiseKeptMoraleDelta(): int { return $this->gametimePromiseKeptMoraleDelta; }
    public function setGametimePromiseKeptMoraleDelta(int $v): static { $this->gametimePromiseKeptMoraleDelta = max(0, min(100, $v)); return $this; }
    public function getGametimePromiseBrokenMoraleDelta(): int { return $this->gametimePromiseBrokenMoraleDelta; }
    public function setGametimePromiseBrokenMoraleDelta(int $v): static { $this->gametimePromiseBrokenMoraleDelta = max(-100, min(0, $v)); return $this; }
    public function getContractBreachMotivationDelta(): int { return $this->contractBreachMotivationDelta; }
    public function setContractBreachMotivationDelta(int $v): static { $this->contractBreachMotivationDelta = max(-100, min(0, $v)); return $this; }
    public function getCliqueMotivationBleedShare(): float { return $this->cliqueMotivationBleedShare; }
    public function setCliqueMotivationBleedShare(float $v): static { $this->cliqueMotivationBleedShare = max(0.0, min(1.0, $v)); return $this; }
    public function getStaffResultMoraleWinLow(): int { return $this->staffResultMoraleWinLow; }
    public function setStaffResultMoraleWinLow(int $v): static { $this->staffResultMoraleWinLow = max(0, min(100, $v)); return $this; }
    public function getStaffResultMoraleWinMid(): int { return $this->staffResultMoraleWinMid; }
    public function setStaffResultMoraleWinMid(int $v): static { $this->staffResultMoraleWinMid = max(0, min(100, $v)); return $this; }
    public function getStaffResultMoraleWinHigh(): int { return $this->staffResultMoraleWinHigh; }
    public function setStaffResultMoraleWinHigh(int $v): static { $this->staffResultMoraleWinHigh = max(0, min(100, $v)); return $this; }
    public function getStaffResultMoraleDrawLow(): int { return $this->staffResultMoraleDrawLow; }
    public function setStaffResultMoraleDrawLow(int $v): static { $this->staffResultMoraleDrawLow = max(0, min(100, $v)); return $this; }
    public function getStaffResultMoraleDrawMid(): int { return $this->staffResultMoraleDrawMid; }
    public function setStaffResultMoraleDrawMid(int $v): static { $this->staffResultMoraleDrawMid = max(0, min(100, $v)); return $this; }
    public function getStaffResultMoraleDrawHigh(): int { return $this->staffResultMoraleDrawHigh; }
    public function setStaffResultMoraleDrawHigh(int $v): static { $this->staffResultMoraleDrawHigh = max(0, min(100, $v)); return $this; }
    public function getStaffResultMoraleLowBandMax(): int { return $this->staffResultMoraleLowBandMax; }
    public function setStaffResultMoraleLowBandMax(int $v): static { $this->staffResultMoraleLowBandMax = max(0, min(100, $v)); return $this; }
    public function getStaffResultMoraleMidBandMax(): int { return $this->staffResultMoraleMidBandMax; }
    public function setStaffResultMoraleMidBandMax(int $v): static { $this->staffResultMoraleMidBandMax = max(0, min(100, $v)); return $this; }
    public function getManagerMotivationBaseline(): int { return $this->managerMotivationBaseline; }
    public function setManagerMotivationBaseline(int $v): static { $this->managerMotivationBaseline = max(0, min(100, $v)); return $this; }
    public function getManagerMotivationWeeklyDrift(): int { return $this->managerMotivationWeeklyDrift; }
    public function setManagerMotivationWeeklyDrift(int $v): static { $this->managerMotivationWeeklyDrift = max(0, min(20, $v)); return $this; }

    // ── Client engine tuning (2026-11-25) ─────────────────────────────────────────────────

    /**
     * Admin overrides for the engine tuning keys declared in ClientTuningCatalogue — the
     * settings the app used to hold only in its own DEFAULT_GAME_CONFIG. Holds only keys an
     * admin has changed; everything else resolves to the catalogue default (which equals the
     * app's), so an empty object means "exactly what the app shipped with".
     *
     * @var array<string, mixed>
     */
    #[ORM\Column(type: 'json', options: ['default' => '{}'])]
    private array $clientTuning = [];

    /** @return array<string, mixed> stored overrides only */
    public function getClientTuning(): array { return $this->clientTuning; }

    /** @param array<string, mixed> $v overrides; unknown keys and wrong types are dropped */
    public function setClientTuning(array $v): static
    {
        $clean = [];
        foreach ($v as $key => $value) {
            $type = \App\Service\ClientTuningCatalogue::KEYS[$key]['type'] ?? null;
            if ($type !== null && \App\Service\ClientTuningCatalogue::fits($type, $value, $key)) {
                $clean[$key] = $value;
            }
        }
        $this->clientTuning = $clean;
        return $this;
    }

    /** @return array<string, mixed> every catalogue key, overrides applied — what the API serves */
    public function getResolvedClientTuning(): array
    {
        return \App\Service\ClientTuningCatalogue::resolve($this->clientTuning);
    }
}
