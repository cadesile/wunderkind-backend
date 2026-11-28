<?php

namespace App\Tests\Service;

use App\Entity\FacilityTemplate;
use App\Entity\NpcClub;
use App\Repository\FacilityTemplateRepository;
use App\Repository\Location\LocationRepository;
use App\Repository\NpcClubRepository;
use App\Service\LeagueService;
use App\Service\Location\LocationCatalogueService;
use App\Service\Location\NpcClubPlotSeatingService;
use App\Service\NpcClubGenerationService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use App\Tests\Support\ReferenceSquadDoubles;

class NpcClubGenerationServiceTest extends TestCase
{
    private function makeService(
        array $slugs = ['training_pitch', 'north_stand', 'physio_clinic'],
        ?\App\Repository\Location\CountryProfileRepository $profiles = null,
        array $existingClubs = [],
    ): NpcClubGenerationService {
        $em       = $this->createStub(EntityManagerInterface::class);
        $repo     = $this->createStub(FacilityTemplateRepository::class);
        $clubRepo = $this->createStub(NpcClubRepository::class);
        $clubRepo->method('findBy')->willReturn($existingClubs);

        $templates = array_map(function (string $slug) {
            $t = $this->createStub(FacilityTemplate::class);
            $t->method('getSlug')->willReturn($slug);
            return $t;
        }, $slugs);

        $repo->method('findBy')->willReturn($templates);

        $gameConfigRepo = $this->createStub(\App\Repository\GameConfigRepository::class);
        $gameConfigRepo->method('getConfig')->willReturn(new \App\Entity\GameConfig());

        return new NpcClubGenerationService(
            $em,
            $repo,
            $clubRepo,
            $this->createStub(LeagueService::class),
            $gameConfigRepo,
            $this->makeCatalogue(),
            // A REAL resolver over stubbed repositories, because it is final — the same way the
            // two services below are built. It replaced a direct CountryProfileRepository here
            // when the leagueTierCount lookup moved into it. Still no profile row: findByCode()
            // on a stub returns null, so tierCountFor() falls back to 8, the depth this test's
            // expectations were written against.
            new \App\Service\Economy\EconomyScaleResolver(
                $gameConfigRepo,
                $this->createStub(\App\Repository\StarterConfigRepository::class),
                $profiles ?? $this->createStub(\App\Repository\Location\CountryProfileRepository::class),
                ReferenceSquadDoubles::poolConfigRepository(),
                ReferenceSquadDoubles::playerGeneration(),
            ),
            // A REAL service over a stubbed Connection, because it is final and cannot be
            // doubled — the same way LocationCatalogueService is built below. Seating is a
            // post-flush SQL pass over rows that exist, so against a stub it does nothing,
            // which is exactly right for a test with no database.
            new NpcClubPlotSeatingService($this->createStub(Connection::class)),
            // A REAL provider over a stubbed repository, for the same reason the two services
            // above are built that way: it is final. findByCode() on a stub returns null, so
            // every lookup falls through to CountryContentRegistry's consts — which is what
            // these expectations were written against, and what proves the move changed
            // nothing for an authored country.
            new \App\Service\CountryContent\CountryNamingContentProvider(
                $this->createStub(\App\Repository\Location\CountryProfileRepository::class),
            ),
            new \Psr\Log\NullLogger(),
        );
    }

