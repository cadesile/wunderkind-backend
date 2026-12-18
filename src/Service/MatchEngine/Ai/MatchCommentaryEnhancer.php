<?php

declare(strict_types=1);

namespace App\Service\MatchEngine\Ai;

use App\Entity\Competition\CompetitionResult;
use App\Service\Ai\AiUnavailableException;
use App\Service\Ai\AnthropicJsonClient;
use App\Service\LatinScript;

/**
 * "Programmatic + AI" (Courtney, 2026-12-18): the game decides the whole match, Claude only
 * rewrites the commentary.
 *
 * WHAT THE AI MAY TOUCH. The text of each commentary line, plus a headline and a short summary.
 * Never the score, the scorers, the minutes, the shoot-out or the order of anything: those come
 * from the deterministic engine (ability + tournament cards) and are copied into the prompt as
 * facts. Tournament cards are deliberately NOT in the prompt — Courtney's rule is that cards
 * never change commentary; the app shows them as their own moments.
 *
 * VALIDATED LINE BY LINE. A rewritten line is kept only if it is non-empty, short, Latin, names
 * the scorer on a goal line, and quotes no scoreline that never happened. Anything else keeps
 * the programmatic line, so the worst AI reply degrades to the commentary players get today.
 *
 * Each kept line remembers its programmatic original in `baseText`, so the admin can compare
 * and a later re-run can start from the same input.
 *
 * TWO MODES, one per AI engine (MatchEngineIdentifier):
 *  - ai_assisted ("programmatic + AI"): rewrite each line, nothing more.
 *  - ai_narrative ("AI-led story", meant for finals): also add up to MAX_STORY_LINES of the
 *    AI's own play-by-play between the fixed events (chances, saves, crowd, tactics) and a
 *    longer match report. Courtney ruled 2026-12-18 that the AI never decides who wins: the
 *    score, scorers and minutes stay the engine's, so cards, verdicts and player stats are
 *    untouched. Added lines may only quote the score as it stood at their minute.
 */
final class MatchCommentaryEnhancer
{
    public const STATUS_READY       = 'ready';
    public const STATUS_PENDING     = 'pending';
    public const STATUS_FAILED      = 'failed';
    public const STATUS_UNAVAILABLE = 'unavailable';

    private const MAX_LINE_CHARS     = 220;
    private const MAX_HEADLINE_CHARS = 90;
    private const MAX_SUMMARY_CHARS  = 600;
    private const MAX_TOKENS         = 8000;
    private const TIMEOUT_SECONDS    = 90;
    private const MAX_STORY_LINES    = 24;
    private const MAX_STORY_SUMMARY  = 1200;

    public const MODE_REWRITE = 'rewrite';
    public const MODE_STORY   = 'story';

    private const STORY_RULES = <<<'TXT'

        This is a showpiece match, so you also write the story. Besides rewriting every line, add up to 24
        new lines of your own play-by-play in `extraLines` (near misses, saves, tactical shifts, the crowd,
        the managers on the touchline), each with a minute and period inside the match, building towards the
        real goals. Added lines must not describe a goal, a booking or a penalty kick, and may only quote the
        score as it stood at that minute. The summary becomes a short match report of four to six sentences.
        TXT;

    private const SYSTEM = <<<'TXT'
        You are the match commentator for Build My Club, a pixel-art football club management game set in
        lower-league and non-league football. You receive the facts of one finished cup match and the game's
        own commentary lines. Rewrite every line so the match reads like real live radio commentary: vivid,
        varied, British English, a little humour, building tension towards the big moments.

        Hard rules:
        - The facts are fixed. Never change or add a goal, a scorer, an assist, a minute, a score, a booking,
          a sending-off, a penalty kick or who won. Never invent injuries, substitutions or VAR decisions.
        - Every line keeps its id and stays about the same moment. One line in, one line out.
        - A goal line must name the scorer. Penalty-kick lines describe that kick only; do not write the
          running shoot-out score, the game appends it.
        - Only quote a scoreline if it is the score at that moment.
        - Use only player and club names from the facts. Never mention bonus cards, game mechanics,
          ratings or numbers about ability.
        - Each line at most 160 characters. Headline at most 70 characters. Summary two or three sentences.
        TXT;

    public function __construct(private readonly AnthropicJsonClient $client) {}

    public function isConfigured(): bool
    {
        return $this->client->isConfigured();
    }

    public function model(): string
    {
        return $this->client->model();
    }

