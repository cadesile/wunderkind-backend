<?php

declare(strict_types=1);

namespace App\Service\PersonalAssistant;

/**
 * What each fact key the app sends means (Courtney, 2026-12-02).
 *
 * The device sends bare camelCase keys with numbers (`cohesion: 28`, `facilitiesAtMax: 0`), and
 * the model had to guess the scale and direction. The user turn now carries a <fact_meanings>
 * block with one line for every key that is actually in the request, so a request pays only for
 * the keys it uses.
 *
 * Scores the app shows the owner only as words (morale, fan mood, cohesion, tension: Courtney,
 * 2026-12-02) say so here, so the PA describes them rather than quoting "34 out of 100".
 *
 * Keys mirror the app's facts (wunderkind-app AssistantEngine memo facts, AssistantAdvice
 * summaries, AssistantPitch). A key missing here is still sent; it just has no meaning line.
 */
final class PaAdviceFactMeanings
{
    private const WORDS_ONLY = ' Describe it in words, never as a number.';

    /** @var array<string, string> */
    private const MEANINGS = [
        // context
        'clubName' => "the owner's club",
        'tier'     => 'the league tier the club plays in; 1 is the top division',
        'gameDate' => 'the date in the game',
        'currency' => 'the currency every money value is in',
        'timeOfDay' => 'the real time of day where the owner is, right now (not a time in the game)',

        // money (minor units of context.currency)
        'currentBalance'              => 'money: the club\'s bank balance now',
        'projectedBalanceInFourWeeks' => 'money: the forecast bank balance four weeks from now; negative means overdrawn',
        'weeklyIncome'                => 'money: forecast income per week',
        'weeklyCosts'                 => 'money: forecast costs per week (wages, upkeep and the rest)',
        'weeklyNet'                   => 'money: weekly income minus weekly costs; negative means losing money every week',
        'ticketPrice'                 => 'money: the current match ticket price',
        'transferBudget'              => 'money: what the Director of Football has left to spend on players this season',
        'facilitiesBudget'            => 'money: what the Facility Manager has left to spend on facilities this season',
        'weeklyPayment'               => 'money: what the deal pays the club every week',

        // finance
        'weeksOfRunway' => 'how many weeks until the money runs out at the current weekly loss',

        // fans
        'fanScore'              => 'supporter mood, 0 to 100, higher is happier.' . self::WORDS_ONLY,
        'fanScoreThreeWeeksAgo' => 'supporter mood three weeks ago, same scale, to show the trend.' . self::WORDS_ONLY,

        // league and results
        'leaguePosition' => 'the club\'s place in the league table; 1 is top',
        'leagueSize'     => 'how many clubs are in the league',
        'matchesPlayed'  => 'league matches played so far this season',
        'form'           => 'recent league results, one letter each, oldest first: w win, d draw, l loss',
        'weekNumber'     => 'the week of the season',

        // squad
        'squadSize'          => 'players in the squad',
        'squadSizeMax'       => 'the most players the squad may hold',
        'regularStarters'    => 'players who regularly start matches',
        'averageCondition'   => 'average physical condition of the squad, 0 to 100, 100 is fully fit',
        'exhaustedStarters'  => 'regular starters whose condition is dangerously low',
        'under18Starters'    => 'regular starters aged under 18',
        'cohesion'           => 'dressing-room cohesion, 0 to 100, higher means the players get on better.' . self::WORDS_ONLY,
        'cohesionLevel'      => 'how bad cohesion is: critical, low, slipping or uneven (critical is worst)',
        'tension'            => 'dressing-room tension, 0 to 100, higher is worse; 40 or more is high.' . self::WORDS_ONLY,
        'detectedCliques'    => 'cliques that have formed in the dressing room',

        // tactics
        'playingStyle'      => 'the manager\'s preferred playing style',
        'requiredAttribute' => 'the player attribute that playing style depends on',
        'startersAverage'   => 'the starters\' average in that attribute, 0 to 100',
        'tierBaseline'      => 'the typical average in that attribute for clubs at this tier',
        'qualityBand'       => 'how the starters rate in that attribute: terrible, poor, okay, good or superb',

        // staff
        'staffRole'       => 'the role of the unhappiest staff member',
        'staffMorale'     => 'that staff member\'s morale, 0 to 100.' . self::WORDS_ONLY,
        'moraleThreshold' => 'the morale below which staff count as unhappy',
        'lowMoraleStaff'  => 'how many staff are unhappy',
        'staffMoraleReason' => 'the main reason that staff member is unhappy: workload (a facility manager running more building jobs than he can handle; a more able one can run more), facilityCondition (facilities falling apart with no facility money to fix them), relations (at odds with people at the club), board (lost faith in the board) or general (nothing specific)',
        'fmBuildsRunning'   => 'building jobs the facility manager is running right now (facility manager only)',
        'fmBuildCapacity'   => 'building jobs that facility manager can run at once without his morale suffering; it grows with his ability (facility manager only)',

        // scouting
        'scoutingCenterLevel' => 'the scouting centre\'s level; 0 means not built',
        'scoutCount'          => 'scouts employed',
        'scoutCap'            => 'the most scouts the club may employ',

        // investment
        'lowestFacility'          => 'the facility at the lowest level that can still be upgraded',
        'lowestFacilityLevel'     => 'that facility\'s current level; 0 means not built',
        'facilitiesAtMax'         => 'how many facilities are already at their top level',
        'ownerInvestedThisSeason' => 'whether the owner has already put their own money into the club this season',

        // promise reminders (topic promises, 2026-12-05)
        'promiseType'   => 'what kind of promise: player_contract (a new contract), player_gametime (playing time), staff_ultimatum (a demand from a member of staff)',
        'condition'     => 'what has to happen to keep it: contract_extension (renew {person}\'s contract at the promised wage or more), appearances_pct (play {person} in a share of the games), signings_count (sign players), facility_improvements (upgrade or build facilities), fan_events_hosted (hold fan events)',
        'personKind'    => 'who the promise was made to: player or staff',
        'personRole'    => 'the staff role of {person}, for a staff promise (manager, director_of_football, facility_manager, chairman or scout)',
        'weeksLeft'     => 'whole weeks left before the promise is judged; 0 or 1 means this week',
        'deadlineDate'  => 'the date the promise is judged',
        'onTrack'       => 'whether the promise would be kept if it were judged today',
        'targetWage'    => 'money: the weekly wage that was promised',
        'currentWage'   => 'money: {person}\'s weekly wage now',
        'targetPercent' => 'the share of games promised, as a percentage',
        'currentPercent' => 'the share of games {person} has played since the promise, as a percentage',
        'targetCount'   => 'how many were promised (signings, upgrades or fan events)',
        'currentCount'  => 'how many have been done so far',
        'facility'      => 'the facility the promise is about, when it names one',

        // sham sponsor pitch
        'contractWeeks' => 'how many weeks the deal runs',
        'suspicion'     => 'how suspicious the deal looks, 0 to 100, higher is riskier.' . self::WORDS_ONLY,
    ];

    /**
     * The meaning line for every key in the request that has one, context first, then facts in
     * the order they first appear.
     *
     * @return array<string, string>
     */
    public static function forRequest(PaAdviceRequest $request): array
    {
        $keys = array_keys($request->context);
        foreach ($request->findings as $finding) {
            foreach (array_keys($finding['facts']) as $key) {
                $keys[] = $key;
            }
        }

        $out = [];
        foreach (array_unique($keys) as $key) {
            if (isset(self::MEANINGS[$key])) {
                $out[$key] = self::MEANINGS[$key];
            }
        }

        return $out;
    }

    /** Is this fact a money amount (sent in minor units)? Every money meaning starts with "money:". */
    public static function isMoney(string $key): bool
    {
        return str_starts_with(self::MEANINGS[$key] ?? '', 'money:');
    }

    /** @return array<string, string> every known key, for tests and the admin panel */
    public static function all(): array
    {
        return self::MEANINGS;
    }
}