    /**
     * A real LocationCatalogueService over a stubbed repository.
     *
     * Place data moved out of CountryContentRegistry and into the `location` table, so this
     * class no longer carries it. The catalogue is constructed for real (it is final, and its
     * memo is worth exercising) with the repository stubbed, which keeps this file a pure unit
     * test of club GENERATION rather than of where the towns come from.
     *
     * The fixture is generic but deliberately the RIGHT SIZE: 40 towns with a descending
     * population spread, matching what the real seed gives most countries. That matters — an
     * earlier six-town fixture broke the tier-1 big-city skew test, because with only two BIG
     * towns the generator exhausts them against name uniqueness and the weighting cannot show.
     * A fixture has to be representative of the shape the code expects, not merely non-empty.
     *
     * Asserting that a specific country really does have Madrid and Barcelona is a claim about
     * the seeded database, and lives in LocationCatalogueServiceTest where it can be checked
     * against real rows instead of against this stub.
     */
    private function makeCatalogue(): LocationCatalogueService
    {
        $locationRepo = $this->createStub(LocationRepository::class);

        $locationRepo->method('findForGeneration')->willReturnCallback(
            static function (string $countryCode): array {
                if ($countryCode === 'XX') {
                    return [];
                }

                $regions = ['North', 'South', 'East', 'West', 'Central'];
                $places  = [];

                for ($i = 0; $i < 40; $i++) {
                    $places[] = [
                        'name'            => 'Town' . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                        // Descending, spanning a capital city down to a market town.
                        'population_size' => (int) round(2_000_000 * (0.9 ** $i)),
                        'region'          => $regions[$i % 5],
                        'is_capital'      => $i === 0,
                        'city_size'       => 'SMALL',
                    ];
                }

                return $places;
            },
        );

        return new LocationCatalogueService($locationRepo);
    }

    public function testGeneratesCorrectCount(): void
    {
        $service = $this->makeService();
        $clubs   = $service->generateClubs(5, 3, 'ES');
        $this->assertCount(5, $clubs);
        foreach ($clubs as $club) {
            $this->assertInstanceOf(NpcClub::class, $club);
        }
    }

    public function testClubHasCorrectCountryAndTier(): void
    {
        $service = $this->makeService();
        $clubs   = $service->generateClubs(1, 4, 'DE');
        $this->assertSame('DE', $clubs[0]->getCountry());
        $this->assertSame(4, $clubs[0]->getTier());
    }

    public function testTier1ReputationIsHigh(): void
    {
        $service = $this->makeService();
        $clubs   = $service->generateClubs(10, 1, 'ES');
        foreach ($clubs as $club) {
            $this->assertGreaterThanOrEqual(70, $club->getReputation());
            $this->assertLessThanOrEqual(90, $club->getReputation());
        }
    }

    public function testTier8ReputationIsLow(): void
    {
        $service = $this->makeService();
        $clubs   = $service->generateClubs(10, 8, 'ES');
        foreach ($clubs as $club) {
            $this->assertGreaterThanOrEqual(5, $club->getReputation());
            $this->assertLessThanOrEqual(20, $club->getReputation());
        }
    }

    public function testFacilitiesAreAssigned(): void
    {
        $service = $this->makeService(['training_pitch', 'north_stand', 'physio_clinic']);
        $clubs   = $service->generateClubs(1, 1, 'ES');
        $facs    = $clubs[0]->getFacilities();
        $this->assertArrayHasKey('training_pitch', $facs);
        $this->assertArrayHasKey('north_stand', $facs);
        $this->assertArrayHasKey('physio_clinic', $facs);
    }

    /**
     * Facilities are money (flat maintenance by level), so their band follows the country's
     * economy ladder row. A bottom-anchored 6-tier country's tier 6 reads row 8, and must
     * start with the tier 7–8 band (training 1–2, stands 0–1), not the tier 5–6 one.
     */
    public function testFacilityBandFollowsTheEconomyLadderRow(): void
    {
        $profile = new \App\Entity\Location\CountryProfile('IT', 'Italy');
        $profile->setLeagueTierCount(6);
        $profile->setEconomyLadderAnchoring(\App\Enum\EconomyLadderAnchoring::BOTTOM);
        $repo = $this->createStub(\App\Repository\Location\CountryProfileRepository::class);
        $repo->method('findByCode')->willReturnCallback(
            static fn (string $code) => strtoupper($code) === 'IT' ? $profile : null,
        );

        $service = $this->makeService(['training_pitch', 'north_stand'], $repo);
        foreach ($service->generateClubs(10, 6, 'IT') as $club) {
            $facs = $club->getFacilities();
            $this->assertLessThanOrEqual(2, $facs['training_pitch']);
            $this->assertLessThanOrEqual(1, $facs['north_stand']);
        }

        // Tier 1 reads row 3: the tier 3–4 band (training 5–6), not tiers 1–2 (7–9).
        foreach ($service->generateClubs(10, 1, 'IT') as $club) {
            $training = $club->getFacilities()['training_pitch'];
            $this->assertGreaterThanOrEqual(5, $training);
            $this->assertLessThanOrEqual(6, $training);
        }
    }

