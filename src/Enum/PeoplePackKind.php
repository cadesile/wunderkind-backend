<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * The two kinds of pre-built people pack (Courtney, 2026-12-04): youth intake prospects and
 * hire-market staff (coaches, scouts and agents). See CountryPeoplePack.
 */
enum PeoplePackKind: string
{
    case YOUTH = 'youth';
    case STAFF = 'staff';
}
