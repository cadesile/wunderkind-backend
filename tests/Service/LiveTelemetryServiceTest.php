<?php

namespace App\Tests\Service;

use App\Service\LiveTelemetryService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit coverage for the pure aggregation step behind the landing page's
 * "Chairman's Terminal" widget. The DB-backed fetch (findValidPayloadsSince)
 * is not exercised here — this only covers the counting/summing formula.
 */
class LiveTelemetryServiceTest extends TestCase
{
    public function testTalliesFormEntriesIntoWinsDrawsLosses(): void
    {
        $result = LiveTelemetryService::aggregate([
            ['form' => ['W', 'W', 'L', 'D', 'W']],
            ['form' => ['L', 'D']],
        ]);

        $this->assertSame(3, $result['wins']);
        $this->assertSame(2, $result['draws']);
        $this->assertSame(2, $result['losses']);
        $this->assertSame(7, $result['fixturesSimulated']);
    }

    public function testIgnoresUnrecognisedFormValues(): void
    {
        $result = LiveTelemetryService::aggregate([
            ['form' => ['W', 'X', '', null]],
        ]);

        $this->assertSame(1, $result['wins']);
        $this->assertSame(0, $result['draws']);
        $this->assertSame(0, $result['losses']);
        $this->assertSame(1, $result['fixturesSimulated']);
    }

    public function testSumsUpkeepAndWagesLedgerEntriesAsCapitalDeployed(): void
    {
        $result = LiveTelemetryService::aggregate([
            ['ledger' => [
                ['category' => 'upkeep', 'amount' => -23625000],
                ['category' => 'wages', 'amount' => -31940000],
            ]],
        ]);

        // Raw ledger amounts are 100x true pence (see LiveTelemetryService's class
        // docblock "Ledger unit convention") — capitalDeployedPence is real pence.
        $this->assertSame((23625000 + 31940000) / 100, $result['capitalDeployedPence']);
    }

    public function testExcludesRevenueLedgerCategories(): void
    {
        $result = LiveTelemetryService::aggregate([
            ['ledger' => [
                ['category' => 'matchday_income', 'amount' => 32220000],
                ['category' => 'sponsor_payment', 'amount' => 19506000],
            ]],
        ]);

        $this->assertSame(0, $result['capitalDeployedPence']);
    }

    public function testCountsSigningAndAgentAssistedTransfersAsCapitalDeployed(): void
    {
        $result = LiveTelemetryService::aggregate([
            ['transfers' => [
                ['type' => 'signing', 'grossFee' => 35000000],
                ['type' => 'agent_assisted', 'grossFee' => 5000000],
            ]],
        ]);

        $this->assertSame(40000000, $result['capitalDeployedPence']);
    }

    public function testExcludesSaleAndOtherOutgoingTransferTypes(): void
    {
        $result = LiveTelemetryService::aggregate([
            ['transfers' => [
                ['type' => 'sale', 'grossFee' => 35000000],
                ['type' => 'loan', 'grossFee' => 1000000],
                ['type' => 'free_release', 'grossFee' => 0],
                ['type' => 'guardian_withdrawal', 'grossFee' => 0],
            ]],
        ]);

        $this->assertSame(0, $result['capitalDeployedPence']);
    }

    public function testCombinesFormAndLedgerAndTransferSpendAcrossPayloads(): void
    {
        $result = LiveTelemetryService::aggregate([
            [
                'form'       => ['W', 'W'],
                'ledger'     => [['category' => 'upkeep', 'amount' => -100]],
                'transfers'  => [['type' => 'signing', 'grossFee' => 5000]],
            ],
            [
                'form'      => ['L'],
                'ledger'    => [['category' => 'sponsor_payment', 'amount' => 200]],
                'transfers' => [['type' => 'sale', 'grossFee' => 9000]],
            ],
        ]);

        $this->assertSame(3, $result['fixturesSimulated']);
        $this->assertSame(2, $result['wins']);
        $this->assertSame(1, $result['losses']);
        // transfers[].grossFee is real pence (unaffected); the ledger amount -100
        // is 100x true pence, so it contributes intdiv(100, 100) = 1, not 100.
        $this->assertSame(5001, $result['capitalDeployedPence']);
    }

    public function testHandlesEmptyOrMissingKeysGracefully(): void
    {
        $result = LiveTelemetryService::aggregate([[], ['form' => []], ['ledger' => []], ['transfers' => []]]);

        $this->assertSame(0, $result['fixturesSimulated']);
        $this->assertSame(0, $result['capitalDeployedPence']);
        $this->assertSame(0, $result['wins']);
        $this->assertSame(0, $result['draws']);
        $this->assertSame(0, $result['losses']);
    }

    public function testTitleTakesPriorityOverPromotedForTheSameRow(): void
    {
        $now = new \DateTimeImmutable();
        $events = LiveTelemetryService::buildEvents([
            ['tier' => 3, 'promoted' => true, 'relegated' => false, 'finalPosition' => 1, 'createdAt' => $now, 'clubName' => 'Ferrington Athletic'],
        ], $now);

        $this->assertSame('Ferrington Athletic lifted the Tier 3 title.', $events[0]['text']);
    }