    /**
     * Rebuild from the current economy: an existing Italy club generated under TOP anchoring
     * (tier 6 band) is moved to the row 8 band once Italy is bottom-anchored, and keeps its name.
     */
    public function testRebuildFromEconomyMovesFacilitiesAndKeepsTheClub(): void
    {
        $profile = new \App\Entity\Location\CountryProfile('IT', 'Italy');
        $profile->setLeagueTierCount(6);
        $repo = $this->createStub(\App\Repository\Location\CountryProfileRepository::class);
        $repo->method('findByCode')->willReturnCallback(
            static fn (string $code) => strtoupper($code) === 'IT' ? $profile : null,
        );

        $clubs = $this->makeService(['training_pitch', 'north_stand'], $repo)->generateClubs(5, 6, 'IT');
        foreach ($clubs as $club) {
            $club->setFacilities(['training_pitch' => 4, 'north_stand' => 3]);
        }
        $names = array_map(static fn (NpcClub $c) => $c->getName(), $clubs);

        $profile->setEconomyLadderAnchoring(\App\Enum\EconomyLadderAnchoring::BOTTOM);
        $service = $this->makeService(['training_pitch', 'north_stand'], $repo, $clubs);

        $dry = $service->rebuildFromEconomy('IT', dryRun: true);
        $this->assertSame(5, $dry[6]['clubs']);
        $this->assertSame(8, $dry[6]['ladderRow']);
        $this->assertSame(3, $dry[6]['band']);
        $this->assertSame(4, $clubs[0]->getFacilities()['training_pitch'], 'a dry run changes nothing');

        $service->rebuildFromEconomy('IT');
        foreach ($clubs as $i => $club) {
            $this->assertLessThanOrEqual(2, $club->getFacilities()['training_pitch']);
            $this->assertLessThanOrEqual(1, $club->getFacilities()['north_stand']);
            $this->assertSame($names[$i], $club->getName());
        }
    }

    /** An old club in blue/yellow with a red/green badge: the rebuild re-colours the home kit to the badge. */
    public function testRebuildRecoloursAHomeKitToItsBadge(): void
    {
        $club     = $this->makeService()->generateClubs(1, 3, 'ES')[0];
        $identity = $club->getIdentity();
        $identity['home']['primary']   = 'BLUE';
        $identity['home']['secondary'] = 'YELLOW';
        $identity['badgeFill']         = 'RED';
        $identity['badgeTrim']         = 'GREEN';
        $club->setIdentity($identity);
        $away = $identity['away'];

        $service = $this->makeService(existingClubs: [$club]);
        $this->assertSame(1, $service->rebuildFromEconomy('ES', dryRun: true)[3]['kitsFixed']);
        $this->assertSame('BLUE', $club->getIdentity()['home']['primary'], 'a dry run changes nothing');

        $service->rebuildFromEconomy('ES');
        $this->assertSame('RED', $club->getIdentity()['home']['primary']);
        $this->assertSame('GREEN', $club->getIdentity()['home']['secondary']);
        $this->assertSame('RED', $club->getPrimaryColor());
        $this->assertSame('RED', $club->getIdentity()['badgeFill'], 'the badge never changes');
        $this->assertSame($away, $club->getIdentity()['away']);

        $this->assertSame(0, $service->rebuildFromEconomy('ES', dryRun: true)[3]['kitsFixed'], 'matching kits are left alone');
    }

    public function testNameIsNonEmpty(): void
    {
        $service = $this->makeService();
        $clubs   = $service->generateClubs(3, 2, 'ES');
        foreach ($clubs as $club) {
            $this->assertNotEmpty($club->getName());
        }
    }

