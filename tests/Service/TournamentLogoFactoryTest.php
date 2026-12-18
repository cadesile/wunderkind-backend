<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Competition\CompetitionTemplate;
use App\Enum\Appearance\KitColor;
use App\Service\TournamentLogoFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * TournamentLogoFactory is the PHP twin of the app's tournament16.ts generator. The device draws a
 * tournament it has no stored logo for from tournamentLogoFromSeed(id, name); the backend stores
 * TournamentLogoFactory::generate(id, name). The two must agree bit for bit, or a tournament's logo
 * would change the moment it is backfilled.
 */
class TournamentLogoFactoryTest extends TestCase
{
    private const COMPOSITOR = __DIR__ . '/../../public/assets/tournament-compositor.js';

    /**
     * Copied from wunderkind-app/src/components/tournament-logo-sprite/__fixtures__/parity.json `seeds`,
     * which were produced by sponsor16.ts before the copy (tournament16.ts starts bit-identical).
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

    #[DataProvider('seeds')]
    public function testGenerateMatchesTheSpriteGenerator(string $id, string $company, array $expected): void
    {
        self::assertSame($expected, TournamentLogoFactory::generate($id, $company));
    }

    public function testGenerateIsDeterministic(): void
    {
        self::assertSame(
            TournamentLogoFactory::generate('abc', 'Northgate Motors'),
            TournamentLogoFactory::generate('abc', 'Northgate Motors'),
        );
    }

    /** Never a plain logo: a solid fill always comes with an accent. */
    public function testGenerateNeverRollsAPlainLogo(): void
    {
        for ($i = 0; $i < 500; $i++) {
            $l = TournamentLogoFactory::generate('seed-' . $i);
            self::assertFalse($l['fill'] === 'solid' && $l['accent'] === 'none', 'seed-' . $i);
        }
    }

    /** Every generated colour is one of the 12 kit colours, so the admin swatches can always show it. */
    public function testGenerateOnlyPicksKitColours(): void
    {
        $palette = array_map(static fn (KitColor $c): string => $c->value, KitColor::cases());
        for ($i = 0; $i < 200; $i++) {
            self::assertContains(TournamentLogoFactory::generate('seed-' . $i)['colour'], $palette);
        }
    }

    public function testValidateFallsBackPerKey(): void
    {
        self::assertSame(
            ['mark' => 'hex', 'fill' => 'solid', 'accent' => 'none', 'colour' => '#abcdef', 'initials' => 'HF9'],
            TournamentLogoFactory::validate(['mark' => 'hex', 'fill' => 'nope', 'accent' => 7, 'colour' => '#ABCDEF', 'initials' => 'h-f9z!', 'extra' => 1]),
        );
        self::assertSame(TournamentLogoFactory::DEFAULTS, TournamentLogoFactory::validate(null));
        self::assertSame('#1f4fb8', TournamentLogoFactory::validate(['colour' => 'red'])['colour']);
    }

    public function testInitialsDropStopWords(): void
    {
        self::assertSame('PB', TournamentLogoFactory::initialsFrom('Pellow & Sons Builders'));
        self::assertSame('NMT', TournamentLogoFactory::initialsFrom('Northgate Motor Trading Company'));
        self::assertSame('', TournamentLogoFactory::initialsFrom('The Group Ltd'));
        // An apostrophe joins its word: "Mick's" is one word, not MICK + S.
        self::assertSame('MP', TournamentLogoFactory::initialsFrom("Mick's Plastering"));
        self::assertSame('OB', TournamentLogoFactory::initialsFrom("O\u{2019}Brien Builders"));
    }

    public function testTemplateWithoutAStoredLogoSendsItsGeneratedOne(): void
    {
        $tournament = new CompetitionTemplate('Halden Freight', 'halden-freight');
        self::assertNull($tournament->getLogo());
        self::assertSame(
            TournamentLogoFactory::generate($tournament->getId()->toRfc4122(), 'Halden Freight'),
            $tournament->getLogoConfig(),
        );

        $tournament->generateLogoIfMissing();
        self::assertSame($tournament->getLogoConfig(), $tournament->getLogo());
    }

    public function testSetLogoValidates(): void
    {
        $tournament = new CompetitionTemplate('Halden Freight', 'halden-freight');
        $tournament->setLogo(['mark' => 'burst', 'colour' => '#F2C230', 'initials' => 'hfx1']);
        self::assertSame(
            ['mark' => 'burst', 'fill' => 'solid', 'accent' => 'none', 'colour' => '#f2c230', 'initials' => 'HFX'],
            $tournament->getLogo(),
        );
        $tournament->setLogo(null);
        self::assertNull($tournament->getLogo());
    }

    /**
     * Membership AND order of the option lists against the generated compositor: generate()
     * picks by index, so a reordered list silently changes every tournament's logo.
     */
    public function testOptionListsMatchTheSprite(): void
    {
        if (!is_file(self::COMPOSITOR)) {
            self::markTestSkipped('tournament-compositor.js not built — run scripts/build-tournament-compositor.sh.');
        }
        $script = sprintf(
            'global.window = {}; require(%s); process.stdout.write(JSON.stringify({o: window.TOURNAMENT_SPRITE_OPTIONS, s: window.tournamentLogoFromSeed("tournament-1", "Pellow & Sons Builders")}));',
            json_encode(realpath(self::COMPOSITOR)),
        );
        exec('node -e ' . escapeshellarg($script) . ' 2>/dev/null', $out, $code);
        if ($code !== 0) {
            self::markTestSkipped('node is not available to read the generated compositor.');
        }
        $js = json_decode(implode('', $out), true);

        self::assertSame($js['o']['marks'], TournamentLogoFactory::MARKS);
        self::assertSame($js['o']['fills'], TournamentLogoFactory::FILLS);
        self::assertSame($js['o']['accents'], TournamentLogoFactory::ACCENTS);
        self::assertSame($js['o']['colours'], array_map(static fn (KitColor $c): string => $c->value, KitColor::cases()));
        self::assertSame($js['s'], TournamentLogoFactory::generate('tournament-1', 'Pellow & Sons Builders'));
    }
}