    public function testPromotedRowWithoutTitleDescribesPromotion(): void
    {
        $now = new \DateTimeImmutable();
        $events = LiveTelemetryService::buildEvents([
            ['tier' => 5, 'promoted' => true, 'relegated' => false, 'finalPosition' => 2, 'createdAt' => $now, 'clubName' => 'Stoke-on-Trent City'],
        ], $now);

        $this->assertSame('Stoke-on-Trent City won promotion from Tier 5.', $events[0]['text']);
    }

    public function testRelegatedRowDescribesRelegation(): void
    {
        $now = new \DateTimeImmutable();
        $events = LiveTelemetryService::buildEvents([
            ['tier' => 4, 'promoted' => false, 'relegated' => true, 'finalPosition' => 7, 'createdAt' => $now, 'clubName' => 'Reading County'],
        ], $now);

        $this->assertSame('Reading County was relegated from Tier 4.', $events[0]['text']);
    }

    public function testRowWithNoOutcomeIsFilteredOut(): void
    {
        $now = new \DateTimeImmutable();
        $events = LiveTelemetryService::buildEvents([
            ['tier' => 4, 'promoted' => false, 'relegated' => false, 'finalPosition' => 5, 'createdAt' => $now, 'clubName' => 'Bury Town'],
        ], $now);

        $this->assertSame([], $events);
    }

    public function testRelativeTimeBucketsIntoMinutesHoursAndDays(): void
    {
        $now = new \DateTimeImmutable('2026-01-08 12:00:00');
        $rows = [
            ['tier' => 1, 'promoted' => true, 'relegated' => false, 'finalPosition' => 2, 'createdAt' => $now->modify('-5 minutes'), 'clubName' => 'Club A'],
            ['tier' => 1, 'promoted' => true, 'relegated' => false, 'finalPosition' => 2, 'createdAt' => $now->modify('-3 hours'), 'clubName' => 'Club B'],
            ['tier' => 1, 'promoted' => true, 'relegated' => false, 'finalPosition' => 2, 'createdAt' => $now->modify('-2 days'), 'clubName' => 'Club C'],
        ];

        $events = LiveTelemetryService::buildEvents($rows, $now);

        $this->assertSame('5m ago', $events[0]['time']);
        $this->assertSame('3h ago', $events[1]['time']);
        $this->assertSame('2d ago', $events[2]['time']);
    }

    public function testLedgerEventsRankByMagnitudeRegardlessOfCategory(): void
    {
        $now = new \DateTimeImmutable();
        $syncRows = [
            ['serverTimestamp' => $now, 'clubName' => 'Ferrington Athletic', 'payload' => ['ledger' => [
                ['category' => 'wages', 'amount' => -344000, 'description' => 'Week 42 payroll'],
                ['category' => 'upkeep', 'amount' => -118690800, 'description' => 'DOF assigned scouting mission — Louie Norris (MID)'],
            ]]],
        ];

        $events = LiveTelemetryService::buildLedgerEvents($syncRows, $now, 5);

        // Raw amount -118690800 is 100x true pence -> real spend is £11.9K, not £1.2M.
        $this->assertSame('Ferrington Athletic spent £11.9K: DOF assigned scouting mission — Louie Norris (MID)', $events[0]['text']);
        $this->assertCount(2, $events);
    }

    public function testLedgerEventsExcludeRevenueEntries(): void
    {
        $now = new \DateTimeImmutable();
        $syncRows = [
            ['serverTimestamp' => $now, 'clubName' => 'Ferrington Athletic', 'payload' => ['ledger' => [
                ['category' => 'matchday_income', 'amount' => 25590000, 'description' => 'Week 42 matchday income'],
            ]]],
        ];

        $events = LiveTelemetryService::buildLedgerEvents($syncRows, $now, 5);

        $this->assertSame([], $events);
    }

    public function testLedgerEventsExcludeEntriesWithNoDescription(): void
    {
        $now = new \DateTimeImmutable();
        $syncRows = [
            ['serverTimestamp' => $now, 'clubName' => 'Ferrington Athletic', 'payload' => ['ledger' => [
                ['category' => 'upkeep', 'amount' => -100, 'description' => ''],
            ]]],
        ];

        $events = LiveTelemetryService::buildLedgerEvents($syncRows, $now, 5);

        $this->assertSame([], $events);
    }

    public function testLedgerEventsAreCappedToTheLimit(): void
    {
        $now = new \DateTimeImmutable();
        $syncRows = [
            ['serverTimestamp' => $now, 'clubName' => 'Ferrington Athletic', 'payload' => ['ledger' => [
                ['category' => 'upkeep', 'amount' => -500, 'description' => 'a'],
                ['category' => 'upkeep', 'amount' => -400, 'description' => 'b'],
                ['category' => 'upkeep', 'amount' => -300, 'description' => 'c'],
            ]]],
        ];

        $events = LiveTelemetryService::buildLedgerEvents($syncRows, $now, 2);

        $this->assertCount(2, $events);
    }

    public function testAttendanceEventsNameTheRealClub(): void
    {
        $now = new \DateTimeImmutable();
        $rows = [
            ['clubName' => 'Stoke-on-Trent City', 'weeklyAttendance' => 32776, 'serverTimestamp' => $now->modify('-10 minutes')],
        ];

        $events = LiveTelemetryService::buildAttendanceEvents($rows, $now);

        $this->assertSame('Stoke-on-Trent City recorded attendance of 32,776!', $events[0]['text']);
        $this->assertSame('10m ago', $events[0]['time']);
    }

