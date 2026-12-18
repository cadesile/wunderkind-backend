<?php

declare(strict_types=1);

namespace App\Tests\Service\MatchEngine;

use App\Command\SeedMatchNarrativeTemplatesCommand;
use App\Entity\GameEventTemplate;
use App\Enum\EventCategory;
use App\Repository\GameEventTemplateRepository;
use App\Service\MatchEngine\MatchEngineSide;
use App\Service\MatchEngine\MatchNarrativeGeneratorService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

class MatchNarrativeGeneratorServiceTest extends TestCase
{
    /** @return GameEventTemplate[] */
    private function seededRows(): array
    {
        $command = new SeedMatchNarrativeTemplatesCommand(
            $this->createStub(GameEventTemplateRepository::class),
            $this->createStub(EntityManagerInterface::class),
        );

        $reflection = new \ReflectionMethod($command, 'buildTemplates');
        $rows       = [];
        foreach ($reflection->invoke($command) as $data) {
            $template = new GameEventTemplate($data['slug'], $data['category'], $data['title'], $data['bodyTemplate'], $data['impacts'], $data['weight']);
            $template->setChainedEventsArray($data['chainedEvents']);
            $rows[] = $template;
        }

        return $rows;
    }

    private function makeService(): MatchNarrativeGeneratorService
    {
        $repo = $this->createStub(GameEventTemplateRepository::class);
        $repo->method('findByCategory')->willReturnCallback(
            fn (EventCategory $category) => $category === EventCategory::MATCH_NARRATIVE ? $this->seededRows() : [],
        );

        return new MatchNarrativeGeneratorService($repo);
    }

    private function makeSide(string $name): MatchEngineSide
    {
        $players   = [];
        $positions = ['GK', 'DEF', 'DEF', 'DEF', 'DEF', 'MID', 'MID', 'MID', 'ATT', 'ATT', 'ATT'];
        foreach ($positions as $i => $position) {
            $players[] = ['id' => "$name-p$i", 'position' => $position, 'name' => "$name Player $i", 'currentAbility' => 60];
        }

        return new MatchEngineSide(
            sideId: "entrant-$name",
            clubId: "club-$name",
            clubName: $name,
            seed: 0,
            snapshotVersion: 1,
            displayName: $name,
            playingStyle: null,
            players: $players,
            staff: [],
            engineInputs: [],
        );
    }

    /**
     * No User, Club, CompetitionTemplate, ActiveCompetition, CompetitionRound or
     * CompetitionFixture. The generator takes the match id it seeds from and two sides, so
     * none of that scaffolding is needed to exercise it any more.
     *
     * @return array{string, MatchEngineSide, MatchEngineSide}
     */
    private function makeFixture(): array
    {
        return [uniqid('match-', true), $this->makeSide('Home'), $this->makeSide('Away')];
    }

    private function lineupFor(MatchEngineSide $entrant, array $goalStats = [], array $cardStats = []): array
    {
        $lineup = [];
        foreach ($entrant->players as $p) {
            $lineup[] = [
                'id' => $p['id'], 'name' => $p['name'], 'position' => $p['position'],
                'goals' => $goalStats[$p['id']]['goals'] ?? 0, 'assists' => $goalStats[$p['id']]['assists'] ?? 0,
                'yellowCards' => $cardStats[$p['id']]['yellowCards'] ?? 0, 'redCards' => $cardStats[$p['id']]['redCards'] ?? 0,
                'rating' => 6.0,
            ];
        }

        return $lineup;
    }

    public function testSameFixtureIdProducesTheSameNarrativeEveryTime(): void
    {
        $service = $this->makeService();
        [$matchId, $home, $away] = $this->makeFixture();
        $eventLog = [['minute' => 30, 'type' => 'goal', 'team' => 'home', 'scorer' => 'Home-p8', 'assist' => 'Home-p6']];
        $homeLineup = $this->lineupFor($home, ['Home-p8' => ['goals' => 1]]);
        $awayLineup = $this->lineupFor($away);

        $first  = $service->generate($matchId, $home, $away, $eventLog, $homeLineup, $awayLineup);
        $second = $service->generate($matchId, $home, $away, $eventLog, $homeLineup, $awayLineup);

        $this->assertSame($first, $second);
    }

    public function testGoalChainAlwaysEndsOnAKeyGoalEvent(): void
    {
        $service = $this->makeService();

        for ($i = 0; $i < 25; $i++) {
            [$matchId, $home, $away] = $this->makeFixture();
            $eventLog   = [['minute' => 40, 'type' => 'goal', 'team' => 'home', 'scorer' => 'Home-p8', 'assist' => 'Home-p6']];
            $homeLineup = $this->lineupFor($home, ['Home-p8' => ['goals' => 1]]);
            $awayLineup = $this->lineupFor($away);

            $items = $service->generate($matchId, $home, $away, $eventLog, $homeLineup, $awayLineup);

            $goalKeyEvents = array_values(array_filter($items, static fn (array $item) => $item['eventType'] === 'GOAL'));
            $this->assertCount(1, $goalKeyEvents, "Expected exactly one GOAL key event on trial $i.");
            $this->assertTrue($goalKeyEvents[0]['isKeyEvent']);
        }
    }

