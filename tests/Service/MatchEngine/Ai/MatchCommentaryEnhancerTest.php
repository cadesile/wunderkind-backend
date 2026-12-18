<?php

declare(strict_types=1);

namespace App\Tests\Service\MatchEngine\Ai;

use App\Entity\Competition\CompetitionFixture;
use App\Entity\Competition\CompetitionResult;
use App\Enum\Competition\MatchEngineIdentifier;
use App\Service\Ai\AnthropicJsonClient;
use App\Service\MatchEngine\Ai\MatchCommentaryEnhancer;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class MatchCommentaryEnhancerTest extends TestCase
{
    private function tie(): CompetitionResult
    {
        $r = new CompetitionResult(
            $this->createStub(CompetitionFixture::class),
            2, 1, MatchEngineIdentifier::AI_ASSISTED,
            ['name' => 'Harrogate Athletic'], ['name' => 'Grantham Town'],
            [['name' => 'Joe Kane', 'position' => 'ST']], [['name' => 'Ali Diaz', 'position' => 'ST']],
        );
        $r->setReport([
            'version' => 2, 'extraTime' => false,
            'events'  => [
                ['type' => 'goal', 'side' => 'away', 'period' => 'first_half', 'minute' => 23, 'player' => 'Ali Diaz', 'score' => '0-1'],
                ['type' => 'goal', 'side' => 'home', 'period' => 'second_half', 'minute' => 67, 'player' => 'Joe Kane', 'score' => '1-1'],
                ['type' => 'goal', 'side' => 'home', 'period' => 'second_half', 'minute' => 88, 'player' => 'Joe Kane', 'score' => '2-1'],
            ],
            'ai' => ['status' => 'pending', 'mode' => 'rewrite'],
        ]);
        $line = static fn (int $m, string $p, ?string $type, string $text, ?string $player = null) => ['minute' => $m, 'isKeyEvent' => $type === 'GOAL', 'eventType' => $type, 'text' => $text, 'playerA' => $player, 'playerB' => null, 'side' => null, 'period' => $p];
        $r->setNarrativePayload([
            $line(1, 'first_half', 'FILLER', 'We are under way.'),
            $line(23, 'first_half', 'GOAL', 'GOAL! Diaz scores. 0-1', 'Ali Diaz'),
            $line(67, 'second_half', 'GOAL', 'GOAL! Kane levels. 1-1', 'Joe Kane'),
            $line(88, 'second_half', 'GOAL', 'GOAL! Kane again. 2-1', 'Joe Kane'),
            $line(91, 'second_half', null, 'Full-time.'),
        ]);

        return $r;
    }

    /** @param array<string, mixed> $answer */
    private function enhancer(array $answer, ?array &$sent = null): MatchCommentaryEnhancer
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($answer, &$sent) {
            $sent = json_decode($options['body'], true);

            return new MockResponse(json_encode([
                'stop_reason' => 'end_turn',
                'content'     => [['type' => 'text', 'text' => json_encode($answer)]],
                'usage'       => ['input_tokens' => 900, 'output_tokens' => 300],
            ]));
        });

        return new MatchCommentaryEnhancer(new AnthropicJsonClient($http, new NullLogger(), 'key', 'test-model'));
    }

    public function testFaithfulLinesAreKeptAndUnfaithfulOnesFallBack(): void
    {
        $result = $this->tie();
        $status = $this->enhancer([
            'headline' => 'Kane double turns it round',
            'summary'  => 'Diaz struck first but Kane scored twice to win it 2-1.',
            'lines'    => [
                ['id' => 0, 'text' => 'The whistle goes and Harrogate kick us off!'],
                ['id' => 1, 'text' => 'Diaz rifles it in! Grantham lead 0-1.'],
                ['id' => 2, 'text' => 'Somebody scores, who knows.'],          // scorer missing -> original
                ['id' => 3, 'text' => 'Kane again! That makes it 3-1!'],       // a score that never happened -> original
                ['id' => 4, 'text' => 'And that is full-time here.'],
            ],
        ], $sent)->enhance($result, 'Winter Shield', 'Quarter-final');

        self::assertSame('ready', $status);
        $texts = array_column($result->getNarrativePayload(), 'text');
        self::assertSame('The whistle goes and Harrogate kick us off!', $texts[0]);
        self::assertSame('Diaz rifles it in! Grantham lead 0-1.', $texts[1]);
        self::assertSame('GOAL! Kane levels. 1-1', $texts[2]);
        self::assertSame('GOAL! Kane again. 2-1', $texts[3]);
        self::assertSame('GOAL! Kane levels. 1-1', $result->getNarrativePayload()[2]['baseText']);

        $ai = $result->getReport()['ai'];
        self::assertSame(3, $ai['linesRewritten']);
        self::assertSame('Kane double turns it round', $ai['headline']);
        self::assertSame('test-model', $ai['model']);
        // The score itself is never touched.
        self::assertSame(2, $result->getHomeScore());
        // Cards are never in the prompt.
        self::assertStringNotContainsString('card', strtolower($sent['messages'][0]['content']));
    }

    public function testStoryModeAddsOnlyLinesInsideTheMatchWithTheRightScore(): void
    {
        $result = $this->tie();
        $this->enhancer([
            'headline' => 'Kane the hero', 'summary' => 'A proper cup tie.',
            'lines'    => [],
            'extraLines' => [
                ['minute' => 30, 'period' => 'first_half', 'text' => 'Kane flashes one wide, still 0-1.'],
                ['minute' => 75, 'period' => 'second_half', 'text' => 'Level at 1-1 and the crowd is roaring.'],
                ['minute' => 80, 'period' => 'second_half', 'text' => 'Harrogate lead 2-1 already?'],   // wrong score at 80'
                ['minute' => 110, 'period' => 'extra_time', 'text' => 'No extra time in this one.'],  // no ET
            ],
        ])->enhance($result, 'Winter Shield', 'Final', MatchCommentaryEnhancer::MODE_STORY);

        $lines = $result->getNarrativePayload();
        self::assertSame(2, $result->getReport()['ai']['linesAdded']);
        self::assertSame([1, 23, 30, 67, 75, 88, 91], array_column($lines, 'minute'));
        self::assertSame('ai', $lines[2]['source']);
        self::assertFalse($lines[2]['isKeyEvent']);
    }

    public function testProviderFailureKeepsTheProgrammaticCommentary(): void
    {
        $result = $this->tie();
        $http   = new MockHttpClient([new MockResponse('{"error":{"type":"overloaded_error"}}', ['http_code' => 529])]);
        $status = (new MatchCommentaryEnhancer(new AnthropicJsonClient($http, new NullLogger(), 'key', 'm')))->enhance($result, 'Cup', 'Final');

        self::assertSame('failed', $status);
        self::assertSame('GOAL! Kane levels. 1-1', $result->getNarrativePayload()[2]['text']);
        self::assertSame('provider', $result->getReport()['ai']['reason']);
    }

    public function testNoKeyMeansUnavailable(): void
    {
        $result = $this->tie();
        $status = (new MatchCommentaryEnhancer(new AnthropicJsonClient(new MockHttpClient(), new NullLogger(), '', 'm')))->enhance($result, 'Cup', 'Final');
        self::assertSame('unavailable', $status);
    }

    public function testPenaltyKickLinesKeepTheGamesRunningScore(): void
    {
        $base = [['minute' => 122, 'eventType' => 'PENALTY_KICK', 'text' => 'Kane scores. (1-0)', 'baseText' => 'Kane scores. (1-0)', 'period' => 'penalties']];
        [$out] = MatchCommentaryEnhancer::merge($base, [['id' => 0, 'text' => 'Kane sends the keeper the wrong way! (5-0)']], ['1-0' => true, '0-0' => true]);
        self::assertSame('Kane sends the keeper the wrong way! (1-0)', $out[0]['text']);
    }
}
