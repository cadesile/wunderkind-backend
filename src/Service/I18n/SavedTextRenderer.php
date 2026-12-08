<?php

declare(strict_types=1);

namespace App\Service\I18n;

use App\Repository\LanguageRepository;
use App\Repository\TranslationRepository;

/**
 * Draws the app's SAVED-text tokens as English, for text that arrived in a sync payload
 * and is shown on the web (the homepage telemetry feed first of all).
 *
 * The app stores some text as a token, not as words, so it can be redrawn in whatever
 * language and currency is active when it is shown (wunderkind-app src/i18n/savedText.ts
 * and src/utils/moneyText.ts). Two shapes:
 *
 *   ⟦t:excursion.summary.morale|{"delta":"+4","attendees":43}⟧   catalogue key + values
 *   ⟦mw120000⟧                                                   GBP pence, style w/c/d/s
 *
 * A token value may itself hold tokens (escaped inside the JSON), so values are expanded
 * first, up to MAX_DEPTH levels, exactly as the app does. Keys resolve against the same
 * translation catalogue the app downloads (GET /api/translations/{code}), in English,
 * banded references included. The catalogue rows are imported by hand from the app's
 * locales/en/translations.json, so they can lag the app; a copy of that file ships here
 * (config/i18n/app-en-translations.json) as the base, and the database rows win on top.
 * Refresh the copy when the app adds saved-text keys.
 *
 * Unknown keys never leak a raw token to the page: the token is replaced by its own text
 * values (e.g. an excursion title), or by nothing when it has none. A token that does not
 * parse (cut or malformed) is dropped the same way, from its opening bracket onwards only
 * when nothing after it can be read.
 */
class SavedTextRenderer
{
    private const OPEN      = '⟦';
    private const CLOSE     = '⟧';
    private const MAX_DEPTH = 4;

    /** @var array{entries: array<string, string>, lower: array<string, string>, banded: array<string, array<string, string>>}|null */
    private ?array $catalogue = null;

    public const BUNDLED_CATALOGUE = '/config/i18n/app-en-translations.json';

    public function __construct(
        private readonly ?TranslationRepository $translationRepository = null,
        private readonly ?LanguageRepository $languageRepository = null,
        private readonly ?string $projectDir = null,
    ) {}

    /** Does this text hold any token at all? Cheap check before any work. */
    public static function hasTokens(?string $text): bool
    {
        return $text !== null && str_contains($text, self::OPEN);
    }

    public function render(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }
        if (!self::hasTokens($text)) {
            return $text;
        }