    // ── Kit + badge identity ─────────────────────────────────────────────────

    public function testIdentityHasTheFullNestedKitConfigShape(): void
    {
        $service  = $this->makeService();
        $identity = $service->generateClubs(1, 3, 'ES')[0]->getIdentity();

        $this->assertSame(
            ['home', 'away', 'badgeShape', 'badgePattern', 'badgeCentre', 'initials', 'badgeFill', 'badgeTrim', 'badgeSymbol'],
            array_keys($identity),
        );
        foreach (['home', 'away'] as $variant) {
            $this->assertSame(['kit', 'primary', 'secondary', 'shorts', 'socks'], array_keys($identity[$variant]));
        }
    }

    public function testIdentityRulesHoldAcrossManyClubs(): void
    {
        $service = $this->makeService();
        $clubs   = $service->generateClubs(100, 3, 'ES');

        foreach ($clubs as $club) {
            $identity = $club->getIdentity();
            foreach (['home', 'away'] as $variant) {
                $this->assertNotSame($identity[$variant]['primary'], $identity[$variant]['secondary']);
            }
            $this->assertNotSame('none', $identity['badgeCentre'], 'the generator should never roll a blank badge centre');
            $this->assertNotSame('initials', $identity['badgeCentre'], 'the generator should never roll an initials-only badge centre');
            $this->assertNotSame($identity['badgeFill'], $identity['badgeTrim']);
            $this->assertNotSame($identity['badgeFill'], $identity['badgeSymbol']);
            // The home kit wears the badge (Courtney, 2026-11-28).
            $this->assertSame($identity['badgeFill'], $identity['home']['primary']);
            $this->assertSame($identity['badgeTrim'], $identity['home']['secondary']);
            $this->assertNotSame('', trim($identity['initials']));
            $this->assertLessThanOrEqual(3, strlen($identity['initials']));
        }
    }

    public function testHomeAndAwayKitColorsMeetMinimumContrast(): void
    {
        $service = $this->makeService();
        $clubs   = $service->generateClubs(50, 3, 'ES');

        foreach ($clubs as $club) {
            $identity = $club->getIdentity();
            foreach (['home', 'away'] as $variant) {
                $primary   = $identity[$variant]['primary'];
                $secondary = $identity[$variant]['secondary'];
                $ratio     = $this->contrastRatio($primary, $secondary);
                $this->assertGreaterThanOrEqual(
                    3.0,
                    $ratio,
                    "$variant kit primary/secondary ($primary/$secondary) should meet WCAG contrast >= 3.0, got $ratio",
                );
            }
        }
    }

    /** Independent reimplementation of the service's WCAG contrast math, so this test doesn't reach into private internals. */
    private function contrastRatio(string $hexA, string $hexB): float
    {
        $la = $this->relativeLuminance($hexA);
        $lb = $this->relativeLuminance($hexB);
        [$lighter, $darker] = $la > $lb ? [$la, $lb] : [$lb, $la];
        return ($lighter + 0.05) / ($darker + 0.05);
    }

    private function relativeLuminance(string $hex): float
    {
        $hex = ltrim($hex, '#');
        $r   = hexdec(substr($hex, 0, 2)) / 255;
        $g   = hexdec(substr($hex, 2, 2)) / 255;
        $b   = hexdec(substr($hex, 4, 2)) / 255;

        $linearise = static fn (float $c): float =>
            $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;

        return 0.2126 * $linearise($r) + 0.7152 * $linearise($g) + 0.0722 * $linearise($b);
    }

    public function testHomeKitColorsBecomeTheClubsCanonicalColors(): void
    {
        $service = $this->makeService();
        $club    = $service->generateClubs(1, 3, 'ES')[0];

        $this->assertSame($club->getIdentity()['home']['primary'], $club->getPrimaryColor());
        $this->assertSame($club->getIdentity()['home']['secondary'], $club->getSecondaryColor());
    }