    public function testMergeEventsByRecencyInterleavesSourcesByDateInsteadOfGroupingByType(): void
    {
        $now = new \DateTimeImmutable();

        $pyramidEvents = LiveTelemetryService::buildEvents([
            ['tier' => 2, 'promoted' => true, 'relegated' => false, 'finalPosition' => 3, 'createdAt' => $now->modify('-3 hours'), 'clubName' => 'Pyramid Club'],
        ], $now);

        $ledgerEvents = LiveTelemetryService::buildLedgerEvents([
            ['serverTimestamp' => $now->modify('-1 hour'), 'clubName' => 'Ledger Club', 'payload' => ['ledger' => [
                ['category' => 'wages', 'amount' => -50000, 'description' => 'Week 1 payroll'],
            ]]],
        ], $now, 5);

        $attendanceEvents = LiveTelemetryService::buildAttendanceEvents([
            ['clubName' => 'Attendance Club', 'weeklyAttendance' => 1000, 'serverTimestamp' => $now->modify('-5 hours')],
        ], $now);

        $merged = LiveTelemetryService::mergeEventsByRecency($pyramidEvents, $ledgerEvents, $attendanceEvents);

        $this->assertSame(['1h ago', '3h ago', '5h ago'], array_column($merged, 'time'));
        $this->assertSame([
            'Ledger Club spent £5: Week 1 payroll',
            'Pyramid Club won promotion from Tier 2.',
            'Attendance Club recorded attendance of 1,000!',
        ], array_column($merged, 'text'));
        $this->assertSame(['OUTLAY', 'PYRAMID', 'ATTENDANCE'], array_column($merged, 'category'));
    }

    public function testMergedEventsCarryTheEnrichedShapeForModalRendering(): void
    {
        $now = new \DateTimeImmutable();

        $ledgerEvents = LiveTelemetryService::buildLedgerEvents([
            ['serverTimestamp' => $now, 'clubName' => 'Ledger Club', 'payload' => ['ledger' => [
                ['category' => 'wages', 'amount' => -50000, 'description' => 'Week 1 payroll'],
            ]]],
        ], $now, 5);

        $merged = LiveTelemetryService::mergeEventsByRecency($ledgerEvents);

        // 'clubId' joined this shape with the boardroom overlay's per-club dossier:
        // attachClubDossiers() keys off it, so it has to survive the merge's own
        // key-by-key rebuild. See LiveTelemetryDossierTest for that regression.
        // 'trophy' joined with the CUP category for the same reason: the feed draws a
        // trophy sprite from it, and the whitelist would otherwise drop it silently —
        // see testCupWinsCarryTheirTrophyThroughTheMerge() in LiveTelemetryCupEventsTest.
        // Note this pins the WHITELIST's output, so it can only catch a key that should
        // not be here — a key wrongly *missing* from the whitelist matches it perfectly,
        // which is how `clubs` reached dev silently empty. testMergingKeepsEveryKeyAnEvent
        // Carries() below is the one that compares against what event() actually emits.
        $this->assertSame([
            'time', 'text', 'category', 'categoryLabel', 'club', 'detail', 'amountExact', 'timestampIso', 'meta', 'clubBadge', 'clubId', 'clubs', 'trophy', 'branding', 'card',
        ], array_keys($merged[0]));
        $this->assertSame('[BOARDROOM // OUTLAY]', $merged[0]['categoryLabel']);
        $this->assertSame('Ledger Club', $merged[0]['club']);
        $this->assertSame('£5', $merged[0]['amountExact']);
        $this->assertSame(['home' => null, 'away' => null, 'badge' => null], $merged[0]['clubBadge']);
    }

    public function testEventsCarryTheClubsKitAndBadgeConfigWhenPresentOnTheRow(): void
    {
        $now = new \DateTimeImmutable();
        $syncRows = [
            [
                'serverTimestamp' => $now,
                'clubName'        => 'Toro SD',
                'homeKitConfig'   => ['kit' => 'stripes', 'primary' => '#c8202f', 'secondary' => '#f4f3ee'],
                'awayKitConfig'   => ['kit' => 'hoops', 'primary' => '#000000', 'secondary' => '#ffffff'],
                'badgeConfig'     => ['badgeShape' => 'shield', 'initials' => 'TSD'],
                'payload'         => ['ledger' => [
                    ['category' => 'wages', 'amount' => -500, 'description' => 'Week 1 payroll'],
                ]],
            ],
        ];

        $events = LiveTelemetryService::buildLedgerEvents($syncRows, $now, 5);

        $this->assertSame(
            ['kit' => 'stripes', 'primary' => '#c8202f', 'secondary' => '#f4f3ee'],
            $events[0]['clubBadge']['home'],
        );
        $this->assertSame(
            ['kit' => 'hoops', 'primary' => '#000000', 'secondary' => '#ffffff'],
            $events[0]['clubBadge']['away'],
        );
        $this->assertSame(['badgeShape' => 'shield', 'initials' => 'TSD'], $events[0]['clubBadge']['badge']);
    }

