<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * The app screen a "screen tip" belongs to (Courtney, 2026-12-16). A tip with the trigger
 * "When a screen opens" pops up, voiced by the owner's PA, each time the player opens that screen
 * (once per app session) until they press DON'T SHOW AGAIN. The dismissal is stored on the
 * owner's account (User::$dismissedTips), so it holds across saves and devices.
 *
 * The values are a contract with the app: each one is wired to a screen there. A value the app
 * does not know is never shown. Add new cases at the end; never rename one.
 */
enum FeatureTipScreen: string
{
    /** Game hub › CARDS (MY CARDS / SHOP). */
    case TOURNAMENT_CARDS = 'tournament_cards';

    /** A key staff member's profile › TALK tab (Manager, DoF, Facility Manager, Chairman). */
    case STAFF_TALK = 'staff_talk';

    /** A player's profile › SCOUT tab, when the Scout's Report card is on it. */
    case PLAYER_SCOUT = 'player_scout';

    public function label(): string
    {
        return match ($this) {
            self::TOURNAMENT_CARDS => 'Tournament cards (hub CARDS tab, My cards + Shop)',
            self::STAFF_TALK       => 'Key staff TALK tab (making requests of key staff)',
            self::PLAYER_SCOUT     => 'Player profile SCOUT tab (manager\'s opinion and Scout\'s Report)',
        };
    }
}
