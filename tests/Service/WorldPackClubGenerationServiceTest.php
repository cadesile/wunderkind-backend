<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Agent;
use App\Entity\GameConfig;
use App\Entity\NpcClub;
use App\Entity\PoolConfig;
use App\Entity\Scout;
use App\Entity\Staff;
use App\EventSubscriber\PersonalityLifecycleSubscriber;
use App\Repository\GameConfigRepository;
use App\Repository\PoolConfigRepository;
use App\Service\NameGeneratorService;
use App\Service\Personality\PersonalityGeneratorService;
use App\Service\PlayerGenerationService;
use App\Service\ScoutGenerationService;
use App\Service\ScoutWageCalculator;
use App\Service\ScoutAbilityCalculator;
use App\Service\StaffGenerationService;
use App\Service\WorldPackClubGenerationService;
use App\Service\WorldPackSnapshotBuilder;
use App\Enum\CitySize;
use PHPUnit\Framework\TestCase;
use App\Tests\Support\ReferenceSquadDoubles;

class WorldPackClubGenerationServiceTest extends TestCase
{
    private function evenPositionWeights(): PoolConfig
    {
        $cfg = new PoolConfig();
        $cfg->setPositionWeightGk(1);
        $cfg->setPositionWeightDef(1);
        $cfg->setPositionWeightMid(1);
        $cfg->setPositionWeightAtt(1);
        return $cfg;
    }

    private function makeService(): WorldPackClubGenerationService
    {
        $nameGen = $this->createStub(NameGeneratorService::class);
        $nameGen->method('getRandomNationality')->willReturn('English');
        $nameGen->method('generateName')->willReturn('Test Person');
        $nameGen->method('generatePlayerName')->willReturn(['firstName' => 'Test', 'lastName' => 'Player']);

        $poolConfigRepo = $this->createStub(PoolConfigRepository::class);
        $poolConfigRepo->method('getConfig')->willReturn(new PoolConfig());

        $gameConfigRepo = $this->createStub(GameConfigRepository::class);
        $gameConfigRepo->method('getConfig')->willReturn(new GameConfig());

        $personalityLifecycle = new PersonalityLifecycleSubscriber(new PersonalityGeneratorService());

        // A REAL WageModelResolver over stubbed repositories: it is final and cannot be
        // doubled, and with a default GameConfig the wage model is `legacy`, so every figure
        // here is what this test file was written against.
        $wageModel = new \App\Service\Economy\WageModelResolver(
            $gameConfigRepo,
            new \App\Service\Economy\EconomyScaleResolver(
                $gameConfigRepo,
                $this->createStub(\App\Repository\StarterConfigRepository::class),
                $this->createStub(\App\Repository\Location\CountryProfileRepository::class),
                ReferenceSquadDoubles::poolConfigRepository(),
                ReferenceSquadDoubles::playerGeneration(),
            ),
            new \App\Service\Economy\TierBandScaleResolver(
                $this->createStub(\App\Repository\StarterConfigRepository::class),
            ),
        );

        $playerGen = new PlayerGenerationService($nameGen, $poolConfigRepo, new PersonalityGeneratorService());
        // NAMED, so the next constructor change cannot shift a stub into the wrong slot — which
        // is what removing GameConfigRepository from this service did to every positional
        // argument after it.
        // A REAL StaffAbilityRangeService over the same stubbed PoolConfig repository (it is
        // final, and it is pure resolution). With nothing authored it falls through to
        // DEFAULT_TIER_BANDS, which is all these count-and-wiring tests need — the band
        // itself is pinned by StaffAbilityRangeServiceTest and StaffGenerationServiceTest.
        $staffAbilityRanges = new \App\Service\StaffAbilityRangeService(
            $poolConfigRepo,
            $this->createStub(\App\Repository\StarterConfigRepository::class),
            $this->createStub(\Doctrine\ORM\EntityManagerInterface::class),
        );

        $staffGen  = new StaffGenerationService(
            poolConfigRepo: $poolConfigRepo,
            nameGenerator: $nameGen,
            personalityLifecycle: $personalityLifecycle,
            wageModel: $wageModel,
            staffAbilityRanges: $staffAbilityRanges,
        );
        $scoutGen  = new ScoutGenerationService(
            $poolConfigRepo,
            $nameGen,
            $personalityLifecycle,
            new ScoutWageCalculator($poolConfigRepo),
            new ScoutAbilityCalculator(),
            $staffAbilityRanges,
        );

        return new WorldPackClubGenerationService(
            $playerGen,
            $staffGen,
            $scoutGen,
            new WorldPackSnapshotBuilder(),
            $nameGen,
            $wageModel,
        );
    }

