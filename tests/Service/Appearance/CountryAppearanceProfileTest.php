<?php

declare(strict_types=1);

namespace App\Tests\Service\Appearance;

use App\Enum\Appearance\AppearanceRole;
use App\Enum\Appearance\HairColor;
use App\Enum\Appearance\WorldRegion;
use App\Enum\Country;
use App\Service\Appearance\AppearanceGeneratorService;
use App\Service\Appearance\AppearanceProfile;
use App\Service\Appearance\AppearanceProfileProvider;
use PHPUnit\Framework\TestCase;

/** Per-country Appearance profile: hair, facial hair, tattoos (Courtney, 2026-12-04). */
final class CountryAppearanceProfileTest extends TestCase
{
    public function testEveryRegionPresetIsUsable(): void
    {
        foreach (WorldRegion::cases() as $region) {
            $p = $region->appearancePreset();
            $this->assertCount(5, $p['hairColor'], $region->name);
            $this->assertCount(4, $p['hairTexture'], $region->name);
            $this->assertGreaterThan(0, array_sum($p['hairColor']), $region->name);
            $this->assertGreaterThan(0, array_sum($p['hairTexture']), $region->name);
            foreach (['facialHairPct', 'beardPct', 'tattooPct'] as $k) {
                $this->assertGreaterThanOrEqual(0, $p[$k]);
                $this->assertLessThanOrEqual(100, $p[$k]);
            }
            // The normaliser accepts its own presets unchanged.
            $this->assertSame($p, AppearanceProfile::normalise($p), $region->name);
        }
    }

    public function testChinesePeopleAreNeverBlondOrRedAndRarelyInked(): void
    {
        $svc  = new AppearanceGeneratorService();
        $ink  = 0;
        foreach (range(0, 299) as $i) {
            $a = $svc->generate("cn-$i", AppearanceRole::COACH, 35, 'Chinese');
            $this->assertNotContains($a['hairColor'], [HairColor::BLONDE->value, HairColor::GINGER->value]);
            $ink += $a['tattoos'] === [] ? 0 : 1;
        }
        $this->assertLessThan(60, $ink, 'East Asia preset is 10% tattooed');
    }

    public function testAnAdminFieldWinsAndTheRestFollowThePreset(): void
    {
        $provider = new class () extends AppearanceProfileProvider {
            public function overrides(): array { return ['CN' => ['hairColor' => [0, 0, 0, 0, 100]]]; }
        };
        $profile = $provider->forCountry(Country::CN);
        $this->assertSame([0, 0, 0, 0, 100], $profile->hairColor);
        $this->assertSame(WorldRegion::EAST_ASIA->appearancePreset()['tattooPct'], $profile->tattooPct);

        $svc = new AppearanceGeneratorService(null, $provider);
        foreach (range(0, 49) as $i) {
            // Under 30 nobody is grey, so the override alone decides: all blond (light skin, no nudge).
            $a = $svc->generate("cn-blond-$i", AppearanceRole::PLAYER, 22, 'Chinese');
            $this->assertSame(HairColor::BLONDE->value, $a['hairColor']);
        }
    }

    public function testNobodyUnderThirtyIsGreyAndMostOverSixtyAre(): void
    {
        $svc  = new AppearanceGeneratorService();
        $grey = 0;
        foreach (range(0, 199) as $i) {
            $this->assertNotSame(HairColor::GREY->value, $svc->generate("y-$i", AppearanceRole::PLAYER, 24, 'English')['hairColor']);
            $grey += $svc->generate("o-$i", AppearanceRole::COACH, 62, 'English')['hairColor'] === HairColor::GREY->value ? 1 : 0;
        }
        $this->assertGreaterThan(110, $grey);
    }

    public function testZeroTattoosMeansNoInkAndZeroFacialHairMeansCleanShaven(): void
    {
        $provider = new class () extends AppearanceProfileProvider {
            public function overrides(): array { return ['EN' => ['tattooPct' => 0, 'facialHairPct' => 0]]; }
        };
        $svc = new AppearanceGeneratorService(null, $provider);
        foreach (range(0, 99) as $i) {
            $a = $svc->generate("en-$i", AppearanceRole::COACH, 40, 'English');
            $this->assertSame([], $a['tattoos']);
            $this->assertSame('none', $a['facial']);
        }
    }

    public function testCoilyHairStylesFollowTexture(): void
    {
        $svc = new AppearanceGeneratorService();
        $coily = ['afro', 'cornrows', 'locs', 'flattop'];
        $ng = $jp = 0;
        foreach (range(0, 499) as $i) {
            $ng += \in_array($svc->generate("ng-$i", AppearanceRole::PLAYER, 20, 'Nigerian')['hair'], $coily, true) ? 1 : 0;
            $jp += \in_array($svc->generate("jp-$i", AppearanceRole::PLAYER, 20, 'Japanese')['hair'], $coily, true) ? 1 : 0;
        }
        $this->assertGreaterThan($jp * 3, $ng);
    }

    public function testStorageKeepsOnlyFieldsThatDifferFromThePreset(): void
    {
        $preset = AppearanceProfileProvider::presetFor(Country::CN);
        $this->assertNull(AppearanceProfileProvider::forStorage($preset, Country::CN));
        $this->assertSame(['tattooPct' => 3], AppearanceProfileProvider::forStorage(['tattooPct' => '3'] + $preset, Country::CN));
    }

    public function testNormaliseRefusesBadValues(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AppearanceProfile::normalise(['tattooPct' => 140]);
    }

    public function testTheDefaultTattooRateMatchesTheOldFifteenPercentPerSite(): void
    {
        $p = AppearanceProfile::resolve(null, AppearanceProfile::DEFAULT);
        $this->assertEqualsWithDelta(0.15, $p->tattooSiteChance(), 0.005);
    }
}
