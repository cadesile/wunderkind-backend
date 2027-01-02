<?php

declare(strict_types=1);

namespace App\Service\Ai;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * One POST to the Claude Messages API, with a JSON schema the answer is held to.
 *
 * Extracted from ClaudeLocationEnricher once a second feature needed to call the same API.
 * Auth, the pinned API version, the structured-output request shape and the difference
 * between "could not ask" and "asked, got nonsense" are the kind of thing that must have
 * exactly one implementation: two copies drift, and the copy that drifts is the one nobody
 * is looking at when a key rotates.
 *
 * RAW HTTP OVER THE SHARED HttpClientInterface, no vendor SDK — the original reasoning holds:
 * YouTubeFeedService and SocialPostingService already talk to external APIs this way, and a
 * Composer dependency for one endpoint is not worth the supply-chain surface.
 *
 * STRUCTURED OUTPUTS are the point. `output_config.format` with a schema makes the reply
 * schema-valid by construction rather than parsed hopefully, which matters most for the
 * failure that costs the most: a reply that reads perfectly but silently omits a field.
 *
 * IT DOES NOT VALIDATE AND DOES NOT WRITE. Schema-valid is not the same as true — a
 * coordinate can be in the Atlantic and a town can be invented. Judging the content is the
 * caller's job.
 */
final class AnthropicJsonClient
{
    private const ENDPOINT = 'https://api.anthropic.com/v1/messages';

    /** The long-stable Messages API version. Pinned, not latest, so a server-side change cannot alter parsing. */
    private const API_VERSION = '2023-06-01';

    private const DEFAULT_TIMEOUT_SECONDS = 45;

    /** Logged at CRITICAL on a 401. Sentry groups by this text, so changing it starts a new issue. */
    public const KEY_REFUSED_MESSAGE = 'Claude API key refused (401): all AI features are down until LOCATION_ENRICHER_API_KEY is replaced';

    /**
     * Sent as the system prompt on EVERY content call (Courtney, 2026-12-02).
     *
     * The game's fonts and players read the Latin alphabet only, so whatever any feature asks
     * for — towns, regions, club words, stadium names, people, advice — comes back romanised.
     * Each feature's own prompt says it too, and its validator checks it (App\Service\LatinScript);
     * this is the floor for any caller that forgets.
     */
    public const LATIN_ALPHABET_RULE = 'Write every name and every piece of text in your answer in the Latin alphabet. '
        . 'If a name is normally written in another script (Chinese, Arabic, Cyrillic, Greek, Japanese, Korean, '
        . 'Hebrew, Thai, Devanagari or any other), give its standard romanisation as used by English-language '
        . 'football media and maps, e.g. Nanjing not 南京, Al Ahly not الأهلي, Moskva or Moscow not Москва. '
        . 'Accented Latin letters are fine. Never output characters from a non-Latin script.';

    /**
     * How hard the model is allowed to think before answering.
     *
     * `output_config.effort` is generally available — no beta header — and defaults to HIGH when
     * absent, which is what every call here used to get by saying nothing. That default is sized
     * for reasoning, and these are not reasoning calls: both callers ask for recall against a
     * fixed schema, and the thinking tokens come out of the SAME max_tokens as the answer.
     *
     * LOW IS NOT A TOKEN CEILING. It lowers how much the model spends deliberating, it does not
     * cap it — a budget that is too tight still truncates, just less often. Sizing max_tokens
     * remains the caller's job.
     */
    public const EFFORT_LOW = 'low';

    public const EFFORT_MEDIUM = 'medium';