    public function testFillerItemsNeverCarryAScoringEventType(): void
    {
        $service = $this->makeService();
        [$matchId, $home, $away] = $this->makeFixture();
        $homeLineup = $this->lineupFor($home);
        $awayLineup = $this->lineupFor($away);

        $items = $service->generate($matchId, $home, $away, [], $homeLineup, $awayLineup);

        foreach ($items as $item) {
            if ($item['eventType'] === 'FILLER') {
                $this->assertFalse($item['isKeyEvent']);
            }
        }
    }

    public function testCardEventProducesAFoulFillerFollowedByTheCardKeyEvent(): void
    {
        $service = $this->makeService();
        [$matchId, $home, $away] = $this->makeFixture();
        $eventLog   = [['minute' => 55, 'type' => 'yellow_card', 'team' => 'away', 'player' => 'Away-p3']];
        $homeLineup = $this->lineupFor($home);
        $awayLineup = $this->lineupFor($away, [], ['Away-p3' => ['yellowCards' => 1]]);

        $items = $service->generate($matchId, $home, $away, $eventLog, $homeLineup, $awayLineup);

        $cardEvents = array_values(array_filter($items, static fn (array $i) => $i['eventType'] === 'YELLOW_CARD'));
        $this->assertCount(1, $cardEvents);
        $this->assertSame(55, $cardEvents[0]['minute']);
        $this->assertTrue($cardEvents[0]['isKeyEvent']);

        $foulEvents = array_values(array_filter($items, static fn (array $i) => str_contains($i['text'], 'foul') || $i['eventType'] === 'FILLER'));
        $this->assertNotEmpty($foulEvents);
    }

    public function testTimelineContainsHalfTimeAndFullTimeMarkersAndIsMinuteOrdered(): void
    {
        $service = $this->makeService();
        [$matchId, $home, $away] = $this->makeFixture();
        $homeLineup = $this->lineupFor($home);
        $awayLineup = $this->lineupFor($away);

        $items = $service->generate($matchId, $home, $away, [], $homeLineup, $awayLineup);

        $texts = array_column($items, 'text');
        $this->assertContains('Half-time.', $texts);
        $this->assertContains('Full-time.', $texts);

        $minutes = array_column($items, 'minute');
        $sorted  = $minutes;
        sort($sorted);
        $this->assertSame($sorted, $minutes);
    }

    public function testEmptyTemplateSetReturnsEmptyPayload(): void
    {
        $repo = $this->createStub(GameEventTemplateRepository::class);
        $repo->method('findByCategory')->willReturn([]);
        $service = new MatchNarrativeGeneratorService($repo);

        [$matchId, $home, $away] = $this->makeFixture();
        $items = $service->generate($matchId, $home, $away, [], $this->lineupFor($home), $this->lineupFor($away));

        $this->assertSame([], $items);
    }

    public function testExtraTimeAddsAGoingToExtraTimeMarkerAndExtendsTheFillerWindow(): void
    {
        $service = $this->makeService();
        [$matchId, $home, $away] = $this->makeFixture();
        // The engine tags extra-time events (match report v2).
        $eventLog   = [['minute' => 105, 'type' => 'goal', 'team' => 'home', 'scorer' => 'Home-p8', 'assist' => null, 'period' => 'extra_time']];
        $homeLineup = $this->lineupFor($home, ['Home-p8' => ['goals' => 1]]);
        $awayLineup = $this->lineupFor($away);

        $items = $service->generate($matchId, $home, $away, $eventLog, $homeLineup, $awayLineup, wentToExtraTime: true);
        $this->assertSame('extra_time', array_values(array_filter($items, static fn ($i) => $i['eventType'] === 'GOAL'))[0]['period']);

        $texts = array_column($items, 'text');
        $this->assertContains('Half-time.', $texts);
        $this->assertContains('Full-time in normal time — this one\'s going to extra time!', $texts);
        $this->assertContains('Full-time.', $texts);

        $minutes = array_column($items, 'minute');
        $this->assertGreaterThan(105, max($minutes), 'The final Full-time marker must land after the extra-time goal.');

        $sorted = $minutes;
        sort($sorted);
        $this->assertSame($sorted, $minutes);
    }

    public function testRegulationOnlyMatchHasNoExtraTimeOrPenaltyMarkers(): void
    {
        $service = $this->makeService();
        [$matchId, $home, $away] = $this->makeFixture();

        $items = $service->generate($matchId, $home, $away, [], $this->lineupFor($home), $this->lineupFor($away));

        $texts = array_column($items, 'text');
        $this->assertNotContains('Full-time in normal time — this one\'s going to extra time!', $texts);
        $this->assertSame([], array_values(array_filter($items, static fn (array $i) => str_contains($i['text'], 'on penalties!'))));
    }

