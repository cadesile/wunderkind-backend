<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Sponsor;
use App\Enum\Appearance\KitColor;
use App\Service\SponsorLogoFactory;
use PHPUnit\Framework\TestCase;

/**
 * SponsorLogoFactory is the PHP twin of the app's sponsor16.ts generator. The device draws a
 * sponsor it has no stored logo for from sponsorLogoFromSeed(id, company); the backend stores
 * SponsorLogoFactory::generate(id, company). The two must agree bit for bit, or a sponsor's logo
 * would change the moment it is backfilled.
 */
class SponsorLogoFactoryTest extends TestCase
{
    private const COMPOSITOR = __DIR__ . '/../../public/assets/sponsor-compositor.js';

    /**
     * Copied from wunderkind-app/src/components/sponsor-sprite/__fixtures__/parity.json `seeds`,
     * which were produced by sponsor16.ts itself.
     *
     * @return iterable<string, array{string, string, array<string,string>}>
     */
    public static function seeds(): iterable
    {
        yield 'uuid' => ['0192a4b8-6c3e-7a10-8f21-3b4c5d6e7f80', 'Halden Freight',
            ['mark' => 'disc', 'fill' => 'ring', 'accent' => 'shadow', 'colour' => '#7a1f2b', 'initials' => 'HF']];
        yield 'short id, stop word' => ['sponsor-1', 'Pellow & Sons Builders',
            ['mark' => 'arch', 'fill' => 'bars', 'accent' => 'underline', 'colour' => '#1b2a4a', 'initials' => 'PB']];
        yield 'fake id, leading THE' => ['fake-1700000000000', 'The Crown Insurance Group',
            ['mark' => 'hex', 'fill' => 'solid', 'accent' => 'underline', 'colour' => '#1f8a4c', 'initials' => 'CI']];
    }

    /** @dataProvider seeds */
    public function testGenerateMatchesTheSpriteGenerator(string $id, string $company, array $expected): void
    {
        self::assertSame($expected, SponsorLogoFactory::generate($id, $company));
    }

    public function testGenerateIsDeterministic(): void
    {
        self::assertSame(
            SponsorLogoFactory::generate('abc', 'Northgate Motors'),
            SponsorLogoFactory::generate('abc', 'Northgate Motors'),
        );
    }

    /** Never a plain logo: a solid fill always comes with an accent. */
    public function testGenerateNeverRollsAPlainLogo(): void
    {
        for ($i = 0; $i < 500; $i++) {
            $l = SponsorLogoFactory::generate('seed-' . $i);
            self::assertFalse($l['fill'] === 'solid' && $l['accent'] === 'none', 'seed-' . $i);
        }
    }

    /** Every generated colour is one of the 12 kit colours, so the admin swatches can always show it. */
    public function testGenerateOnlyPicksKitColours(): void
    {
        $palette = array_map(static fn (KitColor $c): string => $c->value, KitColor::cases());
        for ($i = 0; $i < 200; $i++) {
            self::assertContains(SponsorLogoFactory::generate('seed-' . $i)['colour'], $palette);
        }
    }

    public function testValidateFallsBackPerKey(): void
    {
        self::assertSame(
            ['mark' => 'hex', 'fill' => 'solid', 'accent' => 'none', 'colour' => '#abcdef', 'initials' => 'HF9'],
            SponsorLogoFactory::validate(['mark' => 'hex', 'fill' => 'nope', 'accent' => 7, 'colour' => '#ABCDEF', 'initials' => 'h-f9z!', 'extra' => 1]),
        );
        self::assertSame(SponsorLogoFactory::DEFAULTS, SponsorLogoFactory::validate(null));
        self::assertSame('#1f4fb8', SponsorLogoFactory::validate(['colour' => 'red'])['colour']);
    }

    public function testInitialsDropStopWords(): void
    {
        self::assertSame('PB', SponsorLogoFactory::initialsFrom('Pellow & Sons Builders'));
        self::assertSame('NMT', SponsorLogoFactory::initialsFrom('Northgate Motor Trading Company'));
        self::assertSame('', SponsorLogoFactory::initialsFrom('The Group Ltd'));
        // An apostrophe joins its word: "Mick's" is one word, not MICK + S.
        self::assertSame('MP', SponsorLogoFactory::initialsFrom("Mick's Plastering"));
        self::assertSame('OB', SponsorLogoFactory::initialsFrom("O\u{2019}Brien Builders"));
    }

    public function testSponsorWithoutAStoredLogoSendsItsGeneratedOne(): void
    {
        $sponsor = new Sponsor('Halden Freight');
        self::assertNull($sponsor->getLogo());
        self::assertSame(
            SponsorLogoFactory::generate($sponsor->getId()->toRfc4122(), 'Halden Freight'),
            $sponsor->getLogoConfig(),
        );

        $sponsor->generateLogoIfMissing();
        self::assertSame($sponsor->getLogoConfig(), $sponsor->getLogo());
    }

    public function testSetLogoValidates(): void
    {
        $sponsor = new Sponsor('Halden Freight');
        $sponsor->setLogo(['mark' => 'burst', 'colour' => '#F2C230', 'initials' => 'hfx1']);
        self::assertSame(
            ['mark' => 'burst', 'fill' => 'solid', 'accent' => 'none', 'colour' => '#f2c230', 'initials' => 'HFX'],
            $sponsor->getLogo(),
        );
        $sponsor->setLogo(null);
        self::assertNull($sponsor->getLogo());
    }

    /**
     * Membership AND order of the option lists against the generated compositor: generate()
     * picks by index, so a reordered list silently changes every sponsor's logo.
     */
    public function testOptionListsMatchTheSprite(): void
    {
        if (!is_file(self::COMPOSITOR)) {
            self::markTestSkipped('sponsor-compositor.js not built — run scripts/build-sponsor-compositor.sh.');
        }
        $script = sprintf(
            'global.window = {}; require(%s); process.stdout.write(JSON.stringify({o: window.SPONSOR_SPRITE_OPTIONS, s: window.sponsorLogoFromSeed("sponsor-1", "Pellow & Sons Builders")}));',
            json_encode(realpath(self::COMPOSITOR)),
        );
        exec('node -e ' . escapeshellarg($script) . ' 2>/dev/null', $out, $code);
        if ($code !== 0) {
            self::markTestSkipped('node is not available to read the generated compositor.');
        }
        $js = json_decode(implode('', $out), true);

        self::assertSame($js['o']['marks'], SponsorLogoFactory::MARKS);
        self::assertSame($js['o']['fills'], SponsorLogoFactory::FILLS);
        self::assertSame($js['o']['accents'], SponsorLogoFactory::ACCENTS);
        self::assertSame($js['o']['colours'], array_map(static fn (KitColor $c): string => $c->value, KitColor::cases()));
        self::assertSame($js['s'], SponsorLogoFactory::generate('sponsor-1', 'Pellow & Sons Builders'));
    }
}
