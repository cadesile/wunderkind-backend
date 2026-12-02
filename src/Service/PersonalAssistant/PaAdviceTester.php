<?php

declare(strict_types=1);

namespace App\Service\PersonalAssistant;

use App\Entity\PersonalAssistant;
use App\Repository\GameConfigRepository;
use App\Service\Ai\AnthropicJsonClient;

/**
 * The admin "Test advice" panel on the PA edit form (Courtney, 2026-12-02).
 *
 * Runs one sample advice request through the SAME parser, prompt builder and generator the app's
 * `POST /api/pa/advice` uses, and hands back everything: the request as the parser left it, the
 * exact system prompt and user message the AI is sent, and the reply with the checks the live
 * endpoint would apply to it.
 *
 * DELIBERATELY NOT THE LIVE PATH:
 *   - no reply cache, read or write: a test must always reach the model, and a test reply worded
 *     for a made-up owner must never be served to a real one;
 *   - no account allowance and no global daily cap: admin tests are not players' requests;
 *   - the cheat switch and the locale rule are reported as warnings, not refusals, so a topic can
 *     be tried before it is switched on.
 * Every test that calls the AI is a real, paid call.
 *
 * The personality prompt may be the unsaved text from the form, so an edit can be tried before
 * it is saved. The owner's name and gender go through PaAdviceOwner exactly as an account's do.
 */
final class PaAdviceTester
{
    public function __construct(
        private readonly PaAdviceRequestParser $parser,
        private readonly PaAdvicePromptBuilder $promptBuilder,
        private readonly PaAdviceGeneratorInterface $generator,
        private readonly GameConfigRepository $gameConfigRepository,
        private readonly string $model,
    ) {}

    /**
     * @return array<string, mixed> the panel's JSON body; `status` is one of
     *                              invalid | preview | ok | rejected | unavailable | not_configured
     */
    public function run(
        PersonalAssistant $pa,
        string $payloadJson,
        ?string $personalityPrompt = null,
        ?string $ownerName = null,
        ?string $ownerGender = null,
        bool $callAi = true,
    ): array {
        $decoded = json_decode($payloadJson, true);
        if (!\is_array($decoded) || (array_is_list($decoded) && $decoded !== [])) {
            return ['status' => 'invalid', 'code' => 'invalid_json', 'error' => 'The sample payload must be a JSON object.'];
        }

        // The test is always for the PA being edited, whatever slug the sample carries.
        $decoded['personalityId'] = $pa->getSlug();
        $rawFindings = \is_array($decoded['findings'] ?? null) ? \count($decoded['findings']) : 0;

        try {
            $request = $this->parser->parse((string) json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } catch (PaAdviceValidationException $e) {
            return ['status' => 'invalid', 'code' => $e->errorCode, 'error' => $e->getMessage()];
        }

        $prompt = $personalityPrompt !== null && trim($personalityPrompt) !== ''
            ? mb_substr($personalityPrompt, 0, PersonalAssistant::PERSONALITY_PROMPT_MAX)
            : $pa->getPersonalityPrompt();

        $owner  = PaAdviceOwner::from($ownerName, $ownerGender);
        $system = $this->promptBuilder->systemFor($pa->getName(), $prompt, $request->topic);
        $user   = $this->promptBuilder->user($request, $owner);

        $warnings = [];
        if (\count($request->findings) < $rawFindings) {
            $warnings[] = \sprintf(
                '%d of %d findings were dropped (unknown code, or over the limit of %d).',
                $rawFindings - \count($request->findings),
                $rawFindings,
                PaAdviceRequestParser::MAX_FINDINGS,
            );
        }
        if (!\in_array($request->locale, PaAdviceRequestParser::SUPPORTED_LOCALES, true)) {
            $warnings[] = \sprintf('The live endpoint refuses locale "%s" (unsupported_locale); the app would show its template text.', $request->locale);
        }
        if (\in_array($request->topic, PaAdviceRequestParser::CHEAT_TOPICS, true) && !$this->gameConfigRepository->getConfig()->isPaCheatsEnabled()) {
            $warnings[] = 'PA cheats are switched off in Game Config, so the live endpoint refuses this topic (disabled).';
        }
        if ($personalityPrompt !== null && trim($personalityPrompt) !== '' && trim($prompt) !== trim($pa->getPersonalityPrompt())) {
            $warnings[] = 'Using the unsaved personality prompt from the form.';
        }

        $result = [
            'status'   => 'preview',
            'model'    => $this->model,
            'request'  => [
                'personalityId' => $request->personalityId,
                'topic'         => $request->topic,
                'locale'        => $request->locale,
                'context'       => (object) $request->context,
                'findings'      => $request->findings,
            ],
            'owner'    => ['firstName' => $owner->firstName, 'lastName' => $owner->lastName, 'gender' => $owner->gender],
            // Exactly what the client sends as `system`: the shared Latin-alphabet rule goes first.
            'system'   => AnthropicJsonClient::LATIN_ALPHABET_RULE . "\n\n" . $system,
            'user'     => $user,
            'schema'   => $this->promptBuilder->schema(),
            'warnings' => $warnings,
        ];

        if (!$callAi) {
            return $result;
        }

        if (!$this->generator->isConfigured()) {
            return ['status' => 'not_configured', 'error' => 'The AI provider is not configured (API key or PA_ADVICE_MODEL missing).'] + $result;
        }

        $config  = $this->gameConfigRepository->getConfig();
        $started = hrtime(true);
        try {
            $raw = $this->generator->generate($system, $user, $this->promptBuilder->schema(), $config->getPaAdviceTimeoutSeconds());
        } catch (PaAdviceUnavailableException $e) {
            return [
                'status'    => 'unavailable',
                'reason'    => $e->reason,
                'error'     => $e->getMessage(),
                'elapsedMs' => self::elapsedMs($started),
            ] + $result;
        }
        $elapsed = self::elapsedMs($started);

        // The same clean-up and checks PaAdviceService applies before an owner ever sees it.
        $message = trim((string) preg_replace('/\s+/u', ' ', $raw));
        $length  = mb_strlen($message);
        $problem = match (true) {
            $message === ''                                    => 'The reply was empty.',
            $length > PaAdvicePromptBuilder::MAX_MESSAGE_CHARS => \sprintf('The reply is %d characters, over the %d limit.', $length, PaAdvicePromptBuilder::MAX_MESSAGE_CHARS),
            default                                            => null,
        };

        return [
            'status'    => $problem === null ? 'ok' : 'rejected',
            'message'   => $message,
            'length'    => $length,
            'maxLength' => PaAdvicePromptBuilder::MAX_MESSAGE_CHARS,
            'error'     => $problem,
            'elapsedMs' => $elapsed,
        ] + $result;
    }

    private static function elapsedMs(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1e6);
    }
}