    /**
     * Rewrite $result's commentary in place (narrativePayload + report.ai). Never throws for a
     * provider problem: the result is marked failed/unavailable and keeps its own commentary.
     *
     * @return string the new report.ai.status
     */
    public function enhance(CompetitionResult $result, string $competitionName, string $roundLabel, string $mode = self::MODE_REWRITE): string
    {
        $story = $mode === self::MODE_STORY;
        $report = $result->getReport() ?? [];
        $lines  = $result->getNarrativePayload() ?? [];

        if (!$this->isConfigured()) {
            $result->setReport(self::withAi($report, ['status' => self::STATUS_UNAVAILABLE, 'reason' => 'not_configured']));

            return self::STATUS_UNAVAILABLE;
        }
        if ($lines === []) {
            $result->setReport(self::withAi($report, ['status' => self::STATUS_FAILED, 'reason' => 'no_commentary']));

            return self::STATUS_FAILED;
        }

        $baseLines = array_map(static fn (array $l): array => $l + ['baseText' => $l['text']], $lines);
        $facts     = $this->facts($result, $competitionName, $roundLabel, $baseLines);

        try {
            $response = $this->client->sendJson(
                prompt: "Match facts and commentary lines (JSON):\n" . json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                schema: self::schema($story),
                maxTokens: self::MAX_TOKENS,
                context: 'match commentary ' . (string) $result->getId(),
                timeoutSeconds: self::TIMEOUT_SECONDS,
                effort: AnthropicJsonClient::EFFORT_LOW,
                system: self::SYSTEM . ($story ? self::STORY_RULES : ''),
            );
        } catch (AiUnavailableException $e) {
            $result->setReport(self::withAi($report, ['status' => self::STATUS_FAILED, 'reason' => 'provider', 'error' => mb_substr($e->getMessage(), 0, 300)]));

            return self::STATUS_FAILED;
        }

        [$newLines, $kept] = self::merge($baseLines, $response->data['lines'] ?? [], self::allowedScores($result, $baseLines));

        $headline = self::clean($response->data['headline'] ?? null, self::MAX_HEADLINE_CHARS);
        $summary  = self::clean($response->data['summary'] ?? null, $story ? self::MAX_STORY_SUMMARY : self::MAX_SUMMARY_CHARS);
        $added    = 0;
        if ($story) {
            [$newLines, $added] = self::addStoryLines($newLines, $response->data['extraLines'] ?? [], $result);
        }
        if ($summary !== null && self::quotesUnknownScore($summary, self::allowedScores($result, $baseLines))) {
            $summary = null;
        }

        $result->setNarrativePayload($newLines);
        $result->setReport(self::withAi($report, [
            'status'        => self::STATUS_READY,
            'model'         => $this->client->model(),
            'headline'      => $headline,
            'summary'       => $summary,
            'linesTotal'    => \count($baseLines),
            'mode'          => $mode,
            'linesRewritten' => $kept,
            'linesAdded'    => $added,
            'inputTokens'   => $response->inputTokens,
            'outputTokens'  => $response->outputTokens,
            'generatedAt'   => (new \DateTimeImmutable())->format(\DATE_ATOM),
        ]));

        return self::STATUS_READY;
    }

    /** @param array<string, mixed> $report @param array<string, mixed> $ai */
    public static function withAi(array $report, array $ai): array
    {
        $report['ai'] = $ai;

        return $report;
    }