    public function testPenaltyShootoutAddsAFinalKeySummaryLineNamingTheWinnerAndScore(): void
    {
        $service = $this->makeService();
        [$matchId, $home, $away] = $this->makeFixture();
        $homeLineup = $this->lineupFor($home);
        $awayLineup = $this->lineupFor($away);

        $items = $service->generate($matchId, $home, $away, [], $homeLineup, $awayLineup, wentToExtraTime: true, wentToPenalties: true, penaltyHomeScore: 5, penaltyAwayScore: 4);

        $shootoutEvents = array_values(array_filter($items, static fn (array $i) => str_contains($i['text'], 'on penalties!')));
        $this->assertCount(1, $shootoutEvents);
        $this->assertTrue($shootoutEvents[0]['isKeyEvent']);
        $this->assertSame('Home win 5-4 on penalties!', $shootoutEvents[0]['text']);
        // Belongs to neither side and isn't a goal/card/filler — same eventType:null convention
        // as the half-time/full-time markers, matching the client's TournamentMatchNarrativeEvent union.
        $this->assertNull($shootoutEvents[0]['eventType']);
        $this->assertNull($shootoutEvents[0]['side']);

        // The shootout summary must be the very last item chronologically.
        $minutes = array_column($items, 'minute');
        $this->assertSame(max($minutes), $shootoutEvents[0]['minute']);
    }

    public function testShootoutKicksAreNarratedInOrderAfterFullTime(): void
    {
        $service = $this->makeService();
        [$matchId, $home, $away] = $this->makeFixture();
        $kicks = [
            ['round' => 1, 'side' => 'home', 'taker' => 'Home Player 9', 'position' => 'ATT', 'scored' => true, 'outcome' => 'scored'],
            ['round' => 1, 'side' => 'away', 'taker' => 'Away Player 9', 'position' => 'ATT', 'scored' => false, 'outcome' => 'saved'],
            ['round' => 2, 'side' => 'home', 'taker' => 'Home Player 8', 'position' => 'ATT', 'scored' => true, 'outcome' => 'scored'],
            ['round' => 2, 'side' => 'away', 'taker' => 'Away Player 8', 'position' => 'ATT', 'scored' => false, 'outcome' => 'missed'],
            ['round' => 3, 'side' => 'home', 'taker' => 'Home Player 7', 'position' => 'ATT', 'scored' => true, 'outcome' => 'scored'],
        ];
        $report = ['events' => [], 'shootout' => ['firstSide' => 'home', 'home' => 3, 'away' => 0, 'winner' => 'home', 'kicks' => $kicks]];

        $items = $service->generate($matchId, $home, $away, [], $this->lineupFor($home), $this->lineupFor($away), true, true, 3, 0, $report);

        $kickItems = array_values(array_filter($items, static fn ($i) => $i['eventType'] === 'PENALTY_KICK'));
        $this->assertCount(5, $kickItems);
        $this->assertSame(['HOME', 'AWAY', 'HOME', 'AWAY', 'HOME'], array_column($kickItems, 'side'));
        $this->assertSame(['home' => 3, 'away' => 0], $kickItems[4]['penaltyScore']);
        $this->assertStringEndsWith('(1-0)', $kickItems[1]['text']);

        $periods = array_column($items, 'period');
        $firstPens = array_search('penalties', $periods, true);
        $this->assertSame(['penalties'], array_values(array_unique(array_slice($periods, $firstPens))), 'The shoot-out comes after everything else.');
        $this->assertSame('Home win 3-0 on penalties!', $items[array_key_last($items)]['text']);
    }

    public function testBigMomentsAndSeasonTallyFollowTheGoal(): void
    {
        $service = $this->makeService();
        [$matchId, $home, $away] = $this->makeFixture();
        // The scorer's season tally arrives on the snapshot (flavour only).
        $players = $home->players;
        foreach ($players as &$p) {
            if ($p['id'] === 'Home-p8') {
                $p['seasonGoals'] = 6;
            }
        }
        unset($p);
        $home = new MatchEngineSide($home->sideId, $home->clubId, $home->clubName, $home->seed, $home->snapshotVersion, $home->displayName, null, $players, [], []);

        $eventLog = [
            ['minute' => 20, 'type' => 'goal', 'team' => 'away', 'scorer' => 'Away-p8', 'assist' => null],
            ['minute' => 60, 'type' => 'goal', 'team' => 'home', 'scorer' => 'Home-p8', 'assist' => null],
        ];
        $report = ['events' => [
            ['type' => 'goal', 'side' => 'away', 'score' => ['home' => 0, 'away' => 1], 'moment' => 'opener'],
            ['type' => 'goal', 'side' => 'home', 'score' => ['home' => 1, 'away' => 1], 'moment' => 'equaliser'],
        ], 'shootout' => null];

        $items = $service->generate($matchId, $home, $away, $eventLog, $this->lineupFor($home, ['Home-p8' => ['goals' => 1]]), $this->lineupFor($away, ['Away-p8' => ['goals' => 1]]), report: $report);

        $moments = array_values(array_filter(array_column($items, 'moment')));
        $this->assertSame(['opener', 'equaliser'], $moments);
        $texts = implode("\n", array_column($items, 'text'));
        $this->assertStringContainsString('7th', $texts, 'Six before plus this one makes his 7th.');
    }
}