    public function testLedgerEventsExcludeInvestorIncomeAndFanInitiativeCategories(): void
    {
        $now = new \DateTimeImmutable();
        $syncRows = [
            ['serverTimestamp' => $now, 'clubName' => 'Toro SD', 'payload' => ['ledger' => [
                ['category' => 'investor_income', 'amount' => -100, 'description' => 'Equity deal'],
                ['category' => 'fan_initiative', 'amount' => -100, 'description' => 'Fan event'],
            ]]],
        ];

        $events = LiveTelemetryService::buildLedgerEvents($syncRows, $now, 5);

        $this->assertSame([], $events);
    }

    public function testDressingRoomEventsSurfaceResolvedExcursionsWithFriction(): void
    {
        $now = new \DateTimeImmutable();
        $syncRows = [
            ['serverTimestamp' => $now, 'clubName' => 'Toro SD', 'payload' => ['excursions' => [
                [
                    'slug'    => 'escape-room-challenge',
                    'outcome' => [
                        'frictionCount' => 3,
                        'attendeeCount' => 20,
                        'moraleDelta'   => 5,
                        'summary'       => 'Submarine Escape Room was soured by 3 fallouts. Morale +5 across 20, 4 relationships strengthened.',
                        'frictions'     => [
                            ['playerName' => 'Alfonso Iglesias', 'otherName' => 'Jonay Domínguez', 'delta' => -7],
                        ],
                        'bonds' => [],
                    ],
                ],
            ]]],
        ];

        $events = LiveTelemetryService::buildDressingRoomEvents($syncRows, $now);

        $this->assertCount(1, $events);
        $this->assertSame('[DRESSING ROOM // RIFT]', $events[0]['categoryLabel']);
        $this->assertSame(
            'Toro SD — Submarine Escape Room was soured by 3 fallouts. Morale +5 across 20, 4 relationships strengthened.',
            $events[0]['text'],
        );
        $this->assertSame(3, $events[0]['meta']['frictionCount']);
        $this->assertSame(
            [['a' => 'Alfonso Iglesias', 'b' => 'Jonay Domínguez', 'delta' => -7]],
            $events[0]['meta']['frictions'],
        );
    }

    public function testDressingRoomEventsExcludeExcursionsWithoutFrictionOrUnresolved(): void
    {
        $now = new \DateTimeImmutable();
        $syncRows = [
            ['serverTimestamp' => $now, 'clubName' => 'Toro SD', 'payload' => ['excursions' => [
                ['slug' => 'a', 'outcome' => null],
                ['slug' => 'b', 'outcome' => ['frictionCount' => 0, 'summary' => 'Fine']],
            ]]],
        ];

        $events = LiveTelemetryService::buildDressingRoomEvents($syncRows, $now);

        $this->assertSame([], $events);
    }

    public function testDressingRoomEventsHandleMissingExcursionsKeyGracefully(): void
    {
        $events = LiveTelemetryService::buildDressingRoomEvents([
            ['serverTimestamp' => new \DateTimeImmutable(), 'clubName' => 'Toro SD', 'payload' => []],
        ], new \DateTimeImmutable());

        $this->assertSame([], $events);
    }

    public function testDilutionEventsParseEquityPercentAndCrossMatchPromiseAmount(): void
    {
        $now = new \DateTimeImmutable();
        $syncRows = [
            ['serverTimestamp' => $now, 'clubName' => 'Toro SD', 'payload' => [
                'ledger' => [
                    ['category' => 'investor_income', 'amount' => 310000000, 'description' => "Bert's Fencing — season 1 payment (5% equity)"],
                ],
                'promises' => [
                    ['type' => 'investment_contract', 'partyA' => ['name' => "Bert's Fencing"], 'offer' => ['type' => 'seasonal_payment', 'amountPence' => 3100000, 'repeatSeasons' => 3]],
                ],
            ]],
        ];

        $events = LiveTelemetryService::buildDilutionEvents($syncRows, $now);

        $this->assertCount(1, $events);
        $this->assertSame(5, $events[0]['meta']['equityPercent']);
        $this->assertSame("Bert's Fencing", $events[0]['meta']['counterparty']);
        $this->assertSame('£31,000', $events[0]['amountExact']);
    }

    public function testDilutionEventsOmitAmountWhenNoMatchingPromiseFound(): void
    {
        $now = new \DateTimeImmutable();
        $syncRows = [
            ['serverTimestamp' => $now, 'clubName' => 'Toro SD', 'payload' => [
                'ledger'   => [
                    ['category' => 'investor_income', 'amount' => 999999999, 'description' => 'Mystery Investor — season 1 payment (10% equity)'],
                ],
                'promises' => [],
            ]],
        ];

        $events = LiveTelemetryService::buildDilutionEvents($syncRows, $now);

        $this->assertNull($events[0]['amountExact']);
        $this->assertSame(10, $events[0]['meta']['equityPercent']);
    }

