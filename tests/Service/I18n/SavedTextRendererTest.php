<?php

declare(strict_types=1);

namespace App\Tests\Service\I18n;

use App\Service\I18n\SavedTextRenderer;
use App\Service\LiveTelemetryService;
use PHPUnit\Framework\TestCase;

final class SavedTextRendererTest extends TestCase
{
    /** The app's own English strings (wunderkind-app locales/en/translations.json). */
    private const ENTRIES = [
        'excursion.summary.bonded.one'   => ', {count} relationship strengthened',
        'excursion.summary.bonded.other' => ', {count} relationships strengthened',
        'excursion.summary.morale'       => 'Morale {delta} across {attendees}',
        'excursion.summary.soured.one'   => '{title} was soured by {count} fallout. {morale}{bonded}.',
        'excursion.summary.soured.other' => '{title} was soured by {count} fallouts. {morale}{bonded}.',
        'ledger.weekPayroll'             => 'Week {week} payroll',
        'ledger.fee'                     => 'Fee of {amount} paid',
        'band.mood'                      => 'The squad is {mood}',
        'band.family.mood.low'           => 'restless',
    ];

    /** Exactly the line from the homepage feed, 2026-12-08. */
    private const FEED_LINE = 'Atlético Funchal — ⟦t:excursion.summary.soured.other|{"title":"Local Social Night","count":3,"morale":"⟦t:excursion.summary.morale|{\"delta\":\"+4\",\"attendees\":43}⟧","bonded":"⟦t:excursion.summary.bonded.other|{\"count\":5}⟧"}⟧';

    public function testNestedExcursionSummaryDrawsAsEnglish(): void
    {
        self::assertSame(
            'Atlético Funchal — Local Social Night was soured by 3 fallouts. Morale +4 across 43, 5 relationships strengthened.',
            SavedTextRenderer::renderWith(self::FEED_LINE, self::ENTRIES),
        );
    }

    public function testPlainTextIsUntouched(): void
    {
        self::assertSame('Bert’s Fencing — season 1 payment (5% equity)', SavedTextRenderer::renderWith('Bert’s Fencing — season 1 payment (5% equity)', self::ENTRIES));
    }

    public function testTokenWithoutValues(): void
    {
        self::assertSame('Week {week} payroll', SavedTextRenderer::renderWith('⟦t:ledger.weekPayroll⟧', self::ENTRIES));
        self::assertSame('Week 4 payroll', SavedTextRenderer::renderWith('⟦t:ledger.weekPayroll|{"week":4}⟧', self::ENTRIES));
    }

    public function testUpperCasedTokenResolves(): void
    {
        self::assertSame('WEEK 4 PAYROLL', SavedTextRenderer::renderWith('⟦T:LEDGER.WEEKPAYROLL|{"WEEK":4}⟧', self::ENTRIES));
    }

    public function testMoneyTokensDrawInPounds(): void
    {
        self::assertSame('Fee of £1,200 paid', SavedTextRenderer::renderWith('⟦t:ledger.fee|{"amount":"⟦mw120000⟧"}⟧', self::ENTRIES));
        self::assertSame('£1,200.50 / £1.2M / £685k / -£500', SavedTextRenderer::renderWith('⟦md120050⟧ / ⟦mc120000000⟧ / ⟦ms68545000⟧ / ⟦mw-50000⟧', []));
    }

    public function testBandedReference(): void
    {
        self::assertSame('The squad is restless', SavedTextRenderer::renderWith('⟦t:band.mood|{"mood":"low"}⟧', self::ENTRIES, ['band.mood' => ['mood' => 'band.family.mood']]));
    }

    public function testUnknownKeyFallsBackToItsWords(): void
    {
        self::assertSame(
            'Club — Local Social Night',
            SavedTextRenderer::renderWith('Club — ⟦t:not.a.key|{"title":"Local Social Night","count":3}⟧', self::ENTRIES),
        );
        self::assertSame('Club —', SavedTextRenderer::renderWith('Club — ⟦t:not.a.key|{"count":3}⟧', self::ENTRIES));
    }

    public function testCutTokenNeverShowsRaw(): void
    {
        self::assertSame('Club —', SavedTextRenderer::renderWith('Club — ⟦t:excursion.summary.morale|{"delta":"+4","att', self::ENTRIES));
    }

    public function testTelemetryEventsAreRendered(): void
    {
        // No database: the app's bundled English copy alone must draw the feed line.
        $renderer = new SavedTextRenderer();
        $events   = LiveTelemetryService::renderSavedText([
            ['text' => self::FEED_LINE, 'detail' => self::FEED_LINE, 'club' => 'Atlético Funchal'],
            ['text' => 'Club — ⟦t:not.a.key|{"count":3}⟧', 'detail' => 'plain'],
        ], $renderer);

        $english = 'Atlético Funchal — Local Social Night was soured by 3 fallouts. Morale +4 across 43, 5 relationships strengthened.';
        self::assertSame($english, $events[0]['text']);
        self::assertSame($english, $events[0]['detail']);
        self::assertSame('Club', $events[1]['text']);
        self::assertSame('plain', $events[1]['detail']);
    }
}
