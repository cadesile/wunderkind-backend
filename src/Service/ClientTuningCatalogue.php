<?php

namespace App\Service;

/**
 * Engine tuning keys that the app used to hold only in its own code (`DEFAULT_GAME_CONFIG`).
 *
 * Owner, 2026-11-25: move every setting the app had but the backend did not serve into the
 * backend game config, so the bundled offline defaults (generated from `GET /api/game-config`
 * at build time) and the live config carry them, and an admin can tune them without an app
 * release.
 *
 * ## Why a catalogue + one JSON column, not 109 columns
 *
 * Every key here is a client-side dial the server never reads. A column per key would mean
 * 109 properties, getters, setters, migration lines, save-action lines and template rows kept
 * in step by hand. Instead each key is declared once below with its type and default, stored
 * in `game_config.client_tuning` (JSON), and the admin page, the save action and the API all
 * loop over this list. An unset key resolves to its default, so the stored JSON only holds
 * what an admin has actually changed, and adding a key is one line here.
 *
 * ⚠️ **Every default must equal the app's `DEFAULT_GAME_CONFIG`.** They were generated from it
 * on 2026-11-25, so serving them changes nothing in game until an admin moves a dial.
 *
 * Types: `int`, `float`, `bool`, `json` (an array or object, edited as JSON in the admin),
 * `choice` (one of the key's `options` strings, edited as a select).
 */
final class ClientTuningCatalogue
{
    /** Admin page sections, in display order. */
    public const GROUPS = [
        'relationships'       => 'Relationships & Promises',
        'injuries-cards'      => 'Injuries & Cards',
        'scouting-dof'        => 'Scouting & Director of Football',
        'staff-workload'      => 'Facility Manager Workload',
        'transfers-contracts' => 'Transfers, Values & Contracts',
        'manager-mandate'     => 'Manager & Mandate',
        'economy'             => 'Economy Shares',
        'facility-costs'      => 'Facility Running Costs',
        'player-reputation'   => 'Player Reputation',
        'youth-development'   => 'Youth & Development',
        'npc-clubs'           => 'NPC Clubs',
        'staff-retirement'    => 'Staff Retirement',
        'pa-memos'            => 'Personal Assistant Memos',
        'new-players'         => 'New Players',
        'exchange'            => 'Transfer Exchange',
        'wages'               => 'Wages',
        'staff-requests'      => 'Key Staff Requests',
        'tournament-cards'    => 'Tournament Cards',
        'telemetry'           => 'Telemetry',
    ];

