<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Where a nav tour stop or tournaments tutorial part points (Courtney, 2026-12-07).
 *
 * Tour stops spotlight a menu section (or the ADVANCE button); tutorial parts run on the
 * Tournaments dashboard and on a cup's own screen.
 *
 * Contract with the app: a value it does not know is dropped. Add cases at the end.
 */
enum GuideAnchor: string
{
    case INBOX         = 'inbox';
    case OFFICE        = 'office';
    case STAFF         = 'staff';
    case SQUAD         = 'squad';
    case TRANSFERS     = 'transfers';
    case FINANCES      = 'finances';
    case FACILITIES    = 'facilities';
    case PYRAMID       = 'pyramid';
    case TOURNAMENTS   = 'tournaments';
    case RANKINGS      = 'rankings';
    case ADVANCE       = 'advance';
    case CUP_DASHBOARD = 'cup_dashboard';
    case CUP_LADDER    = 'cup_ladder';
    case CUP_SNAPSHOT  = 'cup_snapshot';
    case CUP_ENTRY     = 'cup_entry';

    public function isTutorial(): bool
    {
        return str_starts_with($this->value, 'cup_');
    }

    public function label(): string
    {
        return match ($this) {
            self::INBOX         => 'Tour: Inbox',
            self::OFFICE        => 'Tour: Office',
            self::STAFF         => 'Tour: Staff',
            self::SQUAD         => 'Tour: Squad',
            self::TRANSFERS     => 'Tour: Transfers',
            self::FINANCES      => 'Tour: Finances',
            self::FACILITIES    => 'Tour: Facilities',
            self::PYRAMID       => 'Tour: Pyramid (and Rankings)',
            self::TOURNAMENTS   => 'Tour: Tournaments (offers SHOW ME HOW)',
            self::RANKINGS      => 'Tour: Rankings',
            self::ADVANCE       => 'Tour: the ADVANCE button',
            self::CUP_DASHBOARD => 'Cup tutorial: Tournaments dashboard',
            self::CUP_LADDER    => 'Cup tutorial: prize ladder (needs an open cup)',
            self::CUP_SNAPSHOT  => 'Cup tutorial: entries are a snapshot',
            self::CUP_ENTRY     => 'Cup tutorial: entering (needs an open cup)',
        };
    }
}
