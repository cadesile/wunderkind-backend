<?php

declare(strict_types=1);

namespace App\Service\Location\CountrySetup;

use App\Entity\Location\CountryProfile;
use App\Enum\Appearance\SkinId;
use App\Enum\Country;
use App\Enum\EconomyLadderAnchoring;
use App\Service\Appearance\SkinWeightProvider;
use App\Repository\Location\CountryProfileRepository;
use App\Service\Ai\AiUnavailableException;
use App\Service\Ai\AnthropicJsonClient;

/**
 * Suggests a new country's league depth, economy scale, ladder anchoring and currency, for the
 * Locations > Create Country form (Courtney, 2026-12-01).
 *
 * SUGGESTS, NEVER WRITES. The answer prefills a form the operator reviews; nothing is stored
 * until they press Create. The same Anthropic client (and key) as every other admin AI caller.
 *
 * CALIBRATED AGAINST THE COUNTRIES ALREADY CONFIGURED, not against an abstract scale. The
 * prompt carries every existing profile's tiers, scale and anchoring, so the model places the
 * new country among them (England 1.0, Spain 0.8, Italy 0.6, Scotland 0.1 at the time of
 * writing) instead of inventing its own idea of what 1.0 means.
 *
 * The scale is returned as a multiplier of the economy BASELINE country, and converted to
 * basis points against the baseline row's own value by the caller, the same normalisation
 * EconomyScaleResolver applies on read.
 */
final class CountrySetupSuggester
{
    private const PROMPT_VERSION = 'country-setup-claude-v3';

    private const MAX_TOKENS = 2_048;

    /** Synchronous admin call; well under the 60s the proxy waits. */
    private const TIMEOUT_SECONDS = 40;

    public function __construct(
        private readonly AnthropicJsonClient $client,
        private readonly CountryProfileRepository $countryProfileRepository,
    ) {}

    public function isConfigured(): bool
    {
        return $this->client->isConfigured();
    }

    public function promptVersion(): string
    {
        return self::PROMPT_VERSION;
    }

    /**
     * @return array{tiers: ?int, scale: ?float, anchoring: ?string, currencyCode: ?string, skinWeights: ?list<int>, rationale: string}
     *
     * @throws AiUnavailableException when unconfigured or the provider cannot be reached
     */
    public function suggest(string $code, string $name): array
    {
        if (!$this->client->isConfigured()) {
            throw new AiUnavailableException('No AI provider is configured. Set LOCATION_ENRICHER_PROVIDER, _MODEL and _API_KEY first.');
        }

        $response = $this->client->sendJson(
            $this->prompt($code, $name),
            self::schema(),
            self::MAX_TOKENS,
            sprintf('country setup for %s', $name),
            self::TIMEOUT_SECONDS,
            AnthropicJsonClient::EFFORT_LOW,
        );

        $d = $response->data;

        $tiers = $d['league_tier_count'] ?? null;
        $tiers = \is_int($tiers) || \is_float($tiers) ? max(1, min(EconomyLadderAnchoring::LADDER_ROWS, (int) round($tiers))) : null;

        $scale = $d['economy_scale'] ?? null;
        $scale = (\is_int($scale) || \is_float($scale)) && $scale > 0 ? round(min(5.0, (float) $scale), 2) : null;

        $anchoring = EconomyLadderAnchoring::tryFrom((string) ($d['ladder_anchoring'] ?? ''));
        if ($anchoring === EconomyLadderAnchoring::CUSTOM) {
            $anchoring = null; // never offered: custom rows are the operator's call
        }

        $currency = $d['currency_code'] ?? null;
        $currency = \is_string($currency) && preg_match('/^[A-Za-z]{3}$/', trim($currency)) === 1 ? strtoupper(trim($currency)) : null;

        $skin = $d['skin_weights'] ?? null;
        try {
            $skin = \is_array($skin) ? CountryProfile::normaliseSkinWeights($skin) : null;
        } catch (\InvalidArgumentException) {
            $skin = null;
        }

        return [
            'skinWeights'  => $skin,
            'tiers'        => $tiers,
            'scale'        => $scale,
            'anchoring'    => $anchoring?->value,
            'currencyCode' => $currency,
            'rationale'    => \is_string($d['rationale'] ?? null) ? trim($d['rationale']) : '',
        ];
    }

