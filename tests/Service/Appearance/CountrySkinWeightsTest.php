<?php

declare(strict_types=1);

namespace App\Tests\Service\Appearance;

use App\Entity\Location\CountryProfile;
use App\Enum\Appearance\AppearanceRole;
use App\Enum\Appearance\SkinId;
use App\Enum\Country;
use App\Service\Appearance\AppearanceGeneratorService;
use App\Service\Appearance\SkinWeightProvider;
use PHPUnit\Framework\TestCase;

/** Per-country skin-tone mix (Courtney, 2026-12-01). */
final class CountrySkinWeightsTest extends TestCase
{
    public function testAnAdminMixWinsOverTheRegionTable(): void
    {
        // Everyone Italian is drawn from s6 only.
        $provider = new class () extends SkinWeightProvider {
            public function overrides(): array { return ['IT' => [0, 0, 0, 0, 0, 100]]; }
        };
        $svc = new AppearanceGeneratorService($provider);

        for ($i = 0; $i < 50; $i++) {
            $this->assertSame(SkinId::S6->value, $svc->generate("it-$i", AppearanceRole::PLAYER, 22, Country::IT->nationality())['skin']);
        }
    }

    public function testWithoutAMixGenerationIsUnchanged(): void
    {
        $plain    = new AppearanceGeneratorService();
        $provided = new AppearanceGeneratorService(new SkinWeightProvider());

        foreach (['EN', 'IT', 'NG', 'JP'] as $code) {
            $nat = Country::from($code)->nationality();
            for ($i = 0; $i < 20; $i++) {
                $this->assertSame(
                    $plain->generate("p-$code-$i", AppearanceRole::PLAYER, 25, $nat),
                    $provided->generate("p-$code-$i", AppearanceRole::PLAYER, 25, $nat),
                );
            }
        }
    }

    public function testNormaliseAcceptsSixWeightsAndBlank(): void
    {
        $this->assertSame([40, 25, 10, 6, 11, 8], CountryProfile::normaliseSkinWeights(['40', 25, 10.2, '6', 11, 8]));
        $this->assertNull(CountryProfile::normaliseSkinWeights(['', '', '', '', '', '']));
        $this->assertNull(CountryProfile::normaliseSkinWeights(null));
    }

    public function testABlankBesideFilledFieldsIsZero(): void
    {
        $this->assertSame([40, 0, 10, 0, 2, 8], CountryProfile::normaliseSkinWeights(['40', '', '10', '0', '2', '8']));
    }

    public function testSavingTheDefaultUnchangedStoresNothing(): void
    {
        $default = SkinWeightProvider::defaultFor(Country::EN);
        $this->assertNull(SkinWeightProvider::forStorage(array_map('strval', $default), Country::EN));
        $this->assertSame([40, 25, 10, 0, 2, 8], SkinWeightProvider::forStorage(['40', '25', '10', '0', '2', '8'], Country::EN));
    }

    /** @return iterable<string, array{array<int, mixed>}> */
    public static function badWeights(): iterable
    {
        yield 'five'     => [[1, 2, 3, 4, 5]];
        yield 'negative' => [[10, -1, 0, 0, 0, 0]];
        yield 'all zero' => [[0, 0, 0, 0, 0, 0]];
        yield 'text'     => [['a', 1, 1, 1, 1, 1]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badWeights')]
    public function testNormaliseRefusesBadInput(array $weights): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CountryProfile::normaliseSkinWeights($weights);
    }

    public function testTextSetterHoldsTheErrorInsteadOfThrowing(): void
    {
        $p = new CountryProfile('IT', 'Italy');
        $p->setSkinWeightsText('1, 2, 3');
        $this->assertNotNull($p->getSkinWeightsError());
        $this->assertNull($p->getSkinWeights());

        $p->setSkinWeightsText('22, 38, 24, 8, 5, 3');
        $this->assertNull($p->getSkinWeightsError());
        $this->assertSame([22, 38, 24, 8, 5, 3], $p->getSkinWeights());
    }
}