    /**
     * Place names come back from the catalogue, in order.
     *
     * This used to assert that Spain contains Madrid and Barcelona. That is now a statement
     * about the seeded `location` table rather than about this class, and asserting it here
     * against a stub would only prove the stub — so the real version lives in
     * LocationCatalogueServiceTest, against real rows.
     */
    public function testGetPlaceNamesReturnsTheCataloguesTowns(): void
    {
        $service = $this->makeService();
        $places  = $service->getPlaceNames('ES');

        $this->assertNotEmpty($places);
        $this->assertContains('Town00', $places);
        $this->assertCount(40, $places);
    }

    public function testGetPlaceNamesReturnsEmptyArrayForUnknownCountry(): void
    {
        $service = $this->makeService();
        $this->assertSame([], $service->getPlaceNames('XX'));
    }

    public function testGetSuffixesReturnsKnownCountryData(): void
    {
        $service  = $this->makeService();
        $suffixes = $service->getSuffixes('EN');

        $this->assertNotEmpty($suffixes);
        $this->assertContains('FC', $suffixes);
        $this->assertContains('United', $suffixes);
    }

    public function testGetSuffixesReturnsEmptyArrayForUnknownCountry(): void
    {
        $service = $this->makeService();
        $this->assertSame([], $service->getSuffixes('XX'));
    }

    /**
     * Suffixes still come from CountryContentRegistry, and still cover the nine.
     *
     * The place-name half of this assertion moved to LocationCatalogueServiceTest, which checks
     * it against the seeded database. Suffixes did NOT move — they are per-country club-naming
     * flavour with no geography in them — so they are still asserted here.
     */
    public function testSuffixesCoverAllNineGenerationCapableCountries(): void
    {
        $service = $this->makeService();

        foreach (['ES', 'EN', 'DE', 'IT', 'FR', 'BR', 'AR', 'NL', 'PT'] as $country) {
            $this->assertNotEmpty($service->getSuffixes($country), "Expected suffixes for {$country}");
        }
    }

    public function testGetPlaceDataReturnsStructuredRows(): void
    {
        $service = $this->makeService();
        $places  = $service->getPlaceData('EN');

        $this->assertNotEmpty($places);
        $first = $places[0];
        $this->assertArrayHasKey('name', $first);
        $this->assertArrayHasKey('population_size', $first);
        $this->assertArrayHasKey('region', $first);
    }

    public function testGetPlaceDataMarksExactlyOneCapitalPerCountry(): void
    {
        $service = $this->makeService();
        foreach (['ES', 'EN', 'DE', 'IT', 'FR', 'BR', 'AR', 'NL', 'PT'] as $country) {
            $capitals = array_filter($service->getPlaceData($country), fn(array $p) => $p['is_capital'] ?? false);
            $this->assertCount(1, $capitals, "Expected exactly one capital for {$country}");
        }
    }

    public function testClassifyPlacesForcesCapitalToBig(): void
    {
        $service = $this->makeService();
        $classified = $service->classifyPlaces([
            ['name' => 'Capital', 'population_size' => 1000, 'region' => 'R', 'is_capital' => true],
            ['name' => 'Big', 'population_size' => 900000, 'region' => 'R'],
            ['name' => 'Mid', 'population_size' => 50000, 'region' => 'R'],
            ['name' => 'Small', 'population_size' => 1000, 'region' => 'R'],
        ]);

        $bySize = [];
        foreach ($classified as $p) {
            $bySize[$p['name']] = $p['city_size'];
        }

        $this->assertSame(\App\Enum\CitySize::BIG, $bySize['Capital']);
    }

    public function testClassifyPlacesBucketsByPopulationPercentile(): void
    {
        $service = $this->makeService();
        // 10 places, population 100..1000 descending — top 20% (2) BIG, bottom 50% (5) SMALL, rest MEDIUM.
        $places = [];
        for ($i = 10; $i >= 1; $i--) {
            $places[] = ['name' => "City{$i}", 'population_size' => $i * 100, 'region' => 'R'];
        }

        $classified = $service->classifyPlaces($places);
        $bySize = [];
        foreach ($classified as $p) {
            $bySize[$p['name']] = $p['city_size'];
        }

        $this->assertSame(\App\Enum\CitySize::BIG, $bySize['City10']);
        $this->assertSame(\App\Enum\CitySize::BIG, $bySize['City9']);
        $this->assertSame(\App\Enum\CitySize::SMALL, $bySize['City1']);
        $this->assertSame(\App\Enum\CitySize::SMALL, $bySize['City5']);
        $this->assertSame(\App\Enum\CitySize::MEDIUM, $bySize['City6']);
    }