        return self::tidy(self::renderMoney($this->expand($text, 0)));
    }

    /**
     * Same, with an explicit catalogue (tests, and callers that already hold one).
     *
     * @param array<string, string>                $entries
     * @param array<string, array<string, string>> $banded
     */
    public static function renderWith(?string $text, array $entries, array $banded = []): string
    {
        $renderer            = new self();
        $renderer->catalogue = self::indexCatalogue($entries, $banded);

        return $renderer->render($text);
    }

    private function expand(string $text, int $depth): string
    {
        if ($depth > self::MAX_DEPTH || stripos($text, self::OPEN . 't:') === false) {
            return $text;
        }

        $out = '';
        $i   = 0;
        $len = strlen($text);
        while ($i < $len) {
            $at = stripos($text, self::OPEN . 't:', $i);
            if ($at === false) {
                $out .= substr($text, $i);
                break;
            }
            $out   .= substr($text, $i, $at - $i);
            $parsed = self::parseAt($text, $at);
            if ($parsed === null) {
                // Malformed or cut: never show the raw token. Skip to its closing bracket,
                // or drop the rest of the line when there is none (text cut mid-token).
                $close = strpos($text, self::CLOSE, $at);
                if ($close === false) {
                    break;
                }
                $i = $close + strlen(self::CLOSE);
                continue;
            }
            $out .= $this->resolve($parsed, $depth);
            $i    = $parsed['end'];
        }

        return $out;
    }

    /**
     * @param array{key: string, tokens: array<string, mixed>, end: int, upper: bool} $parsed
     */
    private function resolve(array $parsed, int $depth): string
    {
        $values = [];
        foreach ($parsed['tokens'] as $name => $value) {
            $values[(string) $name] = is_string($value) ? $this->expand($value, $depth + 1) : $value;
        }

        $template = $this->templateFor($parsed['key']);
        if ($template === null) {
            $out = self::fallback($values);
        } else {
            [$key, $tpl] = $template;
            $banded = $this->catalogue()['banded'][$key] ?? [];
            foreach ($banded as $token => $family) {
                $selector = $values[$token] ?? null;
                $nested   = $selector !== null && $selector !== '' ? $family . '.' . $selector : $family;
                $found    = $this->templateFor((string) $nested);
                if ($found !== null) {
                    $values[$token] = self::interpolate($found[1], $values);
                }
            }
            $out = self::interpolate($tpl, $values);
        }

        return $parsed['upper'] ? mb_strtoupper($out) : $out;
    }

    /** @return array{0: string, 1: string}|null [real key, template] */
    private function templateFor(string $key): ?array
    {
        $catalogue = $this->catalogue();
        if (isset($catalogue['entries'][$key])) {
            return [$key, $catalogue['entries'][$key]];
        }
        $real = $catalogue['lower'][strtolower($key)] ?? null;

        return $real !== null ? [$real, $catalogue['entries'][$real]] : null;
    }

    /** @param array<string, mixed> $values */
    private static function interpolate(string $template, array $values): string
    {
        $lower = [];
        foreach ($values as $name => $value) {
            $lower[strtolower((string) $name)] = $value;
        }

        return (string) preg_replace_callback('/\{(\w+)\}/', static function (array $m) use ($values, $lower): string {
            if (array_key_exists($m[1], $values)) {
                return self::scalar($values[$m[1]]);
            }
            if (array_key_exists(strtolower($m[1]), $lower)) {
                return self::scalar($lower[strtolower($m[1])]);
            }

            return $m[0];
        }, $template);
    }

    /** An unknown key: show the words it carried (a title, a name), never the token. */
    private static function fallback(array $values): string
    {
        $parts = [];
        foreach ($values as $value) {
            if (is_string($value) && trim($value) !== '' && !is_numeric($value)) {
                $parts[] = trim($value);
            }
        }

        return implode(' · ', $parts);
    }

    private static function scalar(mixed $value): string
    {
        return match (true) {
            $value === null       => '',
            is_bool($value)       => $value ? 'true' : 'false',
            is_float($value)      => rtrim(rtrim(sprintf('%.10F', $value), '0'), '.'),
            is_scalar($value)     => (string) $value,
            default               => '',
        };
    }

    /**
     * Parses the token that starts at byte offset $start (`⟦t:`), or null when malformed.
     * The JSON object is walked brace by brace outside strings, since values may hold ⟧.
     *
     * @return array{key: string, tokens: array<string, mixed>, end: int, upper: bool}|null
     */
    private static function parseAt(string $text, int $start): ?array
    {
        $len   = strlen($text);
        $i     = $start + strlen(self::OPEN);
        $upper = $text[$i] === 'T';
        $i += 2; // "t:"

        $keyStart = $i;
        while ($i < $len && preg_match('/[A-Za-z0-9_.\-]/', $text[$i]) === 1) {
            $i++;
        }
        $key = substr($text, $keyStart, $i - $keyStart);
        if ($key === '') {
            return null;
        }
        if (substr($text, $i, strlen(self::CLOSE)) === self::CLOSE) {
            return ['key' => $key, 'tokens' => [], 'end' => $i + strlen(self::CLOSE), 'upper' => $upper];
        }
        if (($text[$i] ?? '') !== '|' || ($text[$i + 1] ?? '') !== '{') {
            return null;
        }

        $jsonStart = $i + 1;
        $depth     = 0;
        $inString  = false;
        for ($i = $jsonStart; $i < $len; $i++) {
            $c = $text[$i];
            if ($inString) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === '"') {
                    $inString = false;
                }
                continue;
            }
            if ($c === '"') {
                $inString = true;
            } elseif ($c === '{') {
                $depth++;
            } elseif ($c === '}') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            }
        }
        if ($depth !== 0 || substr($text, $i + 1, strlen(self::CLOSE)) !== self::CLOSE) {
            return null;
        }

        $json   = substr($text, $jsonStart, $i - $jsonStart + 1);
        $tokens = json_decode($json, true);
        if (!is_array($tokens)) {
            // Upper-cased text also upper-cases escapes (\n → \N); put them back.
            $tokens = json_decode((string) preg_replace_callback('/\\\\([A-Z])/', static fn (array $m): string => '\\' . strtolower($m[1]), $json), true);
        }
        if (!is_array($tokens) || array_is_list($tokens) && $tokens !== []) {
            return null;
        }

        return ['key' => $key, 'tokens' => $tokens, 'end' => $i + 1 + strlen(self::CLOSE), 'upper' => $upper];
    }

    /** Money tokens in GBP, matching the app's renderMoney() styles. */
    private static function renderMoney(string $text): string
    {
        return (string) preg_replace_callback('/⟦m([wcds])(-?\d+)⟧/iu', static function (array $m): string {
            $pence = (int) $m[2];
            $units = abs($pence) / 100;
            $body  = match (strtolower($m[1])) {
                'd'     => number_format($units, 2),
                'c'     => match (true) {
                    $units >= 1_000_000 => sprintf('%.1f', $units / 1_000_000) . 'M',
                    $units >= 1_000     => sprintf('%.1f', $units / 1_000) . 'k',
                    default             => number_format(round($units)),
                },
                's'     => match (true) {
                    round($units) >= 1_000_000 => (fmod(round($units) / 1_000_000, 1.0) === 0.0
                        ? sprintf('%d', round($units) / 1_000_000) : sprintf('%.1f', round($units) / 1_000_000)) . 'm',
                    round($units) >= 1_000     => round(round($units) / 1_000) . 'k',
                    default                    => number_format(round($units)),
                },
                default => number_format(round($units)),
            };

            return ($pence < 0 ? '-' : '') . '£' . $body;
        }, $text);
    }

    /** Fallbacks can leave doubled spaces or a space before punctuation. */
    private static function tidy(string $text): string
    {
        $text = (string) preg_replace('/[ \t]{2,}/', ' ', $text);
        $text = (string) preg_replace('/\s+([.,;:!?])/', '$1', $text);

        return trim($text);
    }

    /** @return array{entries: array<string, string>, lower: array<string, string>, banded: array<string, array<string, string>>} */
    private function catalogue(): array
    {
        if ($this->catalogue !== null) {
            return $this->catalogue;
        }

        [$entries, $banded] = $this->bundledCatalogue();

        try {
            $english = $this->languageRepository?->findByCode('en') ?? $this->languageRepository?->findDefault();
            if ($english !== null && $this->translationRepository !== null) {
                $db      = $this->translationRepository->getGenericCatalogueForLanguage($english, $english);
                $entries = array_merge($entries, array_filter($db['entries'], static fn ($v): bool => is_string($v) && $v !== ''));
                $banded  = array_merge($banded, $db['bandedReferences']);
            }
        } catch (\Throwable) {
            // The bundled copy alone still draws every line; never fail a feed refresh over it.
        }

        return $this->catalogue = self::indexCatalogue($entries, $banded);
    }

    /** @return array{0: array<string, string>, 1: array<string, array<string, string>>} */
    private function bundledCatalogue(): array
    {
        $path = ($this->projectDir ?? dirname(__DIR__, 3)) . self::BUNDLED_CATALOGUE;
        $raw  = is_file($path) ? file_get_contents($path) : false;
        $data = $raw !== false ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            return [[], []];
        }

        return [
            is_array($data['entries'] ?? null) ? $data['entries'] : [],
            is_array($data['_meta']['bandedReferences'] ?? null) ? $data['_meta']['bandedReferences'] : [],
        ];
    }

    /**
     * @param array<string, string>                $entries
     * @param array<string, array<string, string>> $banded
     * @return array{entries: array<string, string>, lower: array<string, string>, banded: array<string, array<string, string>>}
     */
    private static function indexCatalogue(array $entries, array $banded): array
    {
        $entries = array_filter($entries, static fn ($v): bool => is_string($v) && $v !== '');
        $lower   = [];
        foreach (array_keys($entries) as $key) {
            $lower[strtolower((string) $key)] = (string) $key;
        }

        return ['entries' => $entries, 'lower' => $lower, 'banded' => $banded];
    }
}