    public const KEYS = [
        // Courtney, 2026-12-25. Read by the SERVER (CompetitionProvisionInstancesCommand) when a cup
        // opens; the app reads the cup's own cardsPerRound, never this.
        'tournamentCardsPerRound' => ['group' => 'tournament-cards', 'type' => 'int', 'default' => 1, 'label' => 'CARDS PER ROUND', 'help' => 'How many tournament cards a club may play in each round of a cup, 0 to 5. A tournament template can set its own. Applies to cups opened from now on; a cup already open keeps the value it opened with. Default 1.'],
        // Key staff requests (Courtney, 2026-12-20): the owner asks a key staff member for something on
        // their TALK tab; if they sign, it is a promise they owe the owner. The app reads all of these;
        // absent = these same defaults.
        'staffRequestRefusalCooldownWeeks' => ['group' => 'staff-requests', 'type' => 'int', 'default' => 10, 'label' => 'COOLDOWN AFTER A REFUSAL (WEEKS)', 'help' => 'Weeks before the owner can ask the same staff member for anything again after they refused. A counter-offer has no cooldown. Default 10.'],
        'staffRequestKeptMoraleDelta' => ['group' => 'staff-requests', 'type' => 'int', 'default' => 8, 'label' => 'KEPT REQUEST MORALE', 'help' => 'Staff member\'s morale change when they keep a request they signed. Their owner bond also rises (promise kept). Default 8.'],
        'staffRequestBrokenMoraleDelta' => ['group' => 'staff-requests', 'type' => 'int', 'default' => -12, 'label' => 'BROKEN REQUEST MORALE', 'help' => 'Staff member\'s morale change when they break a request they signed. Their owner bond also falls (promise broken). Default -12.'],
        'staffRequestMeddleMoraleDelta' => ['group' => 'staff-requests', 'type' => 'int', 'default' => -3, 'label' => 'MEDDLING MORALE (ON SIGNING)', 'help' => 'Morale change when a manager signs a tactics request: he agreed, but nobody likes being told how to play. Default -3.'],
        'staffRequestTacticsMinFit' => ['group' => 'staff-requests', 'type' => 'int', 'default' => 45, 'label' => 'TACTICS: LOWEST SQUAD FIT HE ACCEPTS', 'help' => 'The manager refuses a formation or style when his read of how the squad fits it (0–100) is below this, after morale and his bond with the owner move it. Higher = harder to persuade. Default 45.'],
        'staffRequestTacticsPreferencePenalty' => ['group' => 'staff-requests', 'type' => 'int', 'default' => 15, 'label' => 'TACTICS: OWN-PREFERENCE PENALTY', 'help' => 'Taken off his fit score when he holds the "pick the starting XI" or "set tactics" duty and the request moves away from his own preferred formation or style. Default 15.'],
        'staffRequestTacticsLossStreak' => ['group' => 'staff-requests', 'type' => 'int', 'default' => 3, 'label' => 'TACTICS: LOSSES IN A ROW BEFORE HE REVERTS', 'help' => 'League defeats in a row under the requested formation/style after which the manager goes back to his own way, breaking the request. Default 3.'],
        'staffRequestNoneReminderWeeks' => ['group' => 'staff-requests', 'type' => 'int', 'default' => 8, 'label' => 'PA REMINDER: WEEKS WITHOUT A REQUEST', 'help' => 'The PA reminds the owner they can make demands of key staff when none of them has owed the owner a request for this many weeks. Repeats no more often than this. 0 = never. Default 8.'],
        'staffRequestResultsAmbition' => ['group' => 'staff-requests', 'type' => 'int', 'default' => 10, 'label' => 'RESULTS: WIN-RATE POINTS HE THINKS HE CAN ADD', 'help' => 'Manager results request. What he believes the squad can reach = recent win rate + this + 1.5 x (starting XI rating minus the tier average), nudged by morale and bond, less 0.5 per game beyond 5. A target above it gets a lower counter-offer or a refusal. Default 10.'],
        'staffRequestSquadPremiumPct' => ['group' => 'staff-requests', 'type' => 'int', 'default' => 25, 'label' => 'SQUAD: COST PREMIUM PER UPGRADE %', 'help' => 'DoF strengthen-the-squad request. His cost estimate per player = the squad\'s median transfer value plus this %. If his pot holds less than the total he asks for the difference instead of signing up. Default 25.'],
        'staffRequestPlayMinScore' => ['group' => 'staff-requests', 'type' => 'int', 'default' => 45, 'label' => 'PLAY A PLAYER: SCORE TO SAY YES', 'help' => 'Manager play-a-player request. Score = 70 + 1.5 x (player rating minus his weakest starter in that position, on the club\'s read) + (morale - 50)/5 + owner bond/10 - 20 x (starts asked / games) - 1 per game beyond 5. At or above this he signs; below it he offers fewer starts or refuses. Default 45.'],
        'staffRequestPlayMeddleMoraleDelta' => ['group' => 'staff-requests', 'type' => 'int', 'default' => -6, 'label' => 'PLAY A PLAYER: MANAGER MORALE ON YES', 'help' => 'Morale the Manager loses when he agrees to start a player for the owner. Larger than other meddling: being told who to pick stings. Default -6.'],
        'staffRequestPlayMaxGap' => ['group' => 'staff-requests', 'type' => 'int', 'default' => 10, 'label' => 'PLAY A PLAYER: MAX RATING GAP', 'help' => 'He refuses outright when the player rates more than this many points below the weakest starter he picks in that position. Default 10.'],
        'staffRequestPlayMinBond' => ['group' => 'staff-requests', 'type' => 'int', 'default' => -20, 'label' => 'PLAY A PLAYER: MIN OWNER BOND', 'help' => 'He refuses outright when his bond with the owner is below this (-100 to 100). Default -20.'],
        'staffRequestReplaceProtectBond' => ['group' => 'staff-requests', 'type' => 'int', 'default' => 40, 'label' => 'REPLACE: BOND THAT PROTECTS SOMEONE', 'help' => 'Replacement requests (the Chairman replaces the DoF or FM, the DoF improves the coaching staff). The Chairman refuses, and the DoF leaves that coach alone, when their own bond with the person is at least this (-100 to 100). Close friends of a replaced person lose a little morale. Default 40.'],
        'staffRequestReplaceManagerMargin' => ['group' => 'staff-requests', 'type' => 'int', 'default' => 0, 'label' => 'REPLACE: MANAGER WIN-RATE MARGIN (OLD APP VERSIONS)', 'help' => 'Only read by app versions that still let the owner ask the DoF to replace the Manager. The DoF refuses when the Manager\'s league win rate over the last 10 games (3 at least) is at or above what the squad should get (33% + 1.5 x (starting XI rating minus the tier average)) plus this many points. Default 0.'],
        // Improve the coaching staff (Courtney, 2027-01-01): the DoF replaces a share of the coaches.
        'staffRequestCoachesMinimalPct' => ['group' => 'staff-requests', 'type' => 'int', 'default' => 25, 'label' => 'COACHES: MINIMAL, % REPLACED', 'help' => 'DoF improve-the-coaches request. Share of the coaching staff replaced with better-rated coaches at MINIMAL, rounded up, at least one. A level that comes to no more coaches than the one below it is not offered. Default 25.'],
        'staffRequestCoachesModeratePct' => ['group' => 'staff-requests', 'type' => 'int', 'default' => 50, 'label' => 'COACHES: MODERATE, % REPLACED', 'help' => 'As above, at MODERATE. Default 50.'],
        'staffRequestCoachesExtremePct' => ['group' => 'staff-requests', 'type' => 'int', 'default' => 75, 'label' => 'COACHES: EXTREME, % REPLACED', 'help' => 'As above, at EXTREME. Default 75.'],
        // Wages (Courtney, 2026-12-20): a wage ceiling tied to the economy config, and every new
        // contract anchored to the tier market. Read by the app only; absent = these same defaults.
        'wageCeilingEnabled' => ['group' => 'wages', 'type' => 'bool', 'default' => true, 'label' => 'WAGE CEILING ON', 'help' => 'Untick to remove the per-tier wage ceiling. With it on, no contract (signing, renewal, NPC or yours) can pay more than the ceiling. Default on.'],
        'wageCeilingHeadroomPercent' => ['group' => 'wages', 'type' => 'float', 'default' => 25, 'label' => 'WAGE CEILING HEADROOM %', 'help' => 'Ceiling per tier = the market wage of a player at the top of that tier\'s ability band (country ability ranges), plus this %. Built from the tier\'s wage scale, which the app takes from what the tier\'s clubs earn (sponsors, tickets, TV, prizes), so it moves with the income dials. Default 25.'],
        // Telemetry (Courtney, 2026-12-21): the temporary Finance Snapshot event, sent with each sync.
        'financeSnapshotEnabled' => ['group' => 'telemetry', 'type' => 'bool', 'default' => true, 'label' => 'FINANCE SNAPSHOT ON', 'help' => 'Sends the temporary Finance Snapshot event to Amplitude with each sync (every 4 game weeks): your club, every league and every NPC club\'s money. Untick to stop it once enough data is collected. Default on.'],
        'wageMarketCapPercent' => ['group' => 'wages', 'type' => 'float', 'default' => 10, 'label' => 'MAX % OVER PLAYER MARKET (PER CONTRACT)', 'help' => 'No single contract (signing, renewal, NPC or yours) may pay more than the player\'s own market wage plus this %. 10 = 110% of market. Applies together with the tier ceiling. Off when the wage ceiling is off. Default 10.'],
        // Courtney, 2027-01-02: raise food with tickets and shirts. Read by the app only.
        'foodPricePercent' => ['group' => 'economy', 'type' => 'int', 'default' => 150, 'label' => 'FOOD AND DRINK PRICES (%)', 'help' => 'Level of the advised food and drink price, NPC clubs\' prices and a new club\'s starting price, as a % of the base prices (England: £5, £8, £12 and £20 from Local to Elite). Players\' own food prices in running saves move by the same share the next time the save loads. Fan event costs do not follow it. 100 = prices before 2 January 2027. Default 150.'],
        'wagePremiumFloorPercent' => ['group' => 'wages', 'type' => 'float', 'default' => 0, 'label' => 'WAGE PREMIUM FLOOR %', 'help' => 'The % above market every wage ask starts at. 0 = a club at parity pays the tier market. Was 25 before 2026-12-20. Default 0.'],
        'wagePremiumCeilingPercent' => ['group' => 'wages', 'type' => 'float', 'default' => 25, 'label' => 'WAGE PREMIUM CEILING %', 'help' => 'The most above market a rich club\'s in-form player may ask. Was 50 before 2026-12-20. Default 25.'],
        'wageRichnessFullRatio' => ['group' => 'wages', 'type' => 'float', 'default' => 2, 'label' => 'RICHNESS FULL RATIO', 'help' => 'Club wage scale (from its income wage share, investor money left out) divided by the tier\'s, at which a club counts as fully rich and its players reach the premium ceiling. Above 1. Default 2.'],
        'npcRenewalRepriceEnabled' => ['group' => 'wages', 'type' => 'bool', 'default' => true, 'label' => 'NPC RENEWALS RE-PRICE', 'help' => 'NPC renewals and youth promotions are priced at the club\'s tier market (as yours are). Untick to keep the old wage on renewal. Default on.'],
        // Facility running costs (Courtney, 2026-12-25). The app charges by these and the server's funding
        // estimate reads them too (FacilityUpkeepResolver). The base amount per facility stays on the
        // facility template; the country's economy factor applies on top.
        'facilityUpkeepRowPercents' => ['group' => 'facility-costs', 'type' => 'json', 'default' => [100, 75, 65, 50, 40, 20, 12, 7], 'label' => 'UPKEEP BY DIVISION (%)', 'help' => 'Share of the full upkeep and repair price a club pays, as a JSON list of eight, top of the economy ladder first. It follows the country\'s economy ladder row (World > Economy), not the tier number: a short country\'s bottom division can sit on row 8. Lower it if upkeep is crowding out wages in that division. Anything but eight numbers of 0 or more keeps the default. Default [100, 75, 65, 50, 40, 20, 12, 7].'],
        'facilityUpkeepHighLevelGrowthPercent' => ['group' => 'facility-costs', 'type' => 'float', 'default' => 8, 'label' => 'UPKEEP GROWTH ABOVE LEVEL 10 (%)', 'help' => 'Upkeep grows by half with each level up to 10, then by this % a level. 8 makes level 20 cost about twice level 10. Default 8.'],
        'facilityRepairWeeks' => ['group' => 'facility-costs', 'type' => 'float', 'default' => 5, 'label' => 'FULL REPAIR (WEEKS OF UPKEEP)', 'help' => 'Repairing a facility from 0% to 100% costs this many weeks of its own upkeep; a part repair costs its share. Was 10, at England\'s top rate in every division, before 2026-12-25. Default 5.'],
        // Transfer Exchange (Courtney, 2026-12-20): owner-to-owner player auctions. The server reads
        // these too (ExchangeService) — the app and the auctioneer always agree on the rules.
        'exchangeEnabled' => ['group' => 'exchange', 'type' => 'bool', 'default' => true, 'label' => 'EXCHANGE OPEN', 'help' => 'Untick to close the Transfer Exchange: no new listings, bids or buy nows. Live auctions still end and collect.'],
        'exchangeMinContractWeeksToList' => ['group' => 'exchange', 'type' => 'int', 'default' => 52, 'label' => 'MIN CONTRACT WEEKS TO LIST', 'help' => 'A player needs at least this many weeks left on his contract to be listed. Default 52.'],
        'exchangeContractBlockWeeks' => ['group' => 'exchange', 'type' => 'int', 'default' => 32, 'label' => 'CONTRACT BLOCK WEEKS', 'help' => 'When a listed player\'s contract reaches this many weeks left, the week cannot advance until the owner extends his contract or withdraws him. Default 32.'],
        'exchangeMaxLiveListings' => ['group' => 'exchange', 'type' => 'int', 'default' => 3, 'label' => 'MAX LIVE LISTINGS PER CLUB', 'help' => 'Players one club can have on the Exchange at once. Default 3.'],
        'exchangeMinWeeksSinceSigning' => ['group' => 'exchange', 'type' => 'int', 'default' => 8, 'label' => 'MIN WEEKS SINCE SIGNING', 'help' => 'A player signed (by transfer, free or from the Exchange) in the last N weeks cannot be listed. Default 8.'],
        'exchangeBidStepPercent' => ['group' => 'exchange', 'type' => 'float', 'default' => 5, 'label' => 'BID STEP %', 'help' => 'Each new bid must beat the current one by at least this %, rounded up to the pound. Default 5.'],
        'exchangeLateBidWindowSeconds' => ['group' => 'exchange', 'type' => 'int', 'default' => 120, 'label' => 'LATE BID WINDOW (SECONDS)', 'help' => 'A bid in the last N seconds puts the clock back to N seconds. Default 120.'],
        'exchangeDurationsHours' => ['group' => 'exchange', 'type' => 'json', 'default' => [12, 24, 48, 72], 'label' => 'AUCTION LENGTHS (HOURS)', 'help' => 'Real-world auction lengths the seller can pick, as a JSON list of hours. Default [12, 24, 48, 72].'],
        'exchangeWebsiteMinSales' => ['group' => 'exchange', 'type' => 'int', 'default' => 50, 'label' => 'WEBSITE SHOWS AFTER N SALES', 'help' => 'The website\'s Transfers section (and its menu link) stays hidden until this many Exchange sales have completed. Default 50.'],
        // PA weekly memos (Courtney, 2026-12-08). The app reads both; absent = these same defaults.
        'paTacticalFitCooldownWeeks' => ['group' => 'pa-memos', 'type' => 'int', 'default' => 52, 'label' => 'TACTICAL FIT MEMO COOLDOWN (WEEKS)', 'help' => 'Weeks before the PA\'s "Tactical Analysis: System Incompatibility" memo may repeat while the playing style and manager are unchanged. A new style or manager brings it back after 5 weeks. Minimum 5. Default 52 (one season).'],
        'paSquadReviewGraceWeeks' => ['group' => 'pa-memos', 'type' => 'int', 'default' => 16, 'label' => 'SQUAD REVIEW GRACE (WEEKS)', 'help' => 'First week of a save the PA\'s squad reviews (dressing room, staff morale, academy, system fit) may appear. Default 16.'],
        // Staff retirement (Courtney, 2026-12-05): same shape as the player rule (retirementMinAge/
        // retirementMaxAge/retirementChance). At each season end a staff member aged min..max may retire,
        // the chance rising linearly from 0 at min to `staffRetirementChance` at max; past max they always do.
        'staffRetirementMinAge' => ['group' => 'staff-retirement', 'type' => 'int', 'default' => 50, 'label' => 'STAFF RETIREMENT MIN AGE', 'help' => 'Youngest age a staff member (manager, coach, scout, DoF, FM, chairman) can retire at season end.'],
        'staffRetirementMaxAge' => ['group' => 'staff-retirement', 'type' => 'int', 'default' => 70, 'label' => 'STAFF RETIREMENT MAX AGE', 'help' => 'Staff older than this always retire at season end.'],
        'staffRetirementChance' => ['group' => 'staff-retirement', 'type' => 'float', 'default' => 0.5, 'label' => 'STAFF RETIREMENT CHANCE', 'help' => 'Season-end retirement chance (0–1) at max age. It rises linearly from 0 at min age, so staff near the ceiling are far likelier to go.'],
        'bondPlayerOrganicBaseChance' => ['group' => 'relationships', 'type' => 'float', 'default' => 0.06, 'label' => 'BOND PLAYER ORGANIC BASE CHANCE', 'help' => 'Base weekly chance (0–1) that a pair of team-mates in the matchday squad grow closer, before the compatibility, shared-XI, shared-position and shared-clique multipliers.'],
        'bondPlayerOrganicDelta' => ['group' => 'relationships', 'type' => 'int', 'default' => 2, 'label' => 'BOND PLAYER ORGANIC DELTA', 'help' => 'Bond points added when that roll passes.'],
        'bondPlayerFrictionBaseChance' => ['group' => 'relationships', 'type' => 'float', 'default' => 0.02, 'label' => 'BOND PLAYER FRICTION BASE CHANCE', 'help' => 'Base weekly chance (0–1) that a pair sharing no pitch time falls out, scaled by how volatile the two temperaments are.'],
        'bondPlayerFrictionDelta' => ['group' => 'relationships', 'type' => 'int', 'default' => 2, 'label' => 'BOND PLAYER FRICTION DELTA', 'help' => 'Bond points removed when that roll passes.'],
        'injuryProbabilityFloorFactor' => ['group' => 'injuries-cards', 'type' => 'float', 'default' => 0.25, 'label' => 'INJURY PROBABILITY FLOOR FACTOR', 'help' => 'The smallest fraction of baseInjuryProbability that facilities may leave standing, so a medical build-out can never make injuries IMPOSSIBLE — only rare.'],
        'injuryDurationFloorFactor' => ['group' => 'injuries-cards', 'type' => 'float', 'default' => 0.35, 'label' => 'INJURY DURATION FLOOR FACTOR', 'help' => 'The smallest fraction of an injury\'s rolled duration facilities may leave standing.'],
        'formalShortlistLimit' => ['group' => 'scouting-dof', 'type' => 'int', 'default' => 30, 'label' => 'FORMAL SHORTLIST LIMIT', 'help' => 'Size of the Formal Shortlist — the candidate pool processDofAutoSign walks.'],
        'intelPoolLimit' => ['group' => 'scouting-dof', 'type' => 'int', 'default' => 50, 'label' => 'INTEL POOL LIMIT', 'help' => 'Size of the Intel Pool — unpromoted scout finds, plus candidates parked after a pass.'],
        'dofCandidatePassCooldownWeeks' => ['group' => 'scouting-dof', 'type' => 'int', 'default' => 8, 'label' => 'DOF CANDIDATE PASS COOLDOWN WEEKS', 'help' => 'Weeks before the DOF will reconsider a candidate it passed on, or whose proposal lapsed unanswered.'],
        'dofSigningWillingnessBonus' => ['group' => 'scouting-dof', 'type' => 'int', 'default' => 10, 'label' => 'DOF SIGNING WILLINGNESS BONUS', 'help' => 'Flat bonus added to every DofBrain candidate score — the one honest dial for "how willing is the DOF to put a name forward".'],
        'dofWageBillBreachPenalty' => ['group' => 'scouting-dof', 'type' => 'int', 'default' => -10, 'label' => 'DOF WAGE BILL BREACH PENALTY', 'help' => 'Score penalty when a signing would breach the club\'s wage-bill ceiling.'],
        'dofQualityFloorRatio' => ['group' => 'scouting-dof', 'type' => 'float', 'default' => 0.75, 'label' => 'DOF QUALITY FLOOR RATIO', 'help' => 'Fraction of the tier-peer average OVR that counts as the quality floor.'],
        'dofPositionSurplusTolerance' => ['group' => 'scouting-dof', 'type' => 'int', 'default' => 3, 'label' => 'DOF POSITION SURPLUS TOLERANCE', 'help' => 'How many players above a position\'s formation minimum the DOF tolerates before refusing to buy there at all.'],
        'dofNegotiationAbilityThreshold' => ['group' => 'scouting-dof', 'type' => 'int', 'default' => 70, 'label' => 'DOF NEGOTIATION ABILITY THRESHOLD', 'help' => 'DOF coaching ability above which the director can negotiate a candidate up to their minimum acceptable wage, rather than walking away.'],
        'dofRequireManagerConsent' => ['group' => 'scouting-dof', 'type' => 'bool', 'default' => false, 'label' => 'DOF REQUIRE MANAGER CONSENT', 'help' => 'Whether the manager\'s opinion is a VETO on a DOF signing proposal, or just an opinion shown on the card.'],
        'dofCurationEmergencyFallbackAll' => ['group' => 'scouting-dof', 'type' => 'bool', 'default' => true, 'label' => 'DOF CURATION EMERGENCY FALLBACK ALL', 'help' => 'Whether curation may fall back to ALL directive positions when the ones the squad is actually short of yield no promotable candidate.'],
        'maxSeasonsUnsignedBeforeForcedRetirement' => ['group' => 'transfers-contracts', 'type' => 'int', 'default' => 3, 'label' => 'MAX SEASONS UNSIGNED BEFORE FORCED RETIREMENT', 'help' => 'Seasons a player can sit unsigned on the free transfer list before they are forcibly retired — a duration axis independent of retirementMinAge/retirementMaxAge.'],
        'unsignedRetirementMinAge' => ['group' => 'transfers-contracts', 'type' => 'int', 'default' => 25, 'label' => 'UNSIGNED RETIREMENT MIN AGE', 'help' => 'Age floor for the forced-retirement-while-unsigned rule above: a free agent younger than this is never retired on duration, however long they sit.'],
        'freeAgentWageDecayPerSeasonPct' => ['group' => 'transfers-contracts', 'type' => 'float', 'default' => 0.12, 'label' => 'FREE AGENT WAGE DECAY PER SEASON %', 'help' => 'Fraction a free agent\'s wage/contract expectation decays per season spent unsigned (e.g.'],
        'freeAgentWageDecayFloorPct' => ['group' => 'transfers-contracts', 'type' => 'float', 'default' => 0.4, 'label' => 'FREE AGENT WAGE DECAY FLOOR %', 'help' => 'Floor on the decayed wage expectation, as a fraction of the original (undecayed) expectation — decay never pushes it below this.'],
        'askingPriceJitterPct' => ['group' => 'transfers-contracts', 'type' => 'float', 'default' => 0.15, 'label' => 'ASKING PRICE JITTER %', 'help' => 'Random jitter applied to a club\'s displayed asking price for a player, so the same OVR/age/potential/reputation formula doesn\'t produce an identical number every time.'],
        // Phone speed test at START GAME (Courtney, 2026-12-14): picks a new save's starting processing
        // level. The app reads both; absent = these same defaults (app src/engine/deviceSpeedProbe.ts).
        'deviceProbeFastMaxMs' => ['group' => 'npc-clubs', 'type' => 'int', 'default' => 500, 'label' => 'PHONE SPEED TEST CUT-OFF (MS)', 'help' => 'New games on a phone whose speed test (best JS run + best DB run) takes this long or less start on Focused; slower phones start on Club only. Calibrate at about twice a flagship reading (app Debug › Tools › SPEED TEST; Pixel 249 ms). Default 500.'],
        'slowWeekOfferMs' => ['group' => 'npc-clubs', 'type' => 'int', 'default' => 15000, 'label' => 'SLOW FIRST WEEKS OFFER (MS)', 'help' => 'If a save the speed test put on Focused takes longer than this (median of its first 3 weeks), the player is offered Club only once. Default 15000.'],
        'npcManagerSackWinRateThreshold' => ['group' => 'npc-clubs', 'type' => 'float', 'default' => 0.4, 'label' => 'NPC MANAGER SACK WIN RATE THRESHOLD', 'help' => 'Win rate below which season-end sacking is considered.'],
        'npcManagerSackRelegationProbability' => ['group' => 'npc-clubs', 'type' => 'float', 'default' => 0.7, 'label' => 'NPC MANAGER SACK RELEGATION PROBABILITY', 'help' => 'Probability of sacking after relegation.'],
        'npcManagerSackPoorSeasonProbability' => ['group' => 'npc-clubs', 'type' => 'float', 'default' => 0.4, 'label' => 'NPC MANAGER SACK POOR SEASON PROBABILITY', 'help' => 'Probability of sacking after poor season (bottom half + low win rate).'],
        'npcManagerSackUnderperformProbability' => ['group' => 'npc-clubs', 'type' => 'float', 'default' => 0.15, 'label' => 'NPC MANAGER SACK UNDERPERFORM PROBABILITY', 'help' => 'Probability of sacking after underperforming vs expectations.'],
        'npcTransferBatchSize' => ['group' => 'npc-clubs', 'type' => 'int', 'default' => 120, 'label' => 'NPC TRANSFER BATCH SIZE', 'help' => 'Transfer needs a single window week may action across the whole pyramid.'],
        'npcSearchCachePerBucket' => ['group' => 'npc-clubs', 'type' => 'int', 'default' => 50, 'label' => 'NPC SEARCH CACHE PER BUCKET', 'help' => 'Candidates cached per (position × ability band).'],
        'npcSearchCacheRefreshWeeks' => ['group' => 'npc-clubs', 'type' => 'int', 'default' => 2, 'label' => 'NPC SEARCH CACHE REFRESH WEEKS', 'help' => 'Game weeks between cache refreshes while the window is open.'],
        'npcDevelopmentRotationWeeks' => ['group' => 'npc-clubs', 'type' => 'int', 'default' => 4, 'label' => 'NPC DEVELOPMENT ROTATION WEEKS', 'help' => 'Each NPC club develops once every N weeks (1-8), in its own slot week, by N weeks\' worth, so about 1/N of NPC players are written each week. 1 = every club every week (the old process). Season end settles any part-cycle.'],
        'npcResignCooldownWeeks' => ['group' => 'npc-clubs', 'type' => 'int', 'default' => 52, 'label' => 'NPC RESIGN COOLDOWN WEEKS', 'help' => 'Weeks a player is invisible to NPC clubs after being signed.'],
        'npcEmergencyCooldownWeeks' => ['group' => 'npc-clubs', 'type' => 'int', 'default' => 1, 'label' => 'NPC EMERGENCY COOLDOWN WEEKS', 'help' => 'Weeks a club must wait between emergency recruit attempts while the transfer window is open.'],
        'npcCriticalMaxSignings' => ['group' => 'npc-clubs', 'type' => 'int', 'default' => 3, 'label' => 'NPC CRITICAL MAX SIGNINGS', 'help' => 'Signings a club that cannot name an XI may make in one week outside the transfer window.'],
        'npcMaxDealsPerClubPerWeek' => ['group' => 'npc-clubs', 'type' => 'int', 'default' => 3, 'label' => 'NPC MAX DEALS PER CLUB PER WEEK', 'help' => 'Transfers one club may complete in a single window week.'],
        'npcManagerCrisisGamesWithoutWin' => ['group' => 'npc-clubs', 'type' => 'int', 'default' => 5, 'label' => 'NPC MANAGER CRISIS GAMES WITHOUT WIN', 'help' => 'Consecutive games without a win (from last N) to trigger mid-season crisis.'],
        'npcManagerCrisisSackProbability' => ['group' => 'npc-clubs', 'type' => 'float', 'default' => 0.3, 'label' => 'NPC MANAGER CRISIS SACK PROBABILITY', 'help' => 'Probability of mid-season sacking during crisis.'],
        'npcManagerHoneymoonSeasons' => ['group' => 'npc-clubs', 'type' => 'int', 'default' => 1, 'label' => 'NPC MANAGER HONEYMOON SEASONS', 'help' => 'Seasons in charge required before manager loses honeymoon protection.'],
        'managerAbilityWeight' => ['group' => 'manager-mandate', 'type' => 'float', 'default' => 0.3, 'label' => 'MANAGER ABILITY WEIGHT', 'help' => 'Weight applied to coachingAbility when biasing decision scores.'],
        'managerAbilityNoiseScale' => ['group' => 'manager-mandate', 'type' => 'float', 'default' => 1, 'label' => 'MANAGER ABILITY NOISE SCALE', 'help' => 'Scale factor applied to decision noise based on ability.'],
        'coachAssignReviewWeeks' => ['group' => 'manager-mandate', 'type' => 'int', 'default' => 4, 'label' => 'COACH ASSIGN REVIEW WEEKS', 'help' => 'Manager duty "Assign player coaches": weeks between the manager\'s full review of every player-coach pairing. In other weeks he only gives a coach to players who have none.'],
        'coachAssignSwitchMargin' => ['group' => 'manager-mandate', 'type' => 'float', 'default' => 15.0, 'label' => 'COACH ASSIGN SWITCH MARGIN', 'help' => 'Score bonus a player\'s current coach gets at a review, so a pair only moves for a clearly better match.'],
        'coachAssignSpecialismWeight' => ['group' => 'manager-mandate', 'type' => 'float', 'default' => 1.0, 'label' => 'COACH ASSIGN SPECIALISM WEIGHT', 'help' => 'Weight on specialism fit (0-100: how much of the coach\'s specialism lands on attributes where the player still has room to grow).'],
        'coachAssignAbilityWeight' => ['group' => 'manager-mandate', 'type' => 'float', 'default' => 0.3, 'label' => 'COACH ASSIGN ABILITY WEIGHT', 'help' => 'Weight on coach ability, scored 0-100 within the club\'s own coaching staff.'],
        'coachAssignBondWeight' => ['group' => 'manager-mandate', 'type' => 'float', 'default' => 0.5, 'label' => 'COACH ASSIGN BOND WEIGHT', 'help' => 'Weight on the existing player-coach bond (-100 to 100). Keeps established pairs together.'],
        'coachAssignNoiseMax' => ['group' => 'manager-mandate', 'type' => 'float', 'default' => 40.0, 'label' => 'COACH ASSIGN NOISE MAX', 'help' => 'Random noise (+/-) added to each pairing score by the weakest manager. Bigger = worse matches from weak managers.'],
        'coachAssignNoiseMin' => ['group' => 'manager-mandate', 'type' => 'float', 'default' => 2.0, 'label' => 'COACH ASSIGN NOISE MIN', 'help' => 'Random noise (+/-) for the best manager.'],
        'coachAssignSkillWithinTier' => ['group' => 'manager-mandate', 'type' => 'bool', 'default' => true, 'label' => 'COACH ASSIGN SKILL WITHIN TIER', 'help' => 'On: manager matching skill is his ability placed within the staff ability range of his own league (Courtney, 2026-12-06). Off: ability / 100, so low-tier managers match almost at random.'],
        'coachDevBandLittle' => ['group' => 'manager-mandate', 'type' => 'float', 'default' => 0.5, 'label' => 'COACH DEV BAND: UP A LITTLE', 'help' => 'Coaching UI: total attribute points a player has gained since joining their coach before it shows as UP A LITTLE (below this: STEADY, a loss shows DOWN).'],
        'coachDevBandUp' => ['group' => 'manager-mandate', 'type' => 'float', 'default' => 2.0, 'label' => 'COACH DEV BAND: UP', 'help' => 'Coaching UI: total attribute points gained since joining the coach before it shows as UP.'],
        'coachDevBandLot' => ['group' => 'manager-mandate', 'type' => 'float', 'default' => 5.0, 'label' => 'COACH DEV BAND: UP A LOT', 'help' => 'Coaching UI: total attribute points gained since joining the coach before it shows as UP A LOT. Single attribute bars use the same bands at 1/6 scale.'],
        'coachDevFallbackWeeks' => ['group' => 'manager-mandate', 'type' => 'int', 'default' => 16, 'label' => 'COACH DEV FALLBACK WEEKS', 'help' => 'Coaching UI: for pairings made before start weeks were saved, development is measured over this many recent weeks and labelled "recently".'],
        'staffSignOnFeePercentMin' => ['group' => 'transfers-contracts', 'type' => 'int', 'default' => 2, 'label' => 'STAFF SIGN ON FEE PERCENT MIN', 'help' => 'Minimum % of total contract value charged as sign-on fee.'],
        'staffSignOnFeePercentMax' => ['group' => 'transfers-contracts', 'type' => 'int', 'default' => 8, 'label' => 'STAFF SIGN ON FEE PERCENT MAX', 'help' => 'Maximum % of total contract value charged as sign-on fee.'],
        'playerSignOnFeePercentMin' => ['group' => 'transfers-contracts', 'type' => 'int', 'default' => 5, 'label' => 'PLAYER SIGN ON FEE PERCENT MIN', 'help' => 'Minimum % of total contract value charged as player sign-on fee.'],
        'playerSignOnFeePercentMax' => ['group' => 'transfers-contracts', 'type' => 'int', 'default' => 15, 'label' => 'PLAYER SIGN ON FEE PERCENT MAX', 'help' => 'Maximum % of total contract value charged as player sign-on fee.'],
        'staffSeverancePercent' => ['group' => 'transfers-contracts', 'type' => 'int', 'default' => 50, 'label' => 'STAFF SEVERANCE PERCENT', 'help' => '% of remaining contract value paid as severance on early release.'],
        'staffBuyoutCompensationPercent' => ['group' => 'transfers-contracts', 'type' => 'int', 'default' => 100, 'label' => 'STAFF BUYOUT COMPENSATION PERCENT', 'help' => '% of remaining contract value paid to an NPC club as compensation when their staff is poached (Office > Hire).'],
        'npcStaffDefaultContractWeeks' => ['group' => 'transfers-contracts', 'type' => 'int', 'default' => 104, 'label' => 'NPC STAFF DEFAULT CONTRACT WEEKS', 'help' => 'Default contract length (weeks) synthesized for NPC pyramid staff, since the backend worldpack doesn\'t send salary/contract data for them yet.'],
        'quickStartEnabled' => ['group' => 'new-players', 'type' => 'bool', 'default' => false, 'label' => 'QUICK START ENABLED', 'help' => 'Shows QUICK START on the first setup screen for a brand-new player (Courtney, 2026-12-13): a random owner, no bonus question, a random club in the phone\'s country (else England) with a Mid squad and the minimum FUND, built behind a reveal, straight to the dashboard. The full setup stays for every later new game. Off until ticked.'],
        'clubSaleMinSeasons' => ['group' => 'economy', 'type' => 'int', 'default' => 0, 'label' => 'CLUB SALE MIN SEASONS', 'help' => 'Completed seasons a club must have before its owner may sell it (Office > Club and the hub LOCATIONS card show SELL CLUB only from then). 0 = any club can be sold.'],
        'clubSaleValueDecreasePercent' => ['group' => 'economy', 'type' => 'int', 'default' => 30, 'label' => 'CLUB SALE VALUE DECREASE PERCENT', 'help' => 'Taken off the club value when an owner sells their club, so a rushed sale is no easy profit (Courtney, 2026-12-01). The plot (land) value is never decreased: price = land + (club value - land) x (100 - this)%, never below the land. Clubs at or above CLUB SALE FULL VALUE REPUTATION are paid the full club value. 0 = no decrease.'],
        'clubSaleFullValueReputation' => ['group' => 'economy', 'type' => 'choice', 'options' => ['local', 'regional', 'national', 'elite'], 'default' => 'elite', 'label' => 'CLUB SALE FULL VALUE REPUTATION', 'help' => 'Club reputation tier from which a sold club is paid its full value, with no CLUB SALE VALUE DECREASE PERCENT (local, regional, national or elite; club reputation 15+ is regional, 40+ national, 75+ elite).'],
        'pyramidTaxPercent' => ['group' => 'economy', 'type' => 'float', 'default' => 20, 'label' => 'PYRAMID TAX PERCENT', 'help' => 'Percentage of season profit taken from every club (AMP + NPC) that ended the season in profit, pooled and redistributed evenly across every club in the pyramid at season end.'],
        'investorPremiumSmallMin' => ['group' => 'economy', 'type' => 'float', 'default' => 1.0, 'label' => 'INVESTOR PREMIUM SMALL MIN', 'help' => 'Lowest multiplier a small investor pays over the value of the stake they take. An offer = stake % x club value x a multiplier drawn between the small min and max, spread over the 3-season contract (e.g. 10% of a 10M club is 1M; at 1.0-1.2 a small investor offers 1M-1.2M). Size also scales the yearly performance bonus.'],
        'investorPremiumSmallMax' => ['group' => 'economy', 'type' => 'float', 'default' => 1.2, 'label' => 'INVESTOR PREMIUM SMALL MAX', 'help' => 'Highest multiplier a small investor pays over the value of the stake they take. An offer = stake % x club value x a multiplier drawn between the small min and max, spread over the 3-season contract (e.g. 10% of a 10M club is 1M; at 1.0-1.2 a small investor offers 1M-1.2M). Size also scales the yearly performance bonus.'],
        'investorPremiumMediumMin' => ['group' => 'economy', 'type' => 'float', 'default' => 1.2, 'label' => 'INVESTOR PREMIUM MEDIUM MIN', 'help' => 'Lowest multiplier a medium investor pays over the value of the stake they take. An offer = stake % x club value x a multiplier drawn between the medium min and max, spread over the 3-season contract (e.g. 10% of a 10M club is 1M; at 1.2-1.5 a medium investor offers 1.2M-1.5M). Size also scales the yearly performance bonus.'],
        'investorPremiumMediumMax' => ['group' => 'economy', 'type' => 'float', 'default' => 1.5, 'label' => 'INVESTOR PREMIUM MEDIUM MAX', 'help' => 'Highest multiplier a medium investor pays over the value of the stake they take. An offer = stake % x club value x a multiplier drawn between the medium min and max, spread over the 3-season contract (e.g. 10% of a 10M club is 1M; at 1.2-1.5 a medium investor offers 1.2M-1.5M). Size also scales the yearly performance bonus.'],
        'investorPremiumLargeMin' => ['group' => 'economy', 'type' => 'float', 'default' => 1.5, 'label' => 'INVESTOR PREMIUM LARGE MIN', 'help' => 'Lowest multiplier a large investor pays over the value of the stake they take. An offer = stake % x club value x a multiplier drawn between the large min and max, spread over the 3-season contract (e.g. 10% of a 10M club is 1M; at 1.5-2.0 a large investor offers 1.5M-2M). Size also scales the yearly performance bonus.'],
        'investorPremiumLargeMax' => ['group' => 'economy', 'type' => 'float', 'default' => 2.0, 'label' => 'INVESTOR PREMIUM LARGE MAX', 'help' => 'Highest multiplier a large investor pays over the value of the stake they take. An offer = stake % x club value x a multiplier drawn between the large min and max, spread over the 3-season contract (e.g. 10% of a 10M club is 1M; at 1.5-2.0 a large investor offers 1.5M-2M). Size also scales the yearly performance bonus.'],
        'npcStartingBalanceByTier' => ['group' => 'npc-clubs', 'type' => 'json', 'default' => ['1' => 500000000, '2' => 200000000, '3' => 80000000, '4' => 30000000, '5' => 15000000, '6' => 10000000, '7' => 5000000, '8' => 2000000], 'label' => 'NPC STARTING BALANCE BY TIER', 'help' => 'Seed balance for NPC clubs by league tier (pence).'],
        'npcWeeklyIncomeTierMultiplier' => ['group' => 'npc-clubs', 'type' => 'float', 'default' => 2, 'label' => 'NPC WEEKLY INCOME TIER MULTIPLIER', 'help' => 'Divisor per tier step down.'],
        'npcWeeklyIncomeReputationMultiplier' => ['group' => 'npc-clubs', 'type' => 'float', 'default' => 0.05, 'label' => 'NPC WEEKLY INCOME REPUTATION MULTIPLIER', 'help' => 'Extra income fraction per 10 rep points above 50.'],
        'npcSponsorChancePerWeek' => ['group' => 'npc-clubs', 'type' => 'float', 'default' => 0.02, 'label' => 'NPC SPONSOR CHANCE PER WEEK', 'help' => 'Per-week probability of an NPC club receiving a sponsor windfall.'],
        'npcSponsorBoostAmount' => ['group' => 'npc-clubs', 'type' => 'int', 'default' => 10000000, 'label' => 'NPC SPONSOR BOOST AMOUNT', 'help' => 'One-off sponsor windfall amount in pence.'],
        'npcBaseTicketPrice' => ['group' => 'npc-clubs', 'type' => 'int', 'default' => 1500, 'label' => 'NPC BASE TICKET PRICE', 'help' => 'Base ticket price in pence for NPC matchday income.'],
        'npcAttendanceBase' => ['group' => 'npc-clubs', 'type' => 'int', 'default' => 500, 'label' => 'NPC ATTENDANCE BASE', 'help' => 'Base attendance per home match for the lowest-reputation NPC club.'],
        'npcAttendancePerReputation' => ['group' => 'npc-clubs', 'type' => 'int', 'default' => 20, 'label' => 'NPC ATTENDANCE PER REPUTATION', 'help' => 'Additional attendance per reputation point.'],
        'motivationBaseDecay' => ['group' => 'relationships', 'type' => 'float', 'default' => 0.3, 'label' => 'MOTIVATION BASE DECAY', 'help' => 'Legacy flat weekly decay.'],
        'managerLowUrgencyWeeks' => ['group' => 'manager-mandate', 'type' => 'int', 'default' => 6, 'label' => 'MANAGER LOW URGENCY WEEKS', 'help' => 'Length of the post-IGNORE low-urgency window, in weeks.'],
        'mandateNegotiationDeltaThreshold' => ['group' => 'manager-mandate', 'type' => 'int', 'default' => 2, 'label' => 'MANDATE NEGOTIATION DELTA THRESHOLD', 'help' => 'Position delta (predicted − target) at or above which the manager negotiates.'],
        'mandateDemandedBudgetPerDeltaPence' => ['group' => 'manager-mandate', 'type' => 'int', 'default' => 10000000, 'label' => 'MANDATE DEMANDED BUDGET PER DELTA PENCE', 'help' => 'Budget the Autocrat demands per position of delta, in pence.'],
        'mandateMercenaryDemandMultiplier' => ['group' => 'manager-mandate', 'type' => 'float', 'default' => 1.5, 'label' => 'MANDATE MERCENARY DEMAND MULTIPLIER', 'help' => 'Multiplier applied to the Mercenary\'s budget demand.'],
        'mandateDeterminationSurgeThreshold' => ['group' => 'manager-mandate', 'type' => 'int', 'default' => 14, 'label' => 'MANDATE DETERMINATION SURGE THRESHOLD', 'help' => 'Trait floor for the "point to prove" motivation surge after criticism.'],
        'mandateBreakThreshold' => ['group' => 'manager-mandate', 'type' => 'int', 'default' => 8, 'label' => 'MANDATE BREAK THRESHOLD', 'help' => 'Trait ceiling below which a criticised manager breaks.'],
        'mandateLoyalistBreakThreshold' => ['group' => 'manager-mandate', 'type' => 'int', 'default' => 10, 'label' => 'MANDATE LOYALIST BREAK THRESHOLD', 'help' => 'Club Loyalist\'s higher break ceiling — they crumble more easily.'],
        'mandateSeveranceMaxWeeks' => ['group' => 'manager-mandate', 'type' => 'int', 'default' => 26, 'label' => 'MANDATE SEVERANCE MAX WEEKS', 'help' => 'Severance is capped at this many weeks of salary.'],
        'mandateSackJustifiedMargin' => ['group' => 'manager-mandate', 'type' => 'int', 'default' => 4, 'label' => 'MANDATE SACK JUSTIFIED MARGIN', 'help' => 'Missing the target by more than this many places justifies the sacking.'],
        // Courtney, 2026-12-05: replaces the 4-weekly nag. Percentages of the club's league matches, so the
        // checkpoints follow the number of teams in its league.
        'mandateAtRiskCheckpointsPct' => ['group' => 'manager-mandate', 'type' => 'json', 'default' => [20, 50, 80], 'label' => 'MANDATE AT RISK CHECKPOINTS %', 'help' => 'Points of the league season, as % of the club\'s league matches played, where the staff "Mandate at risk" message can fire (only if the club sits below its target). JSON list, e.g. [20, 50, 80].'],
        'playerReputationDecayRate' => ['group' => 'player-reputation', 'type' => 'float', 'default' => 0.3, 'label' => 'PLAYER REPUTATION DECAY RATE', 'help' => 'Weekly reputation decay rate for all players.'],
        'playerReputationMatchGainHigh' => ['group' => 'player-reputation', 'type' => 'float', 'default' => 1.5, 'label' => 'PLAYER REPUTATION MATCH GAIN HIGH', 'help' => 'Reputation gained per match for high-rated performance (rating >= 7.5).'],
        'playerReputationMatchGainMid' => ['group' => 'player-reputation', 'type' => 'float', 'default' => 0.5, 'label' => 'PLAYER REPUTATION MATCH GAIN MID', 'help' => 'Reputation gained per match for average performance (rating 6.0-7.4).'],
        'playerReputationMatchGainLow' => ['group' => 'player-reputation', 'type' => 'float', 'default' => -0.3, 'label' => 'PLAYER REPUTATION MATCH GAIN LOW', 'help' => 'Reputation lost per match for poor performance (rating < 6.0).'],
        'playerReputationTitleBoost' => ['group' => 'player-reputation', 'type' => 'int', 'default' => 15, 'label' => 'PLAYER REPUTATION TITLE BOOST', 'help' => 'Reputation boost for winning a league title.'],
        'playerReputationPromotionBoost' => ['group' => 'player-reputation', 'type' => 'int', 'default' => 8, 'label' => 'PLAYER REPUTATION PROMOTION BOOST', 'help' => 'Reputation boost for promotion.'],
        'playerReputationTopScorerBoost' => ['group' => 'player-reputation', 'type' => 'int', 'default' => 10, 'label' => 'PLAYER REPUTATION TOP SCORER BOOST', 'help' => 'Reputation boost for top scorer award.'],
        'playerReputationTopAssistBoost' => ['group' => 'player-reputation', 'type' => 'int', 'default' => 8, 'label' => 'PLAYER REPUTATION TOP ASSIST BOOST', 'help' => 'Reputation boost for top assists award.'],
        'playerReputationBestRatingBoost' => ['group' => 'player-reputation', 'type' => 'int', 'default' => 8, 'label' => 'PLAYER REPUTATION BEST RATING BOOST', 'help' => 'Reputation boost for best average rating award.'],
        'playerStatAwardMinAppearances' => ['group' => 'player-reputation', 'type' => 'int', 'default' => 5, 'label' => 'PLAYER STAT AWARD MIN APPEARANCES', 'help' => 'Minimum appearances required to qualify for a season stat award.'],
        'playerReputationTierMultiplier' => ['group' => 'player-reputation', 'type' => 'float', 'default' => 0.15, 'label' => 'PLAYER REPUTATION TIER MULTIPLIER', 'help' => 'Reputation multiplier for higher tier leagues (tier 1 = full, lower tiers earn less).'],
        'playerReputationAgeDecayThreshold' => ['group' => 'player-reputation', 'type' => 'int', 'default' => 32, 'label' => 'PLAYER REPUTATION AGE DECAY THRESHOLD', 'help' => 'Age above which reputation decays faster.'],
        'playerReputationAgeDecayRate' => ['group' => 'player-reputation', 'type' => 'float', 'default' => 0.1, 'label' => 'PLAYER REPUTATION AGE DECAY RATE', 'help' => 'Additional decay per year above threshold.'],
        'transferValueTopTenPctThreshold' => ['group' => 'transfers-contracts', 'type' => 'float', 'default' => 0.1, 'label' => 'TRANSFER VALUE TOP TEN % THRESHOLD', 'help' => 'Top 10% percentile threshold for fee premium.'],
        'transferValueTopTenPctMultiplier' => ['group' => 'transfers-contracts', 'type' => 'float', 'default' => 1.5, 'label' => 'TRANSFER VALUE TOP TEN % MULTIPLIER', 'help' => 'Fee multiplier for players in the top 10% by OVR.'],
        'transferValueTopFivePctThreshold' => ['group' => 'transfers-contracts', 'type' => 'float', 'default' => 0.05, 'label' => 'TRANSFER VALUE TOP FIVE % THRESHOLD', 'help' => 'Top 5% percentile threshold for fee premium.'],
        'transferValueTopFivePctMultiplier' => ['group' => 'transfers-contracts', 'type' => 'float', 'default' => 2, 'label' => 'TRANSFER VALUE TOP FIVE % MULTIPLIER', 'help' => 'Fee multiplier for players in the top 5% by OVR.'],
        'transferValueTopOnePctMultiplier' => ['group' => 'transfers-contracts', 'type' => 'float', 'default' => 3.5, 'label' => 'TRANSFER VALUE TOP ONE % MULTIPLIER', 'help' => 'Fee multiplier for players in the top 1% by OVR.'],
        'transferValueAgePeakStart' => ['group' => 'transfers-contracts', 'type' => 'int', 'default' => 24, 'label' => 'TRANSFER VALUE AGE PEAK START', 'help' => 'Start of prime age window — no discount below this age.'],
        'transferValueAgePeakEnd' => ['group' => 'transfers-contracts', 'type' => 'int', 'default' => 29, 'label' => 'TRANSFER VALUE AGE PEAK END', 'help' => 'End of prime age window — no discount up to this age.'],
        'transferValueYouthDiscount' => ['group' => 'transfers-contracts', 'type' => 'float', 'default' => 0.15, 'label' => 'TRANSFER VALUE YOUTH DISCOUNT', 'help' => 'Fractional discount applied to pre-peak youth (age < peakStart).'],
        'transferValueVeteranDiscount' => ['group' => 'transfers-contracts', 'type' => 'float', 'default' => 0.2, 'label' => 'TRANSFER VALUE VETERAN DISCOUNT', 'help' => 'Fractional discount applied to veterans (age > peakEnd).'],
        'transferValueReputationWeight' => ['group' => 'transfers-contracts', 'type' => 'float', 'default' => 0.3, 'label' => 'TRANSFER VALUE REPUTATION WEIGHT', 'help' => 'How much a player\'s reputation (0–100) boosts their fair value.'],
        'transferValueShortContractThreshold' => ['group' => 'transfers-contracts', 'type' => 'int', 'default' => 26, 'label' => 'TRANSFER VALUE SHORT CONTRACT THRESHOLD', 'help' => 'Contract weeks remaining below which a leverage discount applies.'],
        'transferValueShortContractDiscount' => ['group' => 'transfers-contracts', 'type' => 'float', 'default' => 0.15, 'label' => 'TRANSFER VALUE SHORT CONTRACT DISCOUNT', 'help' => 'Fractional discount when contract is below threshold.'],
        'playerContractOfferCooldownWeeks' => ['group' => 'transfers-contracts', 'type' => 'int', 'default' => 2, 'label' => 'CONTRACT OFFER COOLDOWN (WEEKS)', 'help' => 'Weeks after a player turns down a contract offer before he will hear another. Separate from the renewal cooldown, which follows a signed renewal. A counter-offer does not start it. Default 2.'],
        'playerContractRequestOncePerSeason' => ['group' => 'transfers-contracts', 'type' => 'bool', 'default' => true, 'label' => 'ONE CONTRACT REQUEST PER SEASON', 'help' => 'On: each squad player asks for a new contract (contract talks) at most once per season. The ultimatum after a broken promise is the same request and still fires. Off: a player can ask again 10 weeks after his last request was answered. Default on.'],
        'playerContractOfferBelowPromiseMoraleDelta' => ['group' => 'transfers-contracts', 'type' => 'int', 'default' => -10, 'label' => 'OFFER BELOW PROMISED WAGE MORALE', 'help' => 'Morale change when the club offers a player less than the wage it promised him. The offer is always refused. Default -10.'],
        'youthIntakeByFacilityLevel' => ['group' => 'youth-development', 'type' => 'json', 'default' => [2, 3, 4, 6, 8, 10, 11, 13, 14, 15], 'label' => 'YOUTH INTAKE BY FACILITY LEVEL', 'help' => 'Intake count by facility level.'],
        'youthMinAge' => ['group' => 'youth-development', 'type' => 'int', 'default' => 12, 'label' => 'YOUTH MIN AGE', 'help' => 'Minimum age for youth intake players.'],
        'youthMaxAge' => ['group' => 'youth-development', 'type' => 'int', 'default' => 15, 'label' => 'YOUTH MAX AGE', 'help' => 'Maximum age for youth intake players.'],
        'youthFirstTeamEligibilityAge' => ['group' => 'youth-development', 'type' => 'int', 'default' => 16, 'label' => 'YOUTH FIRST TEAM ELIGIBILITY AGE', 'help' => 'Age at which youth players are eligible for first team.'],
        'youthPromotionLoyaltyBoost' => ['group' => 'youth-development', 'type' => 'int', 'default' => 2, 'label' => 'YOUTH PROMOTION LOYALTY BOOST', 'help' => 'Loyalty boost when youth player is promoted to first team.'],
        'youthEnrollmentWeeks' => ['group' => 'youth-development', 'type' => 'int', 'default' => 156, 'label' => 'YOUTH ENROLLMENT WEEKS', 'help' => 'Enrollment weeks for newly promoted youth players.'],
        'youthPromotionPotentialWeight' => ['group' => 'youth-development', 'type' => 'float', 'default' => 0.9, 'label' => 'YOUTH PROMOTION POTENTIAL WEIGHT', 'help' => 'How heavily a prospect\'s potential drives ManagerBrain.assessYouthPlayer\'s promote/release score.'],
        'youthPromotionWillingnessBonus' => ['group' => 'youth-development', 'type' => 'int', 'default' => 10, 'label' => 'YOUTH PROMOTION WILLINGNESS BONUS', 'help' => 'Flat bias added to the youth promote/release score before noise — the manager\'s standing willingness to back a graduate.'],
        'youthPromotionManagerBondMin' => ['group' => 'youth-development', 'type' => 'int', 'default' => 50, 'label' => 'YOUTH PROMOTION MANAGER BOND MIN', 'help' => 'Manager↔player bond (0–100 band of the signed −100..100 scale) seeded when the MANAGER themselves promotes a youth to the first team under Coach.managerSignsEligibleYouth.'],
        'youthPromotionManagerBondMax' => ['group' => 'youth-development', 'type' => 'int', 'default' => 60, 'label' => 'YOUTH PROMOTION MANAGER BOND MAX', 'help' => 'Default as shipped in the app.'],
        'developmentSnapshotFrequencyWeeks' => ['group' => 'youth-development', 'type' => 'int', 'default' => 4, 'label' => 'DEVELOPMENT SNAPSHOT FREQUENCY WEEKS', 'help' => 'How often (in game weeks) development snapshots are recorded for the progress chart.'],
        'gametimePromiseBrokenRelationshipDelta' => ['group' => 'relationships', 'type' => 'int', 'default' => -25, 'label' => 'GAMETIME PROMISE BROKEN RELATIONSHIP DELTA', 'help' => 'Relationship delta with manager when promise broken.'],
        'gametimePromiseKeptRelationshipDelta' => ['group' => 'relationships', 'type' => 'int', 'default' => 15, 'label' => 'GAMETIME PROMISE KEPT RELATIONSHIP DELTA', 'help' => 'Bond delta with manager when promise is kept.'],
        'gametimePromiseGrantMotivationDelta' => ['group' => 'relationships', 'type' => 'int', 'default' => 10, 'label' => 'GAMETIME PROMISE GRANT MOTIVATION DELTA', 'help' => 'Superseded by playerPromiseGrantMotivationMin/Max, which apply to every promise made to a player.'],
        'fmWorkloadBaseJobs' => ['group' => 'staff-workload', 'type' => 'int', 'default' => 1, 'label' => 'FM WORKLOAD BASE JOBS', 'help' => 'Building jobs any Facility Manager can run at once without a morale penalty, before ability adds more. Capacity = base + floor(ability ÷ ability-per-job), capped at max.'],
        'fmWorkloadAbilityPerJob' => ['group' => 'staff-workload', 'type' => 'int', 'default' => 25, 'label' => 'FM WORKLOAD ABILITY PER EXTRA JOB', 'help' => 'Ability points (0–100) per extra concurrent job. 25 = 1 job below 25, 2 from 25, 3 from 50 (with max 3).'],
        'fmWorkloadMaxJobs' => ['group' => 'staff-workload', 'type' => 'int', 'default' => 3, 'label' => 'FM WORKLOAD MAX JOBS', 'help' => 'Most concurrent building jobs any Facility Manager can run without a penalty, however able. His own deals and request builds wait while he is at capacity; the player\'s own builds can still go over.'],
        'fmOverCapacityMoralePenalty' => ['group' => 'staff-workload', 'type' => 'int', 'default' => -15, 'label' => 'FM OVER CAPACITY MORALE PENALTY', 'help' => 'Facility Manager morale change each week for every running (unpaused) building job beyond his capacity.'],
        'fmFacilityDecayMoralePenalty' => ['group' => 'staff-workload', 'type' => 'int', 'default' => -5, 'label' => 'FM FACILITY DECAY MORALE PENALTY', 'help' => 'Facility Manager morale change each week while any built facility is below the condition threshold and the Facility Manager pot is empty.'],
        'fmFacilityDecayConditionThreshold' => ['group' => 'staff-workload', 'type' => 'int', 'default' => 50, 'label' => 'FM FACILITY DECAY CONDITION THRESHOLD', 'help' => 'Condition % below which a built facility counts as falling apart for that penalty.'],
        'fmRequestAcceptedBondDelta' => ['group' => 'relationships', 'type' => 'int', 'default' => 3, 'label' => 'FM REQUEST ACCEPTED BOND DELTA', 'help' => 'Facility Manager↔Manager staff bond change when the FM (duty "Handle upgrade requests") acts on a facility upgrade request or condition complaint from the manager or the squad.'],
        'fmRequestRejectedBondDelta' => ['group' => 'relationships', 'type' => 'int', 'default' => -3, 'label' => 'FM REQUEST REJECTED BOND DELTA', 'help' => 'Facility Manager↔Manager staff bond change when the FM has to turn such a request down because the Facility Manager pot cannot cover it.'],
        'staffOverrideMoralePenalty' => ['group' => 'relationships', 'type' => 'int', 'default' => -10, 'label' => 'STAFF OVERRIDE MORALE PENALTY', 'help' => 'Morale applied to every staff member when the manager renews a contract the DOF advised against.'],
    ];

