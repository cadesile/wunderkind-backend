<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Club;
use App\Entity\ClubFacility;
use App\Entity\MatchResult;
use App\Entity\User;
use App\Repository\ClubFacilityRepository;
use App\Service\Facility\FacilityConfigBuilder;
use PHPUnit\Framework\TestCase;

/**
 * buildStadiumConfig() — the half of the spotlight snapshot that is merged over
 * stadium-compositor.js's DEFAULT_STADIUM_CONFIG. That default is a demo config
 * (shop:true, carpark:true, museum:false, red seats, a 2-1 scoreboard), so every
 * assertion here is really "we overrode the demo value", not "we set a field".
 */
class ClubSpotlightStadiumConfigTest extends TestCase
{
    /** @param array<string,int> $facilityLevels */
    private function stadiumConfig(
        array $facilityLevels,
        ?array $homeKitConfig = null,
        array $recentResults = [],
    ): array {
        $club = $this->club($homeKitConfig);

        $facilityRepo = $this->createStub(ClubFacilityRepository::class);
        $facilityRepo->method('findBy')->willReturn(array_map(
            static fn (string $slug): ClubFacility => new ClubFacility($club, $slug, $facilityLevels[$slug]),
            array_keys($facilityLevels),
        ));

        $service = new FacilityConfigBuilder($facilityRepo);

        return $service->buildStadium($club, $recentResults);
    }

    /** The app dresses the ground for a booked fan event; the flag arrives with the weekly sync's fan snapshot. */
    public function testABookedFanEventDressesTheGround(): void
    {
        $facilityRepo = $this->createStub(ClubFacilityRepository::class);
        $facilityRepo->method('findBy')->willReturn([]);
        $builder = new FacilityConfigBuilder($facilityRepo);
        $club    = $this->club();

        self::assertFalse($builder->buildStadium($club, [])['carnival']);

        $club->applyAttendanceSnapshot(['fanEventBooked' => true]);
        self::assertTrue($builder->buildStadium($club, [])['carnival']);

        // A snapshot from an app that does not send the flag leaves it alone; the sync DTO defaults it to false.
        $club->applyAttendanceSnapshot(['fanCount' => 10]);
        self::assertTrue($builder->buildStadium($club, [])['carnival']);

        $club->applyAttendanceSnapshot(['fanEventBooked' => false]);
        self::assertFalse($builder->buildStadium($club, [])['carnival']);
    }

    private function club(?array $homeKitConfig = null): Club
    {
        $user = new User('owner@spotlight.test');
        $club = new Club('Test FC', $user);
        if ($homeKitConfig !== null) {
            $club->setHomeKitConfig($homeKitConfig);
        }

        return $club;
    }

    /**
     * The `surrounds` variant is derived from the club's LEAGUE TIER — the one signal
     * the backend already holds that says anything about a club's setting. Climbing the
     * pyramid moves a club from an industrial fringe to a city centre.
     *
     * Note tier 1 is the TOP division and 8 is where new clubs start, so the ladder
     * reads downwards; getting that inversion backwards would put brand-new clubs in a
     * city centre and champions on an industrial estate.
     */
    public function testSurroundsIsDerivedFromLeagueTier(): void
    {
        $expected = [
            1 => 'city',       2 => 'city',
            3 => 'suburban',   4 => 'suburban',
            5 => 'terraces',   6 => 'terraces',
            7 => 'industrial', 8 => 'industrial',
        ];

        foreach ($expected as $tier => $variant) {
            $club = $this->club();
            $club->setCurrentLeague($this->league($tier));

            self::assertSame($variant, FacilityConfigBuilder::surroundsFor($club), "tier {$tier}");
        }
    }

    /**
     * 'parkland' IS the previous drop's trees-only look, so a club with no league
     * renders exactly as it did before the v3 sprite — not as someone else's city.
     */
    public function testAClubWithNoLeagueKeepsTheOldTreesOnlyLook(): void
    {
        self::assertSame('parkland', FacilityConfigBuilder::surroundsFor($this->club()));
    }

    /**
     * It travels in the stadium json blob because it needs no column of its own, and
     * composeStadiumSvg() lifts it back out into the render options — `surrounds` is a
     * render OPTION in v3, not a StadiumConfig key.
     */
    public function testTheStadiumPayloadCarriesSurrounds(): void
    {
        $config = $this->stadiumConfig(['north_stand' => 3]);

        self::assertArrayHasKey('surrounds', $config);
        self::assertSame('parkland', $config['surrounds'], 'no league on the stub club');
    }

    private function league(int $tier): \App\Entity\League
    {
        return new \App\Entity\League('EN', $tier, 'Tier ' . $tier . ' League');
    }

    private function matchResult(Club $club, int $for, int $against, ?bool $isHome): MatchResult
    {
        $m = new MatchResult($club, $for, $against, 1, 1);
        $m->setIsHome($isHome);

        return $m;
    }