    public function testGetRemainingPlaceNamesExcludesCuratedNames(): void
    {
        $service   = $this->makeService();
        $curated   = $service->getPlaceNames('EN');
        $remaining = $service->getRemainingPlaceNames('EN');

        $this->assertNotEmpty($remaining);
        foreach ($curated as $name) {
            $this->assertNotContains($name, $remaining, "Curated name '{$name}' should not also appear in remaining");
        }
    }

    public function testGetRemainingPlaceNamesContainsNonCuratedOriginalCities(): void
    {
        $service   = $this->makeService();
        $remaining = $service->getRemainingPlaceNames('EN');

        // 'Prestwich' was in the original EN list but is not one of the ~40 curated entries.
        $this->assertContains('Prestwich', $remaining);
    }

    public function testGetRemainingPlaceNamesIsFilteredPerCountry(): void
    {
        $service = $this->makeService();

        $en = $service->getRemainingPlaceNames('EN');
        $es = $service->getRemainingPlaceNames('ES');

        $this->assertNotContains('Sevilla', $en);
        $this->assertNotContains('Manchester', $es);
    }

    public function testGetRemainingPlaceNamesReturnsEmptyArrayForUnknownCountry(): void
    {
        $service = $this->makeService();
        $this->assertSame([], $service->getRemainingPlaceNames('XX'));
    }

    public function testGetSuffixesStillReturnsBothPrestigeAndGenericWords(): void
    {
        $service  = $this->makeService();
        $suffixes = $service->getSuffixes('EN');

        // Prestige word
        $this->assertContains('United', $suffixes);
        // Generic word
        $this->assertContains('FC', $suffixes);
    }

    public function testPickSuffixForCitySizeBigAlwaysUsesPrestigePool(): void
    {
        $service  = $this->makeService();
        $prestige = ['United', 'City'];
        $generic  = ['Town', 'Rovers'];

        for ($i = 0; $i < 20; $i++) {
            $picked = $service->pickSuffixForCitySize(\App\Enum\CitySize::BIG, $prestige, $generic);
            $this->assertContains($picked, $prestige);
        }
    }

    public function testPickSuffixForCitySizeSmallAlwaysUsesGenericPool(): void
    {
        $service  = $this->makeService();
        $prestige = ['United', 'City'];
        $generic  = ['Town', 'Rovers'];

        for ($i = 0; $i < 20; $i++) {
            $picked = $service->pickSuffixForCitySize(\App\Enum\CitySize::SMALL, $prestige, $generic);
            $this->assertContains($picked, $generic);
        }
    }

    public function testPickSuffixForCitySizeMediumUsesEitherPool(): void
    {
        $service  = $this->makeService();
        $prestige = ['United'];
        $generic  = ['Town'];
        $seenPrestige = false;
        $seenGeneric  = false;

        for ($i = 0; $i < 40; $i++) {
            $picked = $service->pickSuffixForCitySize(\App\Enum\CitySize::MEDIUM, $prestige, $generic);
            if ($picked === 'United') $seenPrestige = true;
            if ($picked === 'Town') $seenGeneric = true;
        }

        $this->assertTrue($seenPrestige, 'Expected at least one prestige pick across 40 MEDIUM rolls');
        $this->assertTrue($seenGeneric, 'Expected at least one generic pick across 40 MEDIUM rolls');
    }

    public function testPickWeightedPlaceAlwaysReturnsAPlace(): void
    {
        $service = $this->makeService();
        $classified = $service->classifyPlaces([
            ['name' => 'Big', 'population_size' => 900000, 'region' => 'R'],
            ['name' => 'Small', 'population_size' => 1000, 'region' => 'R'],
        ]);

        $picked = $service->pickWeightedPlace($classified, ['big' => 70, 'medium' => 25, 'small' => 5]);
        $this->assertContains($picked['name'], ['Big', 'Small']);
    }