    /**
     * @param list<array<string, mixed>> $baseLines
     * @param mixed                      $aiLines
     * @param array<string, true>        $allowedScores
     *
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    public static function merge(array $baseLines, mixed $aiLines, array $allowedScores): array
    {
        $byId = [];
        if (\is_array($aiLines)) {
            foreach ($aiLines as $row) {
                if (\is_array($row) && \is_int($row['id'] ?? null) && \is_string($row['text'] ?? null) && !isset($byId[$row['id']])) {
                    $byId[$row['id']] = $row['text'];
                }
            }
        }

        $kept = 0;
        $out  = [];
        foreach ($baseLines as $i => $line) {
            $base = (string) $line['baseText'];
            $text = self::clean($byId[$i] ?? null, self::MAX_LINE_CHARS);
            if ($text !== null && ($line['eventType'] ?? null) === 'PENALTY_KICK') {
                // The running shoot-out score is the game's, never the model's.
                $text = preg_replace('/\s*\(\d+-\d+\)\s*$/', '', $text) ?? $text;
                if (preg_match('/\s*(\(\d+-\d+\))\s*$/', $base, $m) === 1) {
                    $text .= ' ' . $m[1];
                }
            }
            if ($text !== null && !self::lineIsFaithful($line, $text, $allowedScores)) {
                $text = null;
            }

            $line['text'] = $text ?? $base;
            if ($text !== null) {
                $kept++;
            }
            $out[] = $line;
        }

        return [$out, $kept];
    }

    /**
     * Fold the AI's own story lines into the timeline. Each must sit inside the match (its
     * period's minutes, never after the final whistle), may not claim an event (it is stored as
     * FILLER, never a key event) and may only quote the score at its own minute.
     *
     * @param list<array<string, mixed>> $lines
     *
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    public static function addStoryLines(array $lines, mixed $extra, CompetitionResult $result): array
    {
        if (!\is_array($extra)) {
            return [$lines, 0];
        }
        $report = $result->getReport() ?? [];
        $et     = (bool) ($report['extraTime'] ?? false);
        $ranges = ['first_half' => [1, 45], 'second_half' => [46, 90]] + ($et ? ['extra_time' => [91, 120]] : []);
        $events = \is_array($report['events'] ?? null) ? $report['events'] : [];

        $added = 0;
        foreach (\array_slice($extra, 0, self::MAX_STORY_LINES) as $row) {
            if (!\is_array($row) || !\is_int($row['minute'] ?? null) || !\is_string($row['period'] ?? null) || !isset($ranges[$row['period']])) {
                continue;
            }
            [$lo, $hi] = $ranges[$row['period']];
            if ($row['minute'] < $lo || $row['minute'] > $hi) {
                continue;
            }
            $text = self::clean($row['text'] ?? null, self::MAX_LINE_CHARS);
            if ($text === null) {
                continue;
            }
            $score = self::scoreAt($events, $row['period'], $row['minute']);
            if (self::quotesUnknownScore($text, [$score => true])) {
                continue;
            }
            $lines[] = ['minute' => $row['minute'], 'isKeyEvent' => false, 'eventType' => 'FILLER', 'text' => $text, 'playerA' => null, 'playerB' => null, 'side' => null, 'period' => $row['period'], 'source' => 'ai'];
            $added++;
        }

        $rank = ['first_half' => 0, 'second_half' => 1, 'extra_time' => 2, 'penalties' => 3];
        // Stable: a story line at the same minute as an engine line sits after it.
        $keyed = [];
        foreach ($lines as $i => $l) {
            $keyed[] = [$rank[$l['period'] ?? 'second_half'] ?? 1, (int) $l['minute'], ($l['source'] ?? null) === 'ai' ? 1 : 0, $i, $l];
        }
        usort($keyed, static fn (array $a, array $b) => [$a[0], $a[1], $a[2], $a[3]] <=> [$b[0], $b[1], $b[2], $b[3]]);

        return [array_map(static fn (array $k) => $k[4], $keyed), $added];
    }

    /** The score (home-away) once every goal at or before this minute has gone in. @param list<array<string, mixed>> $events */
    public static function scoreAt(array $events, string $period, int $minute): string
    {
        $order = ['first_half' => 0, 'second_half' => 1, 'extra_time' => 2];
        $h = 0;
        $a = 0;
        foreach ($events as $e) {
            if (($e['type'] ?? null) !== 'goal') {
                continue;
            }
            $ep = $order[$e['period'] ?? 'second_half'] ?? 1;
            if ([$ep, (int) ($e['minute'] ?? 0)] <= [$order[$period], $minute]) {
                ($e['side'] ?? null) === 'home' ? $h++ : $a++;
            }
        }

        return "$h-$a";
    }

    /** @param array<string, mixed> $line @param array<string, true> $allowedScores */
    private static function lineIsFaithful(array $line, string $text, array $allowedScores): bool
    {
        if (($line['eventType'] ?? null) === 'GOAL' && \is_string($line['playerA'] ?? null) && $line['playerA'] !== '') {
            $parts   = preg_split('/\s+/', trim($line['playerA'])) ?: [];
            $surname = (string) end($parts);
            if ($surname !== '' && mb_stripos($text, $surname) === false) {
                return false;
            }
        }

        return !self::quotesUnknownScore($text, $allowedScores);
    }

