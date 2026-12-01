<?php

declare(strict_types=1);

namespace App\Tests\Service\PersonalAssistant;

use App\Entity\PersonalAssistant;
use App\Service\PersonalAssistant\PaAppearance;
use PHPUnit\Framework\TestCase;

final class PaAppearanceTest extends TestCase
{
    /**
     * tests/Fixtures/pa-executive-appearance.json was written by the app's own
     * generateExecutiveAppearance(seed) (wunderkind-app src/engine/appearance.ts). If this fails,
     * the admin editor would open on a different face from the one the app draws.
     */
    public function testSeededMatchesTheAppsGenerator(): void
    {
        $fixtures = json_decode((string) file_get_contents(__DIR__ . '/../../Fixtures/pa-executive-appearance.json'), true);
        self::assertNotEmpty($fixtures);
        foreach ($fixtures as $seed => $expected) {
            self::assertSame($expected, PaAppearance::seeded((string) $seed), "seed {$seed}");
        }
    }

    public function testNormaliseFallsBackKeyByKeyAndNestsExtras(): void
    {
        $out = PaAppearance::normalise([
            'hair' => 'dreadful', 'face' => 'cool', 'primary' => '#FF66AA', 'height' => 'huge',
            'earring' => true, 'neckwear' => 'scarf', 'tattoos' => ['neck', 'bogus', 'neck'], 'junk' => 1,
        ]);

        self::assertSame('crop', $out['hair']);
        self::assertSame('cool', $out['face']);
        self::assertSame('#ff66aa', $out['primary']);
        self::assertSame('medium', $out['height']);
        self::assertArrayNotHasKey('junk', $out);
        self::assertArrayNotHasKey('earring', $out);
        self::assertSame(
            ['earring' => true, 'armband' => false, 'wristband' => false, 'snood' => false, 'headwear' => 'none', 'neckwear' => 'scarf', 'tattoos' => ['neck']],
            $out['extras'],
        );
    }

    public function testFormRoundTrip(): void
    {
        $app = PaAppearance::seededWithOverrides('pa-priya', ['glasses' => true]);
        $form = PaAppearance::toForm($app);
        self::assertArrayNotHasKey('extras', $form);
        self::assertTrue($form['glasses']);
        self::assertSame($app, PaAppearance::fromForm($form));
    }

    public function testUntouchedEditorDoesNotPinTheSeededLook(): void
    {
        $pa = new PersonalAssistant('pa-theo', 'Theo', 'male', 'he', 'pa-theo');
        $pa->setAppearanceEditor($pa->getAppearanceEditor());

        self::assertNull($pa->getAppearance());
        self::assertNull($pa->toConfigArray()['appearance']);
    }

    public function testEditedLookIsStoredAndServedInAppShape(): void
    {
        $pa = new PersonalAssistant('pa-theo', 'Theo', 'male', 'he', 'pa-theo');
        $form = $pa->getAppearanceEditor();
        $form['hair'] = 'mohawk';
        $form['primary'] = '#d46aa0';
        $form['neckwear'] = 'scarf';
        $form['height'] = 'large';
        $pa->setAppearanceEditor($form);

        $served = $pa->toConfigArray()['appearance'];
        self::assertSame('mohawk', $served['hair']);
        self::assertSame('#d46aa0', $served['primary']);
        self::assertSame('large', $served['height']);
        self::assertSame('scarf', $served['extras']['neckwear']);
        self::assertArrayNotHasKey('personalityPrompt', $pa->toConfigArray());

        // An untouched save afterwards keeps the custom look.
        $pa->setAppearanceEditor($pa->getAppearanceEditor());
        self::assertSame('mohawk', $pa->getAppearance()['hair']);

        // "Go back to the seeded look".
        $pa->setUseSeededLook(true);
        self::assertNull($pa->getAppearance());
        self::assertSame(PaAppearance::seeded('pa-theo')['hair'], $pa->getEffectiveAppearance()['hair']);
    }

    public function testUtf16HashMatchesJsCharCodeAtForAscii(): void
    {
        self::assertSame(\App\Service\Appearance\SeededRng::hashId('pa-marcus'), PaAppearance::hashUtf16('pa-marcus'));
    }
}