    public function testDilutionEventsIgnoreNonInvestorIncomeLedgerCategories(): void
    {
        $now = new \DateTimeImmutable();
        $events = LiveTelemetryService::buildDilutionEvents([
            ['serverTimestamp' => $now, 'clubName' => 'Toro SD', 'payload' => ['ledger' => [
                ['category' => 'upkeep', 'amount' => -100, 'description' => 'Facility maintenance'],
            ]]],
        ], $now);

        $this->assertSame([], $events);
    }

    public function testCovenantEventsSurfaceActiveLeaguePositionTerminationRisk(): void
    {
        $now = new \DateTimeImmutable();
        $syncRows = [
            ['serverTimestamp' => $now, 'clubName' => 'Toro SD', 'payload' => ['promises' => [
                [
                    'id'        => 'p1',
                    'type'      => 'investment_contract',
                    'status'    => 'active',
                    'partyA'    => ['name' => "Bert's Fencing"],
                    'offer'     => ['type' => 'seasonal_payment', 'amountPence' => 3100000, 'repeatSeasons' => 3],
                    'condition' => ['type' => 'league_position', 'target' => 5],
                ],
            ]]],
        ];

        $events = LiveTelemetryService::buildCovenantEvents($syncRows, $now);

        $this->assertCount(1, $events);
        $this->assertSame("Toro SD: Bert's Fencing covenant voids if league position slips below 5", $events[0]['text']);
        $this->assertSame('£93,000 total', $events[0]['amountExact']);
    }

    public function testCovenantEventsExcludeInactiveOrUnrelatedConditionPromises(): void
    {
        $now = new \DateTimeImmutable();
        $syncRows = [
            ['serverTimestamp' => $now, 'clubName' => 'Toro SD', 'payload' => ['promises' => [
                ['id' => 'p1', 'status' => 'voided', 'condition' => ['type' => 'league_position', 'target' => 5]],
                ['id' => 'p2', 'status' => 'active', 'condition' => ['type' => 'something_else', 'target' => 5]],
            ]]],
        ];

        $events = LiveTelemetryService::buildCovenantEvents($syncRows, $now);

        $this->assertSame([], $events);
    }

    public function testCovenantEventsShowPerWeekAmountForWeeklyPaymentOffers(): void
    {
        $now = new \DateTimeImmutable();
        $syncRows = [
            ['serverTimestamp' => $now, 'clubName' => 'Toro SD', 'payload' => ['promises' => [
                [
                    'id'        => 'p1',
                    'status'    => 'active',
                    'partyA'    => ['name' => 'The County Works'],
                    'offer'     => ['type' => 'weekly_payment', 'amountPence' => 132024],
                    'condition' => ['type' => 'tier_reached', 'target' => 8],
                ],
            ]]],
        ];

        $events = LiveTelemetryService::buildCovenantEvents($syncRows, $now);

        $this->assertSame('£1,320/week', $events[0]['amountExact']);
    }

    public function testTalismanEventsSurfaceHighestRatedQualifyingPlayerPerClub(): void
    {
        $now = new \DateTimeImmutable();
        $syncRows = [
            ['serverTimestamp' => $now, 'clubName' => 'Toro SD', 'payload' => ['playerStats' => [
                ['playerName' => 'Manolo Garrido', 'playerAge' => 27, 'appearances' => 3, 'goals' => 3, 'assists' => 1, 'averageRating' => 8.5],
                ['playerName' => 'Álvaro López', 'playerAge' => 28, 'appearances' => 4, 'goals' => 0, 'assists' => 5, 'averageRating' => 8.275],
                ['playerName' => 'Low Rated Guy', 'playerAge' => 20, 'appearances' => 2, 'goals' => 0, 'assists' => 0, 'averageRating' => 6.0],
            ]]],
        ];

        $events = LiveTelemetryService::buildTalismanEvents($syncRows, $now);

        $this->assertCount(1, $events);
        $this->assertSame('Manolo Garrido', $events[0]['meta']['playerName']);
        $this->assertSame(8.5, $events[0]['meta']['rating']);
    }

    public function testTalismanEventsExcludePlayersBelowRatingThreshold(): void
    {
        $now = new \DateTimeImmutable();
        $events = LiveTelemetryService::buildTalismanEvents([
            ['serverTimestamp' => $now, 'clubName' => 'Toro SD', 'payload' => ['playerStats' => [
                ['playerName' => 'Average Joe', 'averageRating' => 7.9],
            ]]],
        ], $now);

        $this->assertSame([], $events);
    }

    public function testTalismanEventsSurfaceGoalkeeperPeakRatingFromFixtures(): void
    {
        $now = new \DateTimeImmutable();
        $events = LiveTelemetryService::buildTalismanEvents([
            ['serverTimestamp' => $now, 'clubName' => 'Toro SD', 'payload' => [
                'seasonRecord' => ['goalsAgainst' => 2],
                'fixtures'     => [
                    ['homePlayerRatings' => [
                        ['playerName' => 'Vicente Cruz', 'position' => 'GK', 'rating' => 9.6],
                    ], 'awayPlayerRatings' => []],
                ],
            ]],
        ], $now);

        $this->assertCount(1, $events);
        $this->assertSame('Toro SD: Vicente Cruz peak rated 9.6, 2 conceded this window.', $events[0]['text']);
    }

