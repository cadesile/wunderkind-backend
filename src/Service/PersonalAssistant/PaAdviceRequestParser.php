<?php

declare(strict_types=1);

namespace App\Service\PersonalAssistant;

/**
 * Turns the device's JSON into a PaAdviceRequest, or refuses it.
 *
 * THE DEVICE SENDS FACTS, NOT TEXT (Courtney, 2026-11-27). The app computes coded findings with
 * their numbers; the AI only puts them in the PA's voice. So nothing in `findings` may carry
 * free text:
 *   - `code` is one of FINDING_CODES (the app's nine AssistantMemoType codes plus one summary
 *     per topic). Unknown codes are dropped, not refused, so a newer app talking to an older
 *     server degrades to fewer findings rather than an error.
 *   - `facts` keys are camelCase identifiers; values are numbers, booleans, ISO dates or short
 *     lowercase tokens (`[a-z0-9_-]{1,24}`). Anything else is dropped.
 * The facts are validated by SHAPE rather than against a per-code key list on purpose: the app
 * owns which facts each finding carries, and a token of 24 lowercase characters cannot carry an
 * instruction worth worrying about. The one free-text field is `context.clubName`, which the
 * owner typed themselves; it is length-capped and stripped of control characters, and like
 * everything else it reaches the model inside a block marked as data.
 */
final class PaAdviceRequestParser
{
    public const MAX_BODY_BYTES    = 8192;
    public const MAX_FINDINGS      = 6;
    public const MAX_FACTS         = 10;
    public const SUPPORTED_LOCALES = ['en'];
    public const MAX_QUESTION_CHARS = 120;

    /**
     * `invest` is the fifth ADVICE chip (2026-11-27). `sponsor_pitch` is HIDDEN: no chip shows it;
     * only the app's sham-sponsor pitch dialog sends it, and PaAdviceService refuses it while
     * `GameConfig::paCheatsEnabled` is off. `welcome` (2026-12-01) is hidden too: the app sends it
     * when the owner opens the PA's office, for a greeting rather than advice. It is not a cheat.
     */
    public const TOPICS = ['finances', 'squad', 'transfers', 'general', 'invest', 'sponsor_pitch', 'welcome', 'promises'];

    /** Topics that only exist while the PA cheat switch is on. */
    public const CHEAT_TOPICS = ['sponsor_pitch'];

    /**
     * Topics that do not spend one of the account's daily requests: the PA's own greeting, and
     * the promise reminders (2026-12-05) the PA raises unasked in its weekly promises briefing.
     * Neither was asked for by the owner, so neither may eat the owner's questions. The global
     * daily call cap still covers both.
     */
    public const FREE_TOPICS = ['welcome', 'promises'];

    /**
     * The owner's own local time of day (2026-12-28), so the greeting fits the clock on their
     * phone. Only `welcome` keeps it: every other reply is reused at any hour.
     */
    public const TIMES_OF_DAY = ['morning', 'afternoon', 'evening', 'night'];

    public const SEVERITIES = ['low', 'medium', 'high'];

    public const FINDING_CODES = [
        // The app's AssistantMemoType codes (src/types/assistant.ts)
        'SUPPORTER_CRISIS',
        'FINANCIAL_BLEED',
        '5_STAR_UNDERPERFORMANCE',
        'DRESSING_ROOM_SCHISM',
        'STAFF_MORALE_SLUMP',
        'PHYSICAL_BURNOUT',
        'ACADEMY_OVER_SATURATION',
        'GAFFER_IDEOLOGY_DEADLOCK',
        'SCOUTING_PRIMER',
        // One summary per topic
        'FINANCE_SUMMARY',
        'SQUAD_SUMMARY',
        'TRANSFER_SUMMARY',
        'GENERAL_SUMMARY',
        'INVEST_SUMMARY',
        // The sham-sponsor pitch dialog (topic sponsor_pitch)
        'SPONSOR_PITCH_BLEED',
        'SPONSOR_PITCH_TABLE',
        'SPONSOR_PITCH_ACCEPTED',
        'SPONSOR_PITCH_DECLINED',
        // The greeting when the owner opens the PA's office (topic welcome)
        'WELCOME_SUMMARY',
        // Promise reminders (topic promises, 2026-12-05): one promise per request, at the
        // checkpoint that raised it. At risk = off track with time still left to act; due soon =
        // 4 weeks or less left and not met; final week = 1 week or less left and not met.
        'PROMISE_AT_RISK',
        'PROMISE_DUE_SOON',
        'PROMISE_FINAL_WEEK',
    ];

    private const SEVERITY_RANK = ['high' => 0, 'medium' => 1, 'low' => 2];

