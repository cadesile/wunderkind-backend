<?php

declare(strict_types=1);

namespace App\Enum\TournamentCard;

/**
 * What a tournament card does. The app ships a name, blurb and default art per case
 * (tcard.effect.<value>.*, card16 CARD_ART_DEFAULTS), so a new case needs an app release.
 *
 * The strength per band lives in TournamentCardRules, not here.
 */
enum CardEffectType: string
{
    case FRESH_LEGS       = 'fresh_legs';
    case TEAM_TALK        = 'team_talk';
    case TOGETHERNESS     = 'togetherness';
    case TACTICAL_EDGE    = 'tactical_edge';
    case GIANT_KILLER     = 'giant_killer';
    case CLEAN_HANDS      = 'clean_hands';
    case SPOT_KICK_ACE    = 'spot_kick_ace';
    case STAR_TURN        = 'star_turn';
    case PRIZE_BOOST      = 'prize_boost';
    case FEE_BACK         = 'fee_back';
    case SCOUT_REPORT     = 'scout_report';
    case CALM_HEADS       = 'calm_heads';
    case TACTICAL_RESET   = 'tactical_reset';
    case CLEAN_SHEET_PACT = 'clean_sheet_pact';

    public function family(): CardFamily
    {
        return match ($this) {
            self::PRIZE_BOOST, self::FEE_BACK => CardFamily::MONEY,
            self::SCOUT_REPORT, self::CALM_HEADS, self::TACTICAL_RESET, self::CLEAN_SHEET_PACT => CardFamily::COUNTER,
            default => CardFamily::BOOST,
        };
    }

    public function label(): string
    {
        return ucwords(str_replace('_', ' ', $this->value));
    }
}