    public function testCommunityEventsSurfaceFanInitiativeSpend(): void
    {
        $now = new \DateTimeImmutable();
        $events = LiveTelemetryService::buildCommunityEvents([
            ['serverTimestamp' => $now, 'clubName' => 'Toro SD', 'payload' => ['ledger' => [
                ['category' => 'fan_initiative', 'amount' => -400000000, 'description' => 'Fan event — venue & catering'],
            ]]],
        ], $now);

        $this->assertCount(1, $events);
        $this->assertSame('Toro SD invested in fan initiative: Fan event — venue & catering', $events[0]['text']);
        $this->assertNull($events[0]['amountExact']);
    }

    public function testCommunityEventsSurfaceExtremeSentimentReadings(): void
    {
        $now = new \DateTimeImmutable();
        $events = LiveTelemetryService::buildCommunityEvents([
            ['serverTimestamp' => $now, 'clubName' => 'Toro SD', 'payload' => ['attendance' => ['fanSentiment' => 90, 'fanMorale' => 95]]],
        ], $now);

        $this->assertCount(1, $events);
        $this->assertSame(90, $events[0]['meta']['fanSentiment']);
    }

    public function testCommunityEventsExcludeModerateSentiment(): void
    {
        $now = new \DateTimeImmutable();
        $events = LiveTelemetryService::buildCommunityEvents([
            ['serverTimestamp' => $now, 'clubName' => 'Toro SD', 'payload' => ['attendance' => ['fanSentiment' => 62, 'fanMorale' => 66]]],
        ], $now);

        $this->assertSame([], $events);
    }

    public function testComputeCommunityMoraleDeltaAveragesAcrossQualifyingClubs(): void
    {
        $now = new \DateTimeImmutable();
        $rows = [
            ['serverTimestamp' => $now->modify('-2 hours'), 'clubName' => 'Toro SD', 'payload' => ['attendance' => ['fanMorale' => 60]]],
            ['serverTimestamp' => $now, 'clubName' => 'Toro SD', 'payload' => ['attendance' => ['fanMorale' => 70]]],
        ];

        $this->assertSame(10, LiveTelemetryService::computeCommunityMoraleDelta($rows));
    }

    public function testComputeCommunityMoraleDeltaExcludesClubsWithOnlyOneReading(): void
    {
        $rows = [
            ['serverTimestamp' => new \DateTimeImmutable(), 'clubName' => 'Toro SD', 'payload' => ['attendance' => ['fanMorale' => 60]]],
        ];

        $this->assertNull(LiveTelemetryService::computeCommunityMoraleDelta($rows));
    }

    public function testAggregateSumsGoalsAndMatchesFromFixtures(): void
    {
        $result = LiveTelemetryService::aggregate([
            ['fixtures' => [
                ['fixtureId' => 'f1', 'homeGoals' => 2, 'awayGoals' => 1],
                ['fixtureId' => 'f2', 'homeGoals' => 0, 'awayGoals' => 0],
            ]],
            ['fixtures' => [
                ['fixtureId' => 'f3', 'homeGoals' => 3, 'awayGoals' => 2],
            ]],
        ]);

        $this->assertSame(8, $result['totalGoals']);
        $this->assertSame(3, $result['totalMatches']);
    }

    /**
     * fixtures[] carries the syncing club's WHOLE division's round, so every player-owned
     * club in a division reports the same fixtures — and a club syncing twice in the window
     * resends them again. Without dedup by fixtureId the headline goal count inflates with
     * the number of synced clubs rather than the number of matches played.
     */
    public function testAggregateDeduplicatesFixturesByFixtureIdAcrossPayloads(): void
    {
        $fixture = ['fixtureId' => 'shared-1', 'homeGoals' => 4, 'awayGoals' => 1];

        $result = LiveTelemetryService::aggregate([
            ['fixtures' => [$fixture]],
            ['fixtures' => [$fixture]],   // same club syncing again
            ['fixtures' => [$fixture]],   // the opponent reporting the same round
        ]);

        $this->assertSame(5, $result['totalGoals'], 'one fixture must contribute its goals once');
        $this->assertSame(1, $result['totalMatches']);
    }

    /** A fixture with no usable id is counted per occurrence — dropping it would understate real matches. */
    public function testAggregateCountsFixturesWithoutAnIdRatherThanDiscardingThem(): void
    {
        $result = LiveTelemetryService::aggregate([
            ['fixtures' => [
                ['homeGoals' => 1, 'awayGoals' => 1],
                ['fixtureId' => '', 'homeGoals' => 2, 'awayGoals' => 0],
            ]],
        ]);

        $this->assertSame(4, $result['totalGoals']);
        $this->assertSame(2, $result['totalMatches']);
    }

    /** The documented edge case: no matches must yield 0 and "0.00 G/Match", never a division by zero. */
    public function testAggregateReturnsZeroGoalsAndMatchesForPayloadsWithoutFixtures(): void
    {
        $result = LiveTelemetryService::aggregate([['form' => ['W', 'L']], []]);

        $this->assertSame(0, $result['totalGoals']);
        $this->assertSame(0, $result['totalMatches']);
    }

    public function testAggregateIgnoresMalformedFixtureEntries(): void
    {
        $result = LiveTelemetryService::aggregate([
            ['fixtures' => ['not-an-array', ['fixtureId' => 'f1', 'homeGoals' => 1, 'awayGoals' => 2]]],
        ]);

        $this->assertSame(3, $result['totalGoals']);
        $this->assertSame(1, $result['totalMatches']);
    }