    /** @return array{min: int, max: int} */
    private function abilityRange(): array
    {
        return ['min' => 10, 'max' => 90];
    }

    private function tierConf(array $overrides = []): array
    {
        return array_merge([
            'playerMin'               => 15,
            'playerMax'               => 15,
            'managerCount'            => 1,
            'coachCount'              => 3,
            'chairmanCount'           => 1,
            'directorOfFootballCount' => 1,
            'facilityManagerCount'    => 1,
            'scoutCount'              => 2,
            'foreignPercent'          => 0,
        ], $overrides);
    }

    public function testGeneratePlayersProducesExactlyPlayerMinMaxCount(): void
    {
        $service = $this->makeService();
        $players = $service->generatePlayers($this->tierConf(['playerMin' => 15, 'playerMax' => 15]), $this->abilityRange(), 'English', $this->evenPositionWeights(), []);

        $this->assertCount(15, $players);
    }

    public function testGeneratePlayersRespectsChangedPlayerMinMax(): void
    {
        $service = $this->makeService();

        $small = $service->generatePlayers($this->tierConf(['playerMin' => 8, 'playerMax' => 8]), $this->abilityRange(), 'English', $this->evenPositionWeights(), []);
        $large = $service->generatePlayers($this->tierConf(['playerMin' => 30, 'playerMax' => 30]), $this->abilityRange(), 'English', $this->evenPositionWeights(), []);

        $this->assertCount(8, $small);
        $this->assertCount(30, $large);
    }

    /** Complete squads (Courtney, 2026-12-08): never below min + buffer, never above max. */
    public function testGeneratePlayersNeverRollsBelowTheCompleteSquadFloor(): void
    {
        $service = $this->makeService();

        for ($i = 0; $i < 20; $i++) {
            $players = $service->generatePlayers($this->tierConf(['playerMin' => 12, 'playerMax' => 18]), $this->abilityRange(), 'English', $this->evenPositionWeights(), []);
            $this->assertGreaterThanOrEqual(12 + WorldPackClubGenerationService::COMPLETE_SQUAD_BUFFER, count($players));
            $this->assertLessThanOrEqual(18, count($players));
        }

        // A narrow band caps the buffer at the maximum.
        $narrow = $service->generatePlayers($this->tierConf(['playerMin' => 12, 'playerMax' => 13]), $this->abilityRange(), 'English', $this->evenPositionWeights(), []);
        $this->assertCount(13, $narrow);
    }

    /** Fill the formation (Courtney, 2026-12-08): every NPC squad covers its formation at the tier minimum. */
    public function testGeneratePlayersFillsTheFormationShapeAtTheTierMinimum(): void
    {
        $service = $this->makeService();

        foreach (array_keys(WorldPackClubGenerationService::NPC_FORMATIONS) as $formation) {
            $need = WorldPackClubGenerationService::formationShape(WorldPackClubGenerationService::NPC_FORMATIONS[$formation], 16);
            for ($i = 0; $i < 5; $i++) {
                $players = $service->generatePlayers($this->tierConf(['playerMin' => 16, 'playerMax' => 20]), $this->abilityRange(), 'English', $this->evenPositionWeights(), [], $formation);
                $have = ['GK' => 0, 'DEF' => 0, 'MID' => 0, 'ATT' => 0];
                foreach ($players as $p) {
                    $have[$p->getPosition()->value]++;
                }
                foreach ($need as $pos => $n) {
                    $this->assertGreaterThanOrEqual($n, $have[$pos], "$formation $pos");
                }
                $this->assertGreaterThanOrEqual(18, count($players));
                $this->assertLessThanOrEqual(20, count($players));
            }
        }
    }

    public function testFormationShapeMatchesTheAppDistribution(): void
    {
        // The app's distributeAcrossPositions(4-3-3, 16) is {GK:2, DEF:6, MID:4, ATT:4}.
        $shape = WorldPackClubGenerationService::formationShape(WorldPackClubGenerationService::NPC_FORMATIONS['4-3-3'], 16);
        $this->assertSame(['GK' => 2, 'DEF' => 6, 'MID' => 4, 'ATT' => 4], $shape);
    }

    public function testGeneratePlayersAssignsAgentsFromGivenPool(): void
    {
        $agent   = new Agent('Test Agent');
        $service = $this->makeService();

        $players = $service->generatePlayers($this->tierConf(['playerMin' => 5, 'playerMax' => 5]), $this->abilityRange(), 'English', $this->evenPositionWeights(), [$agent]);

        foreach ($players as $player) {
            $this->assertSame($agent, $player->getAgent());
        }
    }

