<?php

declare(strict_types=1);

namespace App\Service\TournamentCard;

use App\Enum\Appearance\KitColor;

/**
 * The card16 sprite config (wunderkind-app src/components/card-sprite/card16.ts): six keys,
 * {motif, frame, backdrop, accent, colour, ground}, stored verbatim on a card definition or a
 * pack band and drawn by the app's CardArt and the admin compositor.
 *
 * The option lists must match card16's CARD_MOTIFS / CARD_FRAMES / CARD_BACKDROPS /
 * CARD_ACCENTS (CardArtOptionParityTest reads the compositor bundle to check).
 *
 * validate() keeps known keys, checks every value, and returns only what was valid: a stored
 * config may be PARTIAL, because the app lays it over the card's own default picture.
 */
final class CardArt
{
    public const MOTIFS = [
        'bolt', 'megaphone', 'heart', 'board', 'swords', 'hand', 'ball', 'star',
        'coins', 'ticket', 'magnifier', 'snowflake', 'eraser', 'shield', 'trophy', 'boot', 'cards',
    ];
    public const FRAMES    = ['none', 'tile', 'disc', 'diamond', 'badge'];
    public const BACKDROPS = ['plain', 'rays', 'rings', 'stripes', 'checker', 'dots', 'spotlight'];
    public const ACCENTS   = ['none', 'shadow', 'glow', 'spark', 'speed'];

    /** @return array<string, list<string>> */
    public static function options(): array
    {
        return ['motif' => self::MOTIFS, 'frame' => self::FRAMES, 'backdrop' => self::BACKDROPS, 'accent' => self::ACCENTS];
    }

    /**
     * @param array<string, mixed>|null $input
     * @return array<string, string>|null null when nothing valid is left (the default picture shows)
     */
    public static function validate(?array $input): ?array
    {
        if ($input === null) {
            return null;
        }

        $out = [];
        foreach (self::options() as $key => $allowed) {
            if (isset($input[$key]) && is_string($input[$key]) && in_array($input[$key], $allowed, true)) {
                $out[$key] = $input[$key];
            }
        }
        foreach (['colour', 'ground'] as $key) {
            if (isset($input[$key]) && is_string($input[$key]) && preg_match('/^#[0-9a-fA-F]{6}$/', $input[$key]) === 1) {
                $out[$key] = strtolower($input[$key]);
            }
        }

        return $out === [] ? null : $out;
    }

    /** @return array<string, string> label => hex, the shared 12-colour kit palette */
    public static function colourChoices(): array
    {
        $out = [];
        foreach (KitColor::cases() as $case) {
            $out[ucwords(strtolower(str_replace('_', ' ', $case->name)))] = strtolower($case->value);
        }

        return $out;
    }
}