    public function testComputeCommunityMoraleDeltaReturnsNullForEmptyInput(): void
    {
        $this->assertNull(LiveTelemetryService::computeCommunityMoraleDelta([]));
    }


    public function testTopTransferEventsRankByGrossFeeRegardlessOfDirection(): void
    {
        $now = new \DateTimeImmutable();
        $syncRows = [
            ['serverTimestamp' => $now, 'clubName' => 'Toro SD', 'payload' => ['transfers' => [
                ['type' => 'signing', 'playerName' => 'Small Fee Guy', 'playerPosition' => 'MID', 'destinationClub' => 'Toro SD', 'startingClub' => null, 'grossFee' => 500000],
            ]]],
            ['serverTimestamp' => $now, 'clubName' => 'Milano AC', 'payload' => ['transfers' => [
                ['type' => 'sale', 'playerName' => 'Marquee Man', 'playerPosition' => 'FWD', 'destinationClub' => 'Rival FC', 'startingClub' => 'Milano AC', 'grossFee' => 950000000],
            ]]],
        ];

        $events = LiveTelemetryService::buildTopTransferEvents($syncRows, $now, 5);

        $this->assertCount(2, $events);
        $this->assertSame('Rival FC sign Marquee Man from Milano AC for £9.5M.', $events[0]['text']);
        $this->assertSame('TOP_TRANSFER', $events[0]['category']);
        $this->assertSame('£9,500,000', $events[0]['amountExact']);
    }

    public function testTopTransferEventsExcludeZeroFeeAndNonFeeBearingTypes(): void
    {
        $now = new \DateTimeImmutable();
        $events = LiveTelemetryService::buildTopTransferEvents([
            ['serverTimestamp' => $now, 'clubName' => 'Toro SD', 'payload' => ['transfers' => [
                ['type' => 'free_release', 'playerName' => 'Released Guy', 'destinationClub' => '', 'grossFee' => 0],
                ['type' => 'loan', 'playerName' => 'Loanee', 'destinationClub' => 'Toro SD', 'grossFee' => 0],
                ['type' => 'signing', 'playerName' => '', 'destinationClub' => 'Toro SD', 'grossFee' => 100000],
            ]]],
        ], $now, 5);

        $this->assertSame([], $events);
    }

    public function testTopTransferEventsAreCappedToTheLimit(): void
    {
        $now = new \DateTimeImmutable();
        $transfers = [];
        for ($i = 0; $i < 8; $i++) {
            $transfers[] = ['type' => 'signing', 'playerName' => "Player {$i}", 'destinationClub' => 'Toro SD', 'grossFee' => 100000 + $i];
        }

        $events = LiveTelemetryService::buildTopTransferEvents(
            [['serverTimestamp' => $now, 'clubName' => 'Toro SD', 'payload' => ['transfers' => $transfers]]],
            $now,
            3,
        );

        $this->assertCount(3, $events);
        $this->assertSame('Player 7', $events[0]['meta']['playerName']);
    }

    public function testTopScorerEventsSurfaceHighestGoalscorerPerClub(): void
    {
        $now = new \DateTimeImmutable();
        $syncRows = [
            ['serverTimestamp' => $now, 'clubName' => 'Toro SD', 'payload' => ['playerStats' => [
                ['playerName' => 'Prolific Striker', 'appearances' => 5, 'goals' => 6, 'assists' => 2],
                ['playerName' => 'Bit-Part Sub', 'appearances' => 2, 'goals' => 1, 'assists' => 0],
            ]]],
        ];

        $events = LiveTelemetryService::buildTopScorerEvents($syncRows, $now);

        $this->assertCount(1, $events);
        $this->assertSame('TOP_SCORER', $events[0]['category']);
        $this->assertSame('Prolific Striker', $events[0]['meta']['playerName']);
        $this->assertSame(6, $events[0]['meta']['goals']);
    }

    public function testTopScorerEventsExcludePlayersBelowGoalsThreshold(): void
    {
        $now = new \DateTimeImmutable();
        $events = LiveTelemetryService::buildTopScorerEvents([
            ['serverTimestamp' => $now, 'clubName' => 'Toro SD', 'payload' => ['playerStats' => [
                ['playerName' => 'Just The One', 'goals' => 2],
            ]]],
        ], $now);

        $this->assertSame([], $events);
    }

    public function testSelectBalancedGivesEveryNonEmptySourceAtLeastOneSlotBeforeAnySourceGetsASecond(): void
    {
        $frequent = [['id' => 'f1'], ['id' => 'f2'], ['id' => 'f3'], ['id' => 'f4']];
        $rare     = [['id' => 'r1']];

        $selected = LiveTelemetryService::selectBalanced([$frequent, $rare], 3);

        $this->assertCount(3, $selected);
        $this->assertContains(['id' => 'r1'], $selected, 'the rare source must not be crowded out by the frequent one');
    }