    /** @return array<string, mixed> */
    private static function schema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'league_tier_count' => [
                    'type'        => ['integer', 'null'],
                    'description' => 'How many divisions of this country\'s real league pyramid the game should model, 1 to 8.',
                ],
                'economy_scale' => [
                    'type'        => ['number', 'null'],
                    'description' => 'Size of this country\'s football economy as a multiplier of the baseline country (baseline = 1.0), two decimals.',
                ],
                // A PLAIN STRING ENUM, never nullable: the API refuses an enum on a
                // ['string', 'null'] type ("Enum value 'top' does not match declared type",
                // Sentry WUNDERKIND-BACKEND-E, 2026-12-01). Top is the safe default anyway.
                'ladder_anchoring' => [
                    'type'        => 'string',
                    'enum'        => ['top', 'bottom', 'stretch'],
                    'description' => 'Which rows of the eight-row money ladder the tiers read.',
                ],
                'currency_code' => [
                    'type'        => ['string', 'null'],
                    'description' => 'ISO 4217 code of the national currency, e.g. EUR.',
                ],
                'skin_weights' => [
                    'type'        => 'array',
                    'items'       => ['type' => 'integer'],
                    'description' => 'Six whole-number percentages summing to 100, one per skin tone, lightest (s1) first.',
                ],
                'rationale' => [
                    'type'        => 'string',
                    'description' => 'Two or three short sentences explaining the numbers, for the admin reviewing them.',
                ],
            ],
            'required'             => ['league_tier_count', 'economy_scale', 'ladder_anchoring', 'currency_code', 'skin_weights', 'rationale'],
            'additionalProperties' => false,
        ];
    }

    private function prompt(string $code, string $name): string
    {
        $baseline   = $this->countryProfileRepository->findEconomyBaseline();
        $baselineBp = max(1, $baseline?->getEconomyFactorBp() ?? 10000);
        $baseName   = $baseline?->getName() ?? 'England';

        $rows = array_map(
            static fn (CountryProfile $p): string => sprintf(
                '- %s: %d tier(s), scale %.2f, anchoring %s',
                $p->getName(),
                $p->getLeagueTierCount(),
                $p->getEconomyFactorBp() / $baselineBp,
                $p->getEconomyLadderAnchoring()->value,
            ),
            array_values(array_filter(
                $this->countryProfileRepository->findAllOrderedByName(),
                static fn (CountryProfile $p): bool => $p->getCode() !== $code,
            )),
        );
        $known = $rows === [] ? '- (none configured yet)' : implode("\n", $rows);

        $tones = implode(', ', array_map(
            static fn (SkinId $t): string => sprintf('%s %s', $t->value, $t->baseColor()),
            SkinId::cases(),
        ));
        $enum    = Country::tryFrom($code);
        $builtIn = $enum === null ? null : SkinWeightProvider::builtIn($enum);
        $skinRef = $builtIn === null
            ? ''
            : sprintf("\n               The game's current regional default for %s is [%s]; adjust it if it is wrong for this country specifically.", $name, implode(', ', $builtIn));

        return <<<PROMPT
            You are configuring a new country, {$name} (code {$code}), in a football club
            management game. Suggest its league structure and economy settings.

            The baseline country is {$baseName} (scale 1.00). The countries already configured,
            which your answer must sit consistently among:
            {$known}

            Return:

            1. league_tier_count: how many divisions of {$name}'s real pyramid to model, 1 to 8.
               Count the national divisions plus the regional levels with real, established
               clubs. A big footballing nation models 8; a small one fewer.

            2. economy_scale: the size of {$name}'s football economy (club revenues, wages,
               transfer spending, TV money) as a multiplier of {$baseName}'s, which is 1.00.
               This is FOOTBALL money, not GDP. Every money figure in the country is multiplied
               by it.

            3. ladder_anchoring: every money table has eight rows, written for an eight-tier
               pyramid. With fewer tiers, pick which rows the divisions read:
               - top: tier t reads row t, so the top division is paid like {$baseName}'s top
                 division (times the scale). Right for a country with a genuinely rich top flight.
               - bottom: the bottom division reads row 8, so the whole pyramid sits at the
                 poorer end. Right for a small football economy. It already makes the top
                 division much poorer, so pair it with a higher scale than you would with top.
               - stretch: the top reads row 1 and the bottom row 8, spread evenly.
               With 8 tiers all three are the same; answer top.

            4. currency_code: the ISO 4217 code of the national currency.

            5. skin_weights: the skin-tone mix of {$name}'s footballers and football staff
               (today's squads and coaching staff, not a census), as six whole-number
               percentages summing to 100 over the game's six avatar tones, lightest first:
               {$tones}.{$skinRef}

            6. rationale: two or three short sentences for the admin, explaining the numbers.

            Return null for any field you genuinely cannot supply.
            PROMPT;
    }
}