    public function testUnbuiltFacilitiesAreSwitchedOffNotJustLevelledToZero(): void
    {
        $config = $this->stadiumConfig(['club_shop' => 0, 'museum' => 0, 'car_park' => 0]);

        // Without these the compositor's defaults draw a full two-row car park
        // and a shop sized off a negative level.
        $this->assertFalse($config['shop']);
        $this->assertFalse($config['carpark']);
        $this->assertFalse($config['museum']);
    }

    public function testBuiltFacilitiesAreSwitchedOn(): void
    {
        $config = $this->stadiumConfig(['club_shop' => 3, 'museum' => 2, 'car_park' => 1]);

        $this->assertTrue($config['shop']);
        $this->assertTrue($config['carpark']);
        // museum defaults to FALSE in the compositor, so a built museum is the
        // case that silently never rendered before.
        $this->assertTrue($config['museum']);
        // The game's own levels, which is what the app draws.
        $this->assertSame(3, $config['shopLevel']);
        $this->assertSame(2, $config['museumLevel']);
        $this->assertSame(1, $config['carparkLevel']);
    }

    /**
     * The booleans carry "not built", because the levels cannot: they floor at 1
     * so the renderer never indexes a size table out of range.
     */
    public function testUnbuiltBuildingsStillSendARenderableLevel(): void
    {
        $config = $this->stadiumConfig(['club_shop' => 0, 'museum' => 0, 'car_park' => 0]);

        $this->assertSame(1, $config['shopLevel']);
        $this->assertSame(1, $config['museumLevel']);
        $this->assertSame(1, $config['carparkLevel']);
    }

    public function testSeatAndRoofComeFromTheClubsOwnHomeKit(): void
    {
        $config = $this->stadiumConfig([], ['primary' => '#880E4F', 'secondary' => '#1565C0']);

        $this->assertSame('#880E4F', $config['seat']);
        $this->assertSame('#1565C0', $config['roof']);
    }

    /**
     * homeKitConfig is client-supplied verbatim and never validated server-side,
     * and the compositor's shade() indexes a 7-char #rrggbb directly.
     */
    public function testNonHexKitColoursAreLeftToTheCompositorDefault(): void
    {
        $config = $this->stadiumConfig([], ['primary' => 'red', 'secondary' => '#abc']);

        $this->assertArrayNotHasKey('seat', $config);
        $this->assertArrayNotHasKey('roof', $config);
    }

    public function testKitlessClubFallsBackToTheCompositorDefault(): void
    {
        $config = $this->stadiumConfig([]);

        $this->assertArrayNotHasKey('seat', $config);
        $this->assertArrayNotHasKey('roof', $config);
    }

    public function testScoreboardIsOffRatherThanShowingTheDefaultFabricatedScore(): void
    {
        $config = $this->stadiumConfig([]);

        $this->assertFalse($config['scoreboard'], 'DEFAULT_STADIUM_CONFIG would otherwise show a hardcoded 2-1.');
        $this->assertArrayNotHasKey('home', $config);
        $this->assertArrayNotHasKey('away', $config);
    }

    public function testScoreboardUsesTheMostRecentHomeFixture(): void
    {
        $club = $this->club();
        $config = $this->stadiumConfig([], null, [
            $this->matchResult($club, 1, 4, false),  // newest, but away — not our scoreboard
            $this->matchResult($club, 3, 0, true),   // most recent home game
            $this->matchResult($club, 9, 9, true),
        ]);

        $this->assertTrue($config['scoreboard']);
        $this->assertSame(3, $config['home']);
        $this->assertSame(0, $config['away']);
    }

    public function testAwayOnlyHistoryLeavesTheScoreboardOff(): void
    {
        $club = $this->club();
        $config = $this->stadiumConfig([], null, [
            $this->matchResult($club, 2, 1, false),
            $this->matchResult($club, 0, 3, null),
        ]);

        $this->assertFalse($config['scoreboard']);
    }

    public function testUnbuiltStandsStillRenderAtTheMinimumLevel(): void
    {
        $config = $this->stadiumConfig(['north_stand' => 3, 'east_stand' => 0]);

        $this->assertSame(3, $config['north'], 'the level the app draws');
        $this->assertSame(1, $config['east'], 'An unbuilt stand floors at 1 rather than vanishing.');
        $this->assertTrue($config['northBuilt']);
        $this->assertFalse($config['eastBuilt'], 'so the page can still tell the two apart');
    }

    public function testStandsBoxesAndTheMediaCentreReachTheSprite(): void
    {
        $config = $this->stadiumConfig(['north_stand' => 17, 'north_boxes' => 1, 'south_stand' => 25, 'media_centre' => 4]);

        $this->assertSame(17, $config['north']);
        $this->assertTrue($config['northBoxes']);
        $this->assertFalse($config['southBoxes']);
        $this->assertSame(20, $config['south'], 'clamped to what the sprite can draw');
        $this->assertTrue($config['media']);
        $this->assertSame(4, $config['mediaLevel']);
    }
}