    public function testPickWeightedPlaceFavorsBigBucketWhenWeighted(): void
    {
        $service = $this->makeService();
        $classified = $service->classifyPlaces([
            ['name' => 'Big', 'population_size' => 900000, 'region' => 'R'],
            ['name' => 'Small', 'population_size' => 1000, 'region' => 'R'],
        ]);

        $bigCount = 0;
        for ($i = 0; $i < 200; $i++) {
            $picked = $service->pickWeightedPlace($classified, ['big' => 95, 'medium' => 4, 'small' => 1]);
            if ($picked['name'] === 'Big') $bigCount++;
        }

        $this->assertGreaterThan(150, $bigCount, 'Expected the heavily-weighted BIG bucket to dominate picks');
    }

    public function testGenerateClubsAtTier1SkewsTowardBigCities(): void
    {
        $service = $this->makeService();
        $clubs   = $service->generateClubs(80, 1, 'ES');

        $bigCount = 0;
        foreach ($clubs as $club) {
            if ($club->getCitySize() === \App\Enum\CitySize::BIG) $bigCount++;
        }

        // Default tier-1 weight is 70% BIG — with 80 clubs, expect a clear majority to be BIG.
        $this->assertGreaterThan(40, $bigCount);
    }

    public function testGenerateClubsAtTier8SkewsTowardSmallCities(): void
    {
        $service = $this->makeService();
        $clubs   = $service->generateClubs(80, 8, 'ES');

        $smallCount = 0;
        foreach ($clubs as $club) {
            if ($club->getCitySize() === \App\Enum\CitySize::SMALL) $smallCount++;
        }

        // Default tier-8 weight is 70% SMALL — with 80 clubs, expect a clear majority to be SMALL.
        $this->assertGreaterThan(40, $smallCount);
    }

    public function testSkewRangeBigNarrowsToUpperTwoThirds(): void
    {
        $service = $this->makeService();
        [$min, $max] = $service->skewRange(0, 90, \App\Enum\CitySize::BIG);

        $this->assertSame(30, $min);
        $this->assertSame(90, $max);
    }

    public function testSkewRangeSmallNarrowsToLowerTwoThirds(): void
    {
        $service = $this->makeService();
        [$min, $max] = $service->skewRange(0, 90, \App\Enum\CitySize::SMALL);

        $this->assertSame(0, $min);
        $this->assertSame(59, $max);
    }

    public function testSkewRangeMediumIsUnchanged(): void
    {
        $service = $this->makeService();
        [$min, $max] = $service->skewRange(10, 90, \App\Enum\CitySize::MEDIUM);

        $this->assertSame(10, $min);
        $this->assertSame(90, $max);
    }

    public function testBigCityClubsTrendTowardTopOfTierReputationRange(): void
    {
        $service = $this->makeService();
        // Force every place BIG by giving classifyPlaces a single-place list won't work since
        // generateClubs re-classifies internally; instead assert the aggregate average is higher
        // than the plain midpoint, using tier 3 (a mid-range tier with room to move).
        $clubs = $service->generateClubs(60, 3, 'ES');

        $bigReps   = [];
        $smallReps = [];
        foreach ($clubs as $club) {
            if ($club->getCitySize() === \App\Enum\CitySize::BIG) $bigReps[] = $club->getReputation();
            if ($club->getCitySize() === \App\Enum\CitySize::SMALL) $smallReps[] = $club->getReputation();
        }

        if (count($bigReps) > 0 && count($smallReps) > 0) {
            $avgBig   = array_sum($bigReps) / count($bigReps);
            $avgSmall = array_sum($smallReps) / count($smallReps);
            $this->assertGreaterThan($avgSmall, $avgBig);
        } else {
            $this->markTestSkipped('No BIG/SMALL clubs generated in this run to compare.');
        }
    }
}