    /** @param array<string, true> $allowedScores */
    private static function quotesUnknownScore(string $text, array $allowedScores): bool
    {
        if (preg_match_all('/\b(\d{1,2})\s*-\s*(\d{1,2})\b/', $text, $m, PREG_SET_ORDER) === false) {
            return false;
        }
        foreach ($m as $hit) {
            $a = (int) $hit[1];
            $b = (int) $hit[2];
            if (!isset($allowedScores["$a-$b"]) && !isset($allowedScores["$b-$a"])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every scoreline that really happened: each goal's score, the final score, 0-0, the
     * shoot-out's running and final scores.
     *
     * @param list<array<string, mixed>> $baseLines
     *
     * @return array<string, true>
     */
    public static function allowedScores(CompetitionResult $result, array $baseLines): array
    {
        $ok = ['0-0' => true, $result->getHomeScore() . '-' . $result->getAwayScore() => true];
        foreach (($result->getReport()['events'] ?? []) as $event) {
            if (\is_string($event['score'] ?? null)) {
                $ok[$event['score']] = true;
            }
        }
        if ($result->getPenaltyHomeScore() !== null && $result->getPenaltyAwayScore() !== null) {
            $ok[$result->getPenaltyHomeScore() . '-' . $result->getPenaltyAwayScore()] = true;
        }
        foreach ($baseLines as $line) {
            if (preg_match_all('/\b(\d{1,2})-(\d{1,2})\b/', (string) $line['baseText'], $m, PREG_SET_ORDER)) {
                foreach ($m as $hit) {
                    $ok[(int) $hit[1] . '-' . (int) $hit[2]] = true;
                }
            }
        }

        return $ok;
    }

    private static function clean(mixed $text, int $max): ?string
    {
        if (!\is_string($text)) {
            return null;
        }
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text === '' || mb_strlen($text) > $max || !LatinScript::isLatin($text)) {
            return null;
        }

        return $text;
    }

    /**
     * @param list<array<string, mixed>> $baseLines
     *
     * @return array<string, mixed>
     */
    private function facts(CompetitionResult $result, string $competitionName, string $roundLabel, array $baseLines): array
    {
        $report = $result->getReport() ?? [];
        $home   = (string) ($result->getHomeClubJson()['name'] ?? 'Home');
        $away   = (string) ($result->getAwayClubJson()['name'] ?? 'Away');

        $facts = [
            'competition' => $competitionName,
            'round'       => $roundLabel,
            'home'        => ['club' => $home, 'town' => $result->getHomeClubJson()['town'] ?? null, 'players' => self::names($result->getHomeLineupJson())],
            'away'        => ['club' => $away, 'town' => $result->getAwayClubJson()['town'] ?? null, 'players' => self::names($result->getAwayLineupJson())],
            'finalScore'  => $result->getHomeScore() . '-' . $result->getAwayScore() . ' (home-away)',
            'extraTime'   => (bool) ($report['extraTime'] ?? false),
            'penalties'   => $result->getPenaltyHomeScore() !== null
                ? $result->getPenaltyHomeScore() . '-' . $result->getPenaltyAwayScore() . ' (home-away)'
                : null,
            'events'      => $report['events'] ?? [],
            'stats'       => $report['stats'] ?? null,
            'starPlayer'  => $report['starPlayer'] ?? null,
        ];

        $facts['lines'] = [];
        foreach ($baseLines as $i => $line) {
            $facts['lines'][] = [
                'id'     => $i,
                'minute' => $line['minute'] ?? null,
                'period' => $line['period'] ?? null,
                'type'   => $line['eventType'] ?? 'MARKER',
                'side'   => $line['side'] ?? null,
                'text'   => preg_replace('/\s*\(\d+-\d+\)\s*$/', '', (string) $line['baseText']),
            ];
        }

        return $facts;
    }

    /** @param array<mixed> $lineup @return list<string> */
    private static function names(array $lineup): array
    {
        $out = [];
        foreach (($lineup['players'] ?? $lineup) as $p) {
            if (\is_array($p) && \is_string($p['name'] ?? null)) {
                $out[] = $p['name'] . (\is_string($p['position'] ?? null) ? ' (' . $p['position'] . ')' : '');
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function schema(bool $story = false): array
    {
        $schema = [
            'type'                 => 'object',
            'additionalProperties' => false,
            'required'             => ['headline', 'summary', 'lines'],
            'properties'           => [
                'headline' => ['type' => 'string'],
                'summary'  => ['type' => 'string'],
                'lines'    => [
                    'type'  => 'array',
                    'items' => [
                        'type'                 => 'object',
                        'additionalProperties' => false,
                        'required'             => ['id', 'text'],
                        'properties'           => ['id' => ['type' => 'integer'], 'text' => ['type' => 'string']],
                    ],
                ],
            ],
        ];

        if ($story) {
            $schema['required'][] = 'extraLines';
            $schema['properties']['extraLines'] = [
                'type'  => 'array',
                'items' => [
                    'type'                 => 'object',
                    'additionalProperties' => false,
                    'required'             => ['minute', 'period', 'text'],
                    'properties'           => [
                        'minute' => ['type' => 'integer'],
                        'period' => ['type' => 'string', 'enum' => ['first_half', 'second_half', 'extra_time']],
                        'text'   => ['type' => 'string'],
                    ],
                ],
            ];
        }

        return $schema;
    }
}
