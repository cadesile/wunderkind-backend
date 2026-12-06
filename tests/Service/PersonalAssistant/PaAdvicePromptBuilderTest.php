<?php

declare(strict_types=1);

namespace App\Tests\Service\PersonalAssistant;

use App\Service\PersonalAssistant\PaAdviceFactMeanings;
use App\Service\PersonalAssistant\PaAdvicePromptBuilder;
use App\Service\PersonalAssistant\PaAdviceRequestParser;
use PHPUnit\Framework\TestCase;

/** The owner's question and the fact meanings in the user turn (2026-12-02). */
final class PaAdvicePromptBuilderTest extends TestCase
{
    private static function user(array $body): string
    {
        $request = (new PaAdviceRequestParser())->parse((string) json_encode($body + [
            'personalityId' => 'pa-theo',
            'topic'         => 'squad',
            'context'       => ['currency' => 'GBP', 'tier' => 3],
            'findings'      => [['code' => 'SQUAD_SUMMARY', 'severity' => 'low', 'facts' => ['cohesion' => 28, 'mysteryKey' => 4]]],
        ]));

        return (new PaAdvicePromptBuilder())->user($request);
    }

    public function testTheQuestionOpensTheUserTurn(): void
    {
        $user = self::user(['question' => 'How is the squad looking?']);

        self::assertStringStartsWith('The owner asks you: "How is the squad looking?" This is a question about the squad.', $user);
    }

    public function testWithoutAQuestionTheTopicLabelIsUsed(): void
    {
        self::assertStringStartsWith('The owner asks about the squad.', self::user([]));
    }

    public function testOnlyThePresentKeysGetMeanings(): void
    {
        $user = self::user([]);

        self::assertSame(1, preg_match('#<fact_meanings>\n(.*?)\n</fact_meanings>#s', $user, $m));
        $keys = array_map(static fn (string $line) => strstr($line, ':', true), explode("\n", $m[1]));
        self::assertSame(['tier', 'currency', 'cohesion'], $keys);
        self::assertStringContainsString('never as a number', $m[1]);
    }

    public function testEveryAllowedSummaryFactHasAMeaning(): void
    {
        // The keys the app's summaries and memos send today (see PaAdviceFactMeanings docblock).
        foreach (['currentBalance', 'weeklyNet', 'weeksOfRunway', 'fanScore', 'cohesion', 'tension', 'facilitiesAtMax', 'suspicion', 'form'] as $key) {
            self::assertArrayHasKey($key, PaAdviceFactMeanings::all(), $key);
        }
    }

    public function testMoneyFactsReachThePromptFormattedNotInMinorUnits(): void
    {
        self::assertSame('€17.25', PaAdvicePromptBuilder::money(1725, 'EUR'));
        self::assertSame('€8.05', PaAdvicePromptBuilder::money(805, 'EUR'));
        self::assertSame('£17', PaAdvicePromptBuilder::money(1700, 'GBP'));
        self::assertSame('£1,250,000', PaAdvicePromptBuilder::money(125000049, 'GBP'));
        self::assertSame('-£42,000', PaAdvicePromptBuilder::money(-4200000, 'GBP'));

        $findings = PaAdvicePromptBuilder::formatMoney(
            [['code' => 'PROMISE_DUE_SOON', 'severity' => 'medium', 'facts' => ['targetWage' => 1725, 'currentWage' => 805, 'weeksLeft' => 4]]],
            'EUR',
        );
        self::assertSame(['targetWage' => '€17.25', 'currentWage' => '€8.05', 'weeksLeft' => 4], $findings[0]['facts']);
    }
}