    public function testSelectBalancedStopsAtLimitEvenWithSourcesRemaining(): void
    {
        $a = [['id' => 'a1'], ['id' => 'a2']];
        $b = [['id' => 'b1'], ['id' => 'b2']];

        $selected = LiveTelemetryService::selectBalanced([$a, $b], 2);

        $this->assertCount(2, $selected);
        $this->assertSame(['id' => 'a1'], $selected[0]);
        $this->assertSame(['id' => 'b1'], $selected[1]);
    }

    public function testSelectBalancedHandlesEmptySourcesGracefully(): void
    {
        $selected = LiveTelemetryService::selectBalanced([[], [['id' => 'only']]], 5);

        $this->assertSame([['id' => 'only']], $selected);
    }

    /**
     * memoryLimitToBytes() decides whether refresh() raises memory_limit at all, and it
     * has to cope with PHP's K/M/G shorthand — a plain (int) cast on "128M" reads 128
     * bytes, which would make the comparison against REFRESH_MEMORY_LIMIT_BYTES always
     * true and silently stop raising. Reached by reflection on purpose: the method stays
     * private because its only caller is a one-way ini bump with nothing observable to
     * assert from outside.
     */
    #[DataProvider('memoryLimitProvider')]
    public function testResolvesMemoryLimitShorthandToBytes(string $iniValue, int $expected): void
    {
        $method = new \ReflectionMethod(LiveTelemetryService::class, 'memoryLimitToBytes');

        $this->assertSame($expected, $method->invoke(null, $iniValue));
    }

    /** @return array<string, array{string, int}> */
    public static function memoryLimitProvider(): array
    {
        return [
            'php-fpm default'   => ['128M', 134217728],
            'the cron script'   => ['256M', 268435456],
            'gigabytes'         => ['1G', 1073741824],
            'kilobytes'         => ['2048K', 2097152],
            'lower-case suffix' => ['512m', 536870912],
            'plain bytes'       => ['134217728', 134217728],
            'unlimited'         => ['-1', -1],
            'unset'             => ['', 0],
        ];
    }

    /**
     * mergeEventsByRecency() rebuilds every event key-by-key, to drop the internal `at`
     * sort key before the events are persisted. That makes it a whitelist, and a key
     * missing from it is dropped in total silence — the generator keeps emitting it, the
     * column simply never receives it, and the endpoint serves the `?? []` fallback.
     *
     * That is not hypothetical: `clubs` shipped to dev missing from this list, and the
     * only symptom was an empty array in a payload that looked otherwise healthy. This
     * asserts the whitelist against what event() actually produces, so the next key added
     * to an event cannot be lost the same way.
     */
    public function testMergingKeepsEveryKeyAnEventCarries(): void
    {
        $at    = new \DateTimeImmutable('2026-10-26T01:00:00+00:00');
        $event = (new \ReflectionMethod(LiveTelemetryService::class, 'event'))->invoke(
            null,
            $at,
            $at,
            'TOP_TRANSFER',
            '[TRANSFER MARKET // RECORD FEE]',
            'Villa Rangers',
            'Villa Rangers sign A. Player from Oldham Warriors for £1.2M.',
            null,
            '£1,200,000',
            ['playerName' => 'A. Player'],
            ['home' => null, 'away' => null, 'badge' => null],
            'club-123',
            ['Oldham Warriors'],
        );

        $merged = LiveTelemetryService::mergeEventsByRecency([$event])[0];

        // `at` is dropped on purpose — it is a DateTimeImmutable that would serialize
        // into the json column as a PHP artifact. Everything else must survive.
        $expected = array_keys($event);
        unset($expected[array_search('at', $expected, true)]);

        $lost = array_values(array_diff($expected, array_keys($merged)));

        $this->assertSame([], $lost, sprintf(
            'mergeEventsByRecency() dropped %s. Add it to that method\'s whitelist — '
            . 'nothing else will tell you, the field just never reaches the database.',
            implode(', ', $lost),
        ));
    }

    /** The multi-club list is the reason the whitelist bug mattered, so pin its shape too. */
    public function testAnEventCarriesEveryClubItNames(): void
    {
        $at    = new \DateTimeImmutable('2026-10-26T01:00:00+00:00');
        $event = (new \ReflectionMethod(LiveTelemetryService::class, 'event'))->invoke(
            null,
            $at, $at, 'TOP_TRANSFER', '[X]', 'Villa Rangers', 'text', null, null, [],
            ['home' => null, 'away' => null, 'badge' => ['badgeShape' => 'round']],
            'club-123',
            ['Oldham Warriors', '', 'Villa Rangers'],
        );

        $merged = LiveTelemetryService::mergeEventsByRecency([$event])[0];

        $this->assertCount(2, $merged['clubs'], 'blank names and the primary club repeated are skipped');
        $this->assertSame('Villa Rangers', $merged['clubs'][0]['name']);
        $this->assertSame('club-123', $merged['clubs'][0]['clubId']);
        $this->assertNotNull($merged['clubs'][0]['badge']);

        // The other side of a transfer is free text out of the sync payload: no Club row,
        // so no badge. Null here means "no row", not "no kit set".
        $this->assertSame('Oldham Warriors', $merged['clubs'][1]['name']);
        $this->assertNull($merged['clubs'][1]['clubId']);
        $this->assertNull($merged['clubs'][1]['badge']);
    }
}