    public const EFFORT_HIGH = 'high';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        private readonly string $apiKey,
        private readonly string $model,
    ) {}

    public function model(): string
    {
        return $this->model;
    }

    public function hasApiKey(): bool
    {
        return $this->apiKey !== '';
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== '' && $this->model !== '';
    }

    /**
     * Ask for an object matching $schema, and return it decoded.
     *
     * $context names what was being asked about and appears in any error — "Córdoba", or
     * "town list for Argentina". Without it a failure in a batch is untraceable.
     *
     * @param array<string, mixed> $schema
     * @param ?string              $effort one of the EFFORT_* constants; null sends nothing and
     *                                     takes the API's own default of high
     * @param ?string              $system top-level system prompt; null sends none (every caller
     *                                     before the Personal Assistant put everything in $prompt)
     *
     * @throws AiUnavailableException
     */
    public function sendJson(string $prompt, array $schema, int $maxTokens, string $context, ?int $timeoutSeconds = null, ?string $effort = null, ?string $system = null): AnthropicJsonResponse
    {
        $system  = self::LATIN_ALPHABET_RULE . ($system !== null && $system !== '' ? "\n\n" . $system : '');
        $payload = $this->send($prompt, $maxTokens, $schema, $timeoutSeconds, $effort, $system);

        $stopReason = (string) ($payload['stop_reason'] ?? 'unknown');
        $text       = self::firstTextBlock($payload);

        if (!\is_string($text)) {
            // Truncation is its own failure and gets its own message, because the remedy is
            // different: an identical retry cannot help, where a transient provider fault
            // would. The docs are explicit — "retry with a higher max_tokens value".
            if ($stopReason === 'max_tokens') {
                throw new AiReplyTruncatedException(\sprintf(
                    'Claude hit the %d-token ceiling before finishing %s, so the reply was '
                    . 'truncated. Ask for less in one call, or raise the budget.',
                    $maxTokens,
                    $context,
                ));
            }

            // What DID come back, so the next occurrence is diagnosable rather than opaque.
            $this->logger->error('Claude returned no usable text block', [
                'context'     => $context,
                'stopReason'  => $stopReason,
                'blockTypes'  => self::blockTypes($payload),
                'maxTokens'   => $maxTokens,
            ]);

            throw new AiUnavailableException(\sprintf(
                'Claude returned no text block for %s (stop_reason: %s, blocks: %s).',
                $context,
                $stopReason,
                implode(', ', self::blockTypes($payload)) ?: 'none',
            ));
        }

        $decoded = json_decode($text, true);

        if (!\is_array($decoded)) {
            // A truncated reply usually lands here rather than above: the docs say the output
            // "might be incomplete and not match your schema", which for a long array means
            // valid-looking JSON cut off mid-element. Saying so is the difference between an
            // operator raising the budget and an operator rewriting the prompt.
            if ($stopReason === 'max_tokens') {
                throw new AiReplyTruncatedException(\sprintf(
                    'Claude hit the %d-token ceiling before finishing %s, so the JSON was cut '
                    . 'off mid-reply. Ask for less in one call, or raise the budget.',
                    $maxTokens,
                    $context,
                ));
            }

            throw new AiUnavailableException(\sprintf('Claude returned text that is not JSON for %s.', $context));
        }

        return new AnthropicJsonResponse(
            data: $decoded,
            inputTokens: self::intOrNull($payload['usage']['input_tokens'] ?? null),
            outputTokens: self::intOrNull($payload['usage']['output_tokens'] ?? null),
        );
    }

    /**
     * One Messages API call, returning the raw envelope.
     *
     * Public because a connection check wants a schema-free single-token round trip, and
     * forcing a schema onto that would make the cheapest possible call more expensive and
     * more likely to fail for reasons unrelated to connectivity.
     *
     * @param array<string, mixed>|null $schema null sends no format block
     * @param ?string                   $effort one of the EFFORT_* constants; null sends nothing
     * @param ?string                   $system top-level system prompt; null sends none
     *
     * @return array<string, mixed>
     *
     * @throws AiUnavailableException on any transport, auth, rate-limit or server error
     */
    public function send(string $prompt, int $maxTokens, ?array $schema = null, ?int $timeoutSeconds = null, ?string $effort = null, ?string $system = null): array
    {
        $body = [
            'model'      => $this->model,
            'max_tokens' => $maxTokens,
            'messages'   => [['role' => 'user', 'content' => $prompt]],
        ];

        // Instructions the caller must keep separate from data it was handed (the Personal
        // Assistant's rules vs the device's findings) go in `system`, never in the user turn.
        if ($system !== null && $system !== '') {
            $body['system'] = $system;
        }

        // BOTH LIVE UNDER output_config, which is why this is assembled rather than assigned.
        // `format` used to be set directly and effort has to join it in the same object — two
        // separate assignments would have the second silently overwrite the first.
        $outputConfig = [];

        if ($schema !== null) {
            $outputConfig['format'] = ['type' => 'json_schema', 'schema' => $schema];
        }

        if ($effort !== null) {
            $outputConfig['effort'] = $effort;
        }

        // Omitted entirely when empty: an empty object is not the same as absent, and the
        // connection check wants the cheapest possible round trip with nothing extra to reject.
        if ($outputConfig !== []) {
            $body['output_config'] = $outputConfig;
        }

        try {
            $response = $this->httpClient->request('POST', self::ENDPOINT, [
                'headers' => [
                    'content-type'      => 'application/json',
                    'x-api-key'         => $this->apiKey,
                    'anthropic-version' => self::API_VERSION,
                ],
                'json'    => $body,
                'timeout' => $timeoutSeconds ?? self::DEFAULT_TIMEOUT_SECONDS,
            ]);

            $status = $response->getStatusCode();
            $raw    = $response->getContent(throw: false);
        } catch (HttpExceptionInterface $e) {
            // A transport failure is "could not ask", which callers record as an error —
            // deliberately distinct from "asked, got nonsense".
            throw new AiUnavailableException(
                \sprintf('Could not reach the Claude API: %s', $e->getMessage()),
                previous: $e,
            );
        }

        if ($status !== 200) {
            $context = [
                'status' => $status,
                // Truncated: an error body can be large and this lands in a varchar(255) column
                // downstream. The status code is the part that identifies the problem.
                'body'   => substr($raw, 0, 500),
            ];

            // A refused key is an outage, not a blip: every AI feature stays down until someone
            // replaces it. Its own message makes it its own Sentry issue, so it raises a new alert
            // instead of adding to the long-running "call failed" one, as it did on 2027-01-02.
            if ($status === 401) {
                $this->logger->critical(self::KEY_REFUSED_MESSAGE, $context);
            } else {
                $this->logger->error('Claude API call failed', $context);
            }

            throw new AiUnavailableException(
                \sprintf('Claude API returned HTTP %d: %s', $status, substr($raw, 0, 200)),
            );
        }

        $decoded = json_decode($raw, true);

        if (!\is_array($decoded)) {
            throw new AiUnavailableException('Claude API returned a body that is not JSON.');
        }

        return $decoded;
    }

    /**
     * The first text block, wherever it sits in the content array.
     *
     * NOT content[0]. This assumed index 0 and broke the moment a model emitted anything
     * before its answer: on adaptive-thinking models — Claude Sonnet 5 among them — thinking is
     * on by default and its block PRECEDES the text block, so content[0]['text'] was null and a
     * perfectly good 200 was reported as "no text block". The structured-outputs docs say to
     * iterate rather than index, and they are right.
     *
     * @param array<string, mixed> $payload
     */
    private static function firstTextBlock(array $payload): ?string
    {
        $blocks = $payload['content'] ?? null;

        if (!\is_array($blocks)) {
            return null;
        }

        foreach ($blocks as $block) {
            if (!\is_array($block) || ($block['type'] ?? null) !== 'text') {
                continue;
            }

            if (\is_string($block['text'] ?? null)) {
                return $block['text'];
            }
        }

        return null;
    }

    /**
     * The block types that came back, for the log line.
     *
     * Types only — a thinking block's content is the model's reasoning and has no business in
     * our logs, and the type alone is what identifies the shape problem.
     *
     * @param  array<string, mixed> $payload
     * @return list<string>
     */
    private static function blockTypes(array $payload): array
    {
        $blocks = $payload['content'] ?? null;

        if (!\is_array($blocks)) {
            return [];
        }

        return array_values(array_map(
            static fn (mixed $b): string => \is_array($b) ? (string) ($b['type'] ?? 'unknown') : 'malformed',
            $blocks,
        ));
    }

    private static function intOrNull(mixed $v): ?int
    {
        return \is_int($v) || (\is_float($v) && $v == (int) $v) ? (int) $v : null;
    }
}