    /**
     * ⚠️ REVERSED AT v11 (2026-11-18), from `testGeneratePlayersSetsContractValue`.
     *
     * Generation used to price every world-pack player through
     * `WageModelResolver::playerWeeklyPence()`, because the pack stored the figure. Nothing is
     * priced at generation now: the pack carries no `contractValue` at all
     * (`WorldPackCarriesNoMoneyTest`), and the device prices each player from the published
     * tier wage scale when it ingests him.
     *
     * `PlayerGenerationService::generate()` leaves `contractValue` at its 0 default, so this
     * asserts that 0 — which is CORRECT here precisely because it is never serialised and
     * never read. Asserting it rather than ignoring it is the point: a non-zero value would
     * mean something has started pricing at generation again, and the whole gain of v11 is
     * that re-authoring a turnover figure needs no version bump and no regeneration.
     */
    public function testGeneratePlayersLeavesThemUnpricedForTheDeviceToPrice(): void
    {
        $service = $this->makeService();
        $players = $service->generatePlayers($this->tierConf(['playerMin' => 3, 'playerMax' => 3]), $this->abilityRange(), 'English', $this->evenPositionWeights(), []);

        $this->assertNotEmpty($players);
        foreach ($players as $player) {
            $this->assertSame(
                0,
                $player->getContractValue(),
                'nothing prices at generation since v11 — the device does it at init',
            );
        }
    }

    public function testGenerateStaffProducesConfiguredCounts(): void
    {
        $service = $this->makeService();
        $staff   = $service->generateStaff($this->tierConf([
            'managerCount'            => 1,
            'coachCount'              => 5,
            'chairmanCount'           => 1,
            'directorOfFootballCount' => 1,
            'facilityManagerCount'    => 1,
        ]), 'English');

        $this->assertCount(9, $staff);
        $roles = array_map(static fn (Staff $s) => $s->getRole()->value, $staff);
        $this->assertSame(1, count(array_filter($roles, static fn ($r) => $r === 'manager')));
        $this->assertSame(5, count(array_filter($roles, static fn ($r) => $r === 'coach')));
        $this->assertSame(1, count(array_filter($roles, static fn ($r) => $r === 'chairman')));
        $this->assertSame(1, count(array_filter($roles, static fn ($r) => $r === 'director_of_football')));
        $this->assertSame(1, count(array_filter($roles, static fn ($r) => $r === 'facility_manager')));
    }

    public function testGenerateStaffOmitsZeroConfiguredRoles(): void
    {
        $service = $this->makeService();
        $staff   = $service->generateStaff($this->tierConf([
            'directorOfFootballCount' => 0,
            'facilityManagerCount'    => 0,
        ]), 'English');

        $roles = array_map(static fn (Staff $s) => $s->getRole()->value, $staff);
        $this->assertNotContains('director_of_football', $roles);
        $this->assertNotContains('facility_manager', $roles);
    }

    public function testGenerateScoutsProducesConfiguredCount(): void
    {
        $service = $this->makeService();

        $none = $service->generateScouts($this->tierConf(['scoutCount' => 0]), 'English');
        $some = $service->generateScouts($this->tierConf(['scoutCount' => 4]), 'English');

        $this->assertCount(0, $none);
        $this->assertCount(4, $some);
        foreach ($some as $scout) {
            $this->assertInstanceOf(Scout::class, $scout);
        }
    }

    public function testBuildSnapshotDelegatesToSnapshotBuilder(): void
    {
        $service = $this->makeService();
        $club    = new NpcClub('Test FC', 'EN', 8, 50, '#111111', '#eeeeee', 100_000, [], citySize: CitySize::MEDIUM);

        $players = $service->generatePlayers($this->tierConf(['playerMin' => 2, 'playerMax' => 2]), $this->abilityRange(), 'English', $this->evenPositionWeights(), []);
        $staff   = $service->generateStaff($this->tierConf(['managerCount' => 1, 'coachCount' => 0, 'chairmanCount' => 0, 'directorOfFootballCount' => 0, 'facilityManagerCount' => 0]), 'English');
        $scouts  = $service->generateScouts($this->tierConf(['scoutCount' => 0]), 'English');

        $snapshot = $service->buildSnapshot($club, $players, $staff, $scouts);

        $this->assertSame('Test FC', $snapshot['name']);
        $this->assertCount(2, $snapshot['players']);
        $this->assertCount(1, $snapshot['staff']);
        $this->assertCount(0, $snapshot['scouts']);
    }
}