    /** @throws PaAdviceValidationException */
    public function parse(string $rawBody): PaAdviceRequest
    {
        if (\strlen($rawBody) > self::MAX_BODY_BYTES) {
            throw new PaAdviceValidationException('payload_too_large', \sprintf('The request body is over %d bytes.', self::MAX_BODY_BYTES));
        }

        $data = json_decode($rawBody, true);
        if (!\is_array($data) || array_is_list($data) && $data !== []) {
            throw new PaAdviceValidationException('invalid_json', 'The request body must be a JSON object.');
        }

        $personalityId = $data['personalityId'] ?? null;
        if (!\is_string($personalityId) || preg_match('/^[a-z0-9-]{1,60}$/', $personalityId) !== 1) {
            throw new PaAdviceValidationException('invalid_personality', 'personalityId must be a PA slug.');
        }

        $topic = $data['topic'] ?? null;
        if (!\is_string($topic) || !\in_array($topic, self::TOPICS, true)) {
            throw new PaAdviceValidationException('invalid_topic', 'topic must be one of: ' . implode(', ', self::TOPICS) . '.');
        }

        $locale = $data['locale'] ?? 'en';
        if (!\is_string($locale) || preg_match('/^[a-z]{2}(?:-[A-Z]{2})?$/', $locale) !== 1) {
            throw new PaAdviceValidationException('invalid_locale', 'locale must be a language code such as "en".');
        }

        return new PaAdviceRequest(
            personalityId: $personalityId,
            topic: $topic,
            locale: $locale,
            context: self::context($data['context'] ?? [], $topic),
            findings: self::findings($data['findings'] ?? []),
            question: self::question($data['question'] ?? null),
        );
    }

    /**
     * The question the owner tapped (2026-12-02), as the app showed it. Optional: older apps send
     * none and the prompt falls back to the topic label. It is app-authored chip text, but anyone
     * can call the endpoint, so it is treated like `clubName`: markup, quotes and control
     * characters become spaces, whitespace collapses, and it is cut to MAX_QUESTION_CHARS. It
     * reaches the model only as a quoted line in the user turn.
     */
    private static function question(mixed $raw): ?string
    {
        if (!\is_string($raw)) {
            return null;
        }
        $q = trim((string) preg_replace('/[\p{C}<>{}\[\]`"\\\\]+/u', ' ', $raw));
        $q = trim((string) preg_replace('/\s+/u', ' ', $q));

        return $q === '' ? null : mb_substr($q, 0, self::MAX_QUESTION_CHARS);
    }

    /** @return array<string, scalar> */
    private static function context(mixed $raw, string $topic): array
    {
        if (!\is_array($raw)) {
            return [];
        }

        $out = [];

        if (\is_string($raw['clubName'] ?? null)) {
            $name = trim((string) preg_replace('/[\p{C}<>{}\[\]`]+/u', ' ', $raw['clubName']));
            $name = preg_replace('/\s+/u', ' ', $name) ?? '';
            if ($name !== '') {
                $out['clubName'] = mb_substr($name, 0, 60);
            }
        }
        if (\is_int($raw['tier'] ?? null) && $raw['tier'] >= 1 && $raw['tier'] <= 20) {
            $out['tier'] = $raw['tier'];
        }
        if (\is_string($raw['gameDate'] ?? null) && self::isIsoDate($raw['gameDate'])) {
            $out['gameDate'] = $raw['gameDate'];
        }
        if (\is_string($raw['currency'] ?? null) && preg_match('/^[A-Z]{3}$/', $raw['currency']) === 1) {
            $out['currency'] = $raw['currency'];
        }
        if ($topic === 'welcome' && \in_array($raw['timeOfDay'] ?? null, self::TIMES_OF_DAY, true)) {
            $out['timeOfDay'] = $raw['timeOfDay'];
        }

        return $out;
    }

    /** @return list<array{code: string, severity: string, facts: array<string, scalar>}> */
    private static function findings(mixed $raw): array
    {
        if (!\is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $item) {
            if (!\is_array($item)) {
                continue;
            }
            $code = $item['code'] ?? null;
            if (!\is_string($code) || !\in_array($code, self::FINDING_CODES, true)) {
                continue;
            }
            $severity = $item['severity'] ?? 'medium';
            if (!\is_string($severity) || !\in_array($severity, self::SEVERITIES, true)) {
                $severity = 'medium';
            }

            $out[] = ['code' => $code, 'severity' => $severity, 'facts' => self::facts($item['facts'] ?? [])];
        }

        // Highest severity first, then the device's own order, so the cap drops the least urgent.
        $indexed = array_map(null, array_keys($out), $out);
        usort($indexed, static fn (array $a, array $b) => [self::SEVERITY_RANK[$a[1]['severity']], $a[0]] <=> [self::SEVERITY_RANK[$b[1]['severity']], $b[0]]);

        return \array_slice(array_map(static fn (array $pair) => $pair[1], $indexed), 0, self::MAX_FINDINGS);
    }

    /** @return array<string, scalar> */
    private static function facts(mixed $raw): array
    {
        if (!\is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $key => $value) {
            if (\count($out) >= self::MAX_FACTS) {
                break;
            }
            if (!\is_string($key) || preg_match('/^[a-z][A-Za-z0-9]{0,39}$/', $key) !== 1) {
                continue;
            }
            if (\is_int($value) || \is_bool($value)) {
                $out[$key] = $value;
            } elseif (\is_float($value) && is_finite($value)) {
                $out[$key] = round($value, 4);
            } elseif (\is_string($value) && (preg_match('/^[a-z0-9_-]{1,24}$/', $value) === 1 || self::isIsoDate($value))) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    private static function isIsoDate(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