    /** @return array<string, mixed> every key at its default */
    public static function defaults(): array
    {
        return array_map(static fn (array $d) => $d['default'], self::KEYS);
    }

    /**
     * Defaults with the stored overrides on top. A stored value whose type no longer fits its
     * key (or a key no longer in the catalogue) is dropped, so a bad row can never reach the app
     * with the wrong type — the app's build step would reject the whole payload.
     *
     * @param array<string, mixed> $stored
     * @return array<string, mixed>
     */
    public static function resolve(array $stored): array
    {
        $out = self::defaults();
        foreach ($stored as $key => $value) {
            if (isset(self::KEYS[$key]) && self::fits(self::KEYS[$key]['type'], $value, $key)) {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    public static function fits(string $type, mixed $value, ?string $key = null): bool
    {
        if ($type === 'choice') {
            return is_string($value) && $key !== null && in_array($value, self::KEYS[$key]['options'] ?? [], true);
        }
        return match ($type) {
            'int'   => is_int($value),
            'float' => is_int($value) || is_float($value),
            'bool'  => is_bool($value),
            'json'  => is_array($value),
            default => false,
        };
    }

    /**
     * Parse one admin form value for a key. Returns [ok, value]; ok=false leaves the stored
     * value as it was (and the caller reports the key).
     *
     * @return array{0: bool, 1: mixed}
     */
    public static function parse(string $key, mixed $raw): array
    {
        $type = self::KEYS[$key]['type'] ?? null;
        if ($type === null) {
            return [false, null];
        }
        if ($type === 'bool') {
            return [true, in_array($raw, ['1', 1, true, 'true', 'on'], true)];
        }
        $raw = is_string($raw) ? trim($raw) : $raw;
        if ($type === 'choice') {
            return is_string($raw) && in_array($raw, self::KEYS[$key]['options'] ?? [], true) ? [true, $raw] : [false, null];
        }
        if ($type === 'int') {
            return filter_var($raw, FILTER_VALIDATE_INT) !== false ? [true, (int) $raw] : [false, null];
        }
        if ($type === 'float') {
            if (!is_numeric($raw)) {
                return [false, null];
            }
            $f = (float) $raw;
            // Keep whole numbers as ints so the JSON matches what the app shipped with.
            return [true, floor($f) === $f && abs($f) < PHP_INT_MAX ? (int) $f : $f];
        }
        $decoded = json_decode((string) $raw, true);
        return is_array($decoded) ? [true, $decoded] : [false, null];
    }
}
