<?php

declare(strict_types=1);

namespace App\Service\CountryContent;

use App\Service\Ai\AiUnavailableException;
use App\Service\Ai\AnthropicJsonClient;
use App\Service\LatinScript;

/**
 * Turns names stored in another script into the Latin alphabet.
 *
 * Used once, to repair countries created before the Latin-only rule (2026-12-02): China and
 * Egypt came back from the AI in Chinese characters and Arabic. Renaming would lose identity,
 * so every stored value is romanised in place instead: "南京 上港" becomes "Nanjing Shanggang".
 *
 * THE AI FIRST, ICU AS THE FLOOR. The model knows that 上港 is the football club spelled
 * "Shanggang" and that الأهلي is "Al Ahly"; ICU's Any-Latin only knows the letters, and gives
 * "nan jing" and "ạlạ̉hly". So ICU is used only for what the model did not return, and the
 * result says which one supplied each value.
 *
 * Every answer is held to the same rule the validators use (LatinScript), and a stadium
 * template keeps exactly one %s or the answer is refused — that string goes to sprintf().
 */
final class Romaniser
{
    private const BATCH = 120;

    private const MAX_TOKENS = 16_000;

    public function __construct(private readonly AnthropicJsonClient $client) {}

    public function aiAvailable(): bool
    {
        return $this->client->isConfigured();
    }

    /**
     * @param list<string> $values unique values, any script
     *
     * @return array<string, array{latin: string, source: string}> keyed by the original value
     */
    public function romanise(string $countryName, array $values, bool $useAi = true): array
    {
        $out     = [];
        $pending = array_values(array_unique(array_filter($values, static fn (string $v): bool => !LatinScript::isLatin($v))));

        if ($useAi && $this->client->isConfigured()) {
            foreach (array_chunk($pending, self::BATCH) as $batch) {
                foreach ($this->askAi($countryName, $batch) as $original => $latin) {
                    $out[$original] = ['latin' => $latin, 'source' => 'ai'];
                }
            }
        }

        foreach ($pending as $value) {
            if (isset($out[$value])) {
                continue;
            }

            $latin = self::icu($value);

            if ($latin !== null) {
                $out[$value] = ['latin' => $latin, 'source' => 'icu'];
            }
        }

        return $out;
    }

    /** Is $latin an acceptable romanisation of $original? */
    public static function acceptable(string $original, string $latin): bool
    {
        $latin = trim($latin);

        return $latin !== ''
            && LatinScript::isLatin($latin)
            && mb_strlen($latin) <= 100
            && substr_count($original, '%s') === substr_count($latin, '%s')
            && substr_count($latin, '%') === substr_count($original, '%');
    }

    /** ICU's letter-by-letter romanisation, title-cased. Null when it cannot produce Latin. */
    public static function icu(string $value): ?string
    {
        if (!class_exists(\Transliterator::class)) {
            return null;
        }

        $t = \Transliterator::create('Any-Latin; Latin-ASCII');

        if ($t === null) {
            return null;
        }

        $latin = $t->transliterate($value);

        if (!\is_string($latin)) {
            return null;
        }

        // Keep %s exactly as it was; title-case the words around it.
        $latin = preg_replace("/['ʼʻ`]/u", '', $latin) ?? $latin;
        $latin = preg_replace('/\s+/u', ' ', trim($latin)) ?? $latin;
        $latin = preg_replace_callback(
            '/(?<![%\p{L}])(\p{Ll})/u',
            static fn (array $m): string => mb_strtoupper($m[1]),
            $latin,
        ) ?? $latin;

        return self::acceptable($value, $latin) ? $latin : null;
    }

    /**
     * @param list<string> $batch
     *
     * @return array<string, string>
     */
    private function askAi(string $countryName, array $batch): array
    {
        $listed = implode("\n", array_map(
            static fn (int $i, string $v): string => sprintf('%d. %s', $i, $v),
            array_keys($batch),
            $batch,
        ));

        $prompt = <<<PROMPT
            These names come from a football management game set in {$countryName}. They are
            stored in the local script and must be rewritten in the Latin alphabet.

            They are a mix of town and region names, club names (a town joined to a club word),
            club-name words on their own, stadium-name templates, and people's first names and
            surnames.

            For each entry give the romanisation football media in English would use:
            - Chinese: Pinyin without tone marks, syllables of one word joined, words capitalised
              ("南京" -> "Nanjing", "上港" -> "Shanggang", "南京 上港" -> "Nanjing Shanggang").
            - Arabic: the usual English-press spelling ("الأهلي" -> "Al Ahly", "الزمالك" ->
              "Zamalek", "محمد" -> "Mohamed", "الإسكندرية" -> "Alexandria").
            - Other scripts: the standard romanisation used on English-language maps and
              squad lists.
            - Well-known places and clubs take their established English spelling.
            - Keep the structure: the same words in the same order. Do not translate a word into
              English unless that is how it is normally written (Stadium for 体育场 is fine).
            - A stadium template contains %s where the town name goes. Keep %s exactly once and
              add no other percent sign ("%s体育场" -> "%s Stadium", "استاد %s" -> "Stad %s").
            - Latin letters only. Accents are allowed; no other script may remain.

            Return one item per entry, with its number.

            {$listed}
            PROMPT;

        $schema = [
            'type'       => 'object',
            'properties' => [
                'items' => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'properties' => [
                            'n'     => ['type' => 'integer'],
                            'latin' => ['type' => 'string'],
                        ],
                        'required'             => ['n', 'latin'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required'             => ['items'],
            'additionalProperties' => false,
        ];

        try {
            $response = $this->client->sendJson(
                $prompt,
                $schema,
                self::MAX_TOKENS,
                sprintf('romanising %d names for %s', \count($batch), $countryName),
                180,
                AnthropicJsonClient::EFFORT_LOW,
            );
        } catch (AiUnavailableException) {
            return [];
        }

        $out = [];

        foreach ((array) ($response->data['items'] ?? []) as $item) {
            $n     = \is_array($item) ? ($item['n'] ?? null) : null;
            $latin = \is_array($item) && \is_string($item['latin'] ?? null) ? trim($item['latin']) : '';

            if (!\is_int($n) || !isset($batch[$n])) {
                continue;
            }

            if (self::acceptable($batch[$n], $latin)) {
                $out[$batch[$n]] = $latin;
            }
        }

        return $out;
    }
}
