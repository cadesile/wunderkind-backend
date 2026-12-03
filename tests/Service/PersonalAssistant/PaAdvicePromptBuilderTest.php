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
}
