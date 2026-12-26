<?php

declare(strict_types=1);

namespace App\Tests\Service\Facility;

use App\Entity\FacilityTemplate;
use App\Entity\GameConfig;
use App\Entity\Location\CountryProfile;
use App\Enum\EconomyLadderAnchoring;
use App\Repository\GameConfigRepository;
use App\Repository\Location\CountryProfileRepository;
use App\Repository\StarterConfigRepository;
use App\Service\Economy\EconomyScaleResolver;
use App\Service\Facility\FacilityUpkeepResolver;
use App\Tests\Support\ReferenceSquadDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FacilityUpkeepResolverTest extends TestCase
{
    /**
     * Mirrored in the app's foundClubProjectionParity.test.ts: the same facility must cost the
     * same on both sides, to the penny.
     */
    #[DataProvider('appFigures')]
    public function testMatchesTheApp(int $level, int $row, int $factorBp, int $pence): void
    {
        $resolver = $this->resolver(['XX' => $this->profile('XX', $factorBp)]);

        self::assertSame($pence, $resolver->weeklyUpkeepPence($this->stand(), $level, 'XX', $row));
    }

    /** @return iterable<array{int, int, int, int}> */
    public static function appFigures(): iterable
    {
        yield [1, 1, 10000, 45000];
        yield [10, 1, 10000, 1729951];
        yield [11, 1, 10000, 1868347];
        yield [20, 1, 10000, 3734834];
        yield [3, 8, 10000, 7087];
        yield [5, 4, 6000, 68343];
        yield [20, 8, 1000, 26143];
    }

    public function testAFoundedClubPaysItsCountrysLowestDivisionAtThatDivisionsLadderRow(): void
    {
        $japan = $this->profile('JP', 1000, tierCount: 4);
        $japan->setEconomyLadderAnchoring(EconomyLadderAnchoring::BOTTOM);
        $resolver = $this->resolver(['JP' => $japan]);

        // Tier 4, but row 8: 30,000 x 1.5 x 10% x 7%.
        self::assertSame(315, $resolver->foundingWeeklyUpkeepPence($this->stand(), 1, 'JP'));
    }

    public function testAnUnknownCountryIsPricedAtParity(): void
    {
        self::assertSame(3150, $this->resolver([])->foundingWeeklyUpkeepPence($this->stand(), 1, ''));
    }

    public function testAnUnbuiltOrFreeFacilityCostsNothing(): void
    {
        $resolver = $this->resolver([]);

        self::assertSame(0, $resolver->weeklyUpkeepPence($this->stand(), 0, '', 1));
        self::assertSame(0, $resolver->weeklyUpkeepPence($this->stand(0), 5, '', 1));
    }

    public function testTheDialsMoveThePriceAndAMalformedRateListKeepsTheDefault(): void
    {
        $config = (new GameConfig())->setClientTuning([
            'facilityUpkeepRowPercents'            => [50, 50, 50, 50, 50, 50, 50, 50],
            'facilityUpkeepHighLevelGrowthPercent' => 0,
        ]);
        self::assertSame(864975, $this->resolver([], $config)->weeklyUpkeepPence($this->stand(), 15, '', 8));

        $config = (new GameConfig())->setClientTuning(['facilityUpkeepRowPercents' => [100, 50]]);
        self::assertSame(3150, $this->resolver([], $config)->weeklyUpkeepPence($this->stand(), 1, '', 8));
    }

    private function stand(int $base = 30000): FacilityTemplate
    {
        $template = new FacilityTemplate();
        $template->setWeeklyUpkeepBase($base);

        return $template;
    }

    /** @param array<string, CountryProfile> $profiles */
    private function resolver(array $profiles, ?GameConfig $config = null): FacilityUpkeepResolver
    {
        $countries = $this->createStub(CountryProfileRepository::class);
        $countries->method('findByCode')->willReturnCallback(static fn (string $code) => $profiles[$code] ?? null);
        $countries->method('findEconomyBaseline')->willReturn($this->profile('EN', 10000));

        $configs = $this->createStub(GameConfigRepository::class);
        $configs->method('getConfig')->willReturn($config ?? new GameConfig());

        return new FacilityUpkeepResolver($configs, new EconomyScaleResolver(
            $configs,
            $this->createStub(StarterConfigRepository::class),
            $countries,
            ReferenceSquadDoubles::poolConfigRepository(),
            ReferenceSquadDoubles::playerGeneration(),
        ));
    }

    private function profile(string $code, int $factorBp, int $tierCount = 8): CountryProfile
    {
        $profile = new CountryProfile($code, $code);
        $profile->setEconomyFactorBp($factorBp);
        $profile->setLeagueTierCount($tierCount);

        return $profile;
    }
}
