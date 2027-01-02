<?php

declare(strict_types=1);

namespace App\Service\PublicDirectory;

use App\Entity\Club;
use App\Entity\Competition\CompetitionEntrant;
use App\Entity\MatchResult;
use App\Entity\PlayerCareerStat;
use App\Entity\User;
use App\Enum\Competition\CompetitionEntrantStatus;
use App\Enum\Country;
use App\Enum\UserLedgerEntryType;
use App\Repository\ClubRepository;
use App\Repository\LeagueRepository;
use App\Repository\Location\PlotClaimRepository;
use App\Repository\MatchResultRepository;
use App\Repository\SeasonRecordRepository;
use App\Service\Facility\FacilityConfigBuilder;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The public owners directory on the website: the Owners hub (/owners), one owner's profile
 * (/owners/{id}/{slug}) and one club's page (/clubs/{id}/{slug}). Courtney, 2026-12-18, thread
 * "Build owner profiles and club sharing".
 *
 * WHO IS LISTED. Owners holding at least one CURRENT club: not a spoof club (competition
 * filler), not liquidated, not a spoof account. Courtney's rule: current clubs only. An inactive
 * club loses its plot and is deleted, so it drops off by itself; nothing here keeps history of
 * sold or deleted clubs. NPC clubs have no pages (they stay on the home page map only).
 *
 * WHAT IS PUBLIC. The same fields the Rich List and Club Spotlight already show: the in-game
 * owner name ('Anonymous' when unset), nationality, avatar, dividends drawn, plots (town and
 * country), and the club's synced identity, league, season records, results, facilities, fans,
 * player career stats and cups. NEVER an email, a club balance, wages or any ledger row other
 * than the dividends total. All finance is calculated on the device; this only reads what
 * already sits in the database.
 *
 * Every read sits behind a 10-minute cache (the OwnedPlotsMapService / OwnerSpotlightService
 * pattern), keyed per page for the detail pages, so a shared link that goes viral costs one
 * build per 10 minutes, not one per visitor.
 */
class PublicDirectoryService
{
    public const TTL = 600;

    private const LIST_CACHE_KEY = 'public_directory_owners_v1';

    /** Most recent results on a club page. */
    private const RECENT_RESULTS = 6;

    /** Players listed on a club page (by appearances for the club). */
    private const PLAYERS_LIMIT = 15;

    /** Cups listed on a club page, newest first. */
    private const CUPS_LIMIT = 12;

    public function __construct(
        private readonly Connection $connection,
        private readonly CacheInterface $cache,
        private readonly EntityManagerInterface $em,
        private readonly ClubRepository $clubRepository,
        private readonly LeagueRepository $leagueRepository,
        private readonly SeasonRecordRepository $seasonRecordRepository,
        private readonly MatchResultRepository $matchResultRepository,
        private readonly PlotClaimRepository $plotClaimRepository,
        private readonly FacilityConfigBuilder $facilityConfigBuilder,
    ) {}

    /**
     * Every listed owner with their current clubs. Filtering, sorting and paging happen on the
     * cached list in PHP: the list is a few thousand small rows at most, and one cached build
     * serves every filter combination.
     *
     * @return list<array<string, mixed>>
     */
    public function getOwners(): array
    {
        return $this->cache->get(self::LIST_CACHE_KEY, function (ItemInterface $item): array {
            $item->expiresAfter(self::TTL);

            return $this->buildOwners();
        });
    }

    /**
     * One page of the hub.
     *
     * @return array{owners: list<array<string, mixed>>, total: int, page: int, pages: int,
     *     countries: list<array{code: string, label: string, count: int}>,
     *     totals: array{owners: int, clubs: int, countries: int}}
     */
    public function search(?string $query, ?string $country, string $sort, int $page, int $perPage): array
    {
        $all = $this->getOwners();

        // Country chips: one per country with a listed club, busiest first. Counted before the
        // filters so the chips do not vanish as soon as one is picked.
        $countryCounts = [];
        $clubCount     = 0;
        foreach ($all as $owner) {
            $seen = [];
            foreach ($owner['clubs'] as $club) {
                $clubCount++;
                if ($club['countryCode'] !== null && !isset($seen[$club['countryCode']])) {
                    $seen[$club['countryCode']] = true;
                    $countryCounts[$club['countryCode']] = ($countryCounts[$club['countryCode']] ?? 0) + 1;
                }
            }
        }
        arsort($countryCounts);
        $countries = [];
        foreach ($countryCounts as $code => $count) {
            $countries[] = ['code' => (string) $code, 'label' => Country::tryFrom((string) $code)?->label() ?? (string) $code, 'count' => $count];
        }

        $owners = $all;

        if ($country !== null && $country !== '') {
            $owners = array_values(array_filter(
                $owners,
                static fn (array $o): bool => in_array($country, array_column($o['clubs'], 'countryCode'), true),
            ));
        }

        $needle = $query !== null ? mb_strtolower(trim($query)) : '';
        if ($needle !== '') {
            $owners = array_values(array_filter($owners, static function (array $o) use ($needle): bool {
                if (str_contains(mb_strtolower($o['name']), $needle)) {
                    return true;
                }
                foreach ($o['clubs'] as $club) {
                    if (str_contains(mb_strtolower($club['name']), $needle)) {
                        return true;
                    }
                }

                return false;
            }));
        }

        usort($owners, self::sorter($sort));

        $total = count($owners);
        $pages = max(1, (int) ceil($total / $perPage));
        $page  = max(1, min($page, $pages));

        return [
            'owners'    => array_slice($owners, ($page - 1) * $perPage, $perPage),
            'total'     => $total,
            'page'      => $page,
            'pages'     => $pages,
            'countries' => $countries,
            'totals'    => ['owners' => count($all), 'clubs' => $clubCount, 'countries' => count($countries)],
        ];
    }

    /** The sort keys the hub offers, in the order its buttons show them. */
    public const SORTS = [
        'drawn'  => 'Dividends drawn',
        'newest' => 'Newest owners',
        'fans'   => 'Most fans',
        'name'   => 'Name A–Z',
    ];

    /** @return callable(array, array): int */
    private static function sorter(string $sort): callable
    {
        return match ($sort) {
            'newest' => static fn (array $a, array $b): int => [$b['sinceTs'], $a['name']] <=> [$a['sinceTs'], $b['name']],
            'fans'   => static fn (array $a, array $b): int => [$b['fans'], $a['name']] <=> [$a['fans'], $b['name']],
            'name'   => static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']),
            default  => static fn (array $a, array $b): int => [$b['drawnPence'], $b['fans'], $a['name']] <=> [$a['drawnPence'], $a['fans'], $b['name']],
        };
    }

    /**
     * One owner's profile, or null when the id is unknown, the account is a spoof, or the owner
     * holds no current club (the page then 404s, as the hub does not list them either).
     *
     * @return array<string, mixed>|null
     */
    public function getOwner(string $userId): ?array
    {
        if (!Uuid::isValid($userId)) {
            return null;
        }

        return $this->cache->get('public_directory_owner_v2_' . $userId, function (ItemInterface $item) use ($userId): ?array {
            $item->expiresAfter(self::TTL);

            return $this->buildOwner($userId);
        });
    }

    /**
     * One club's page, or null when the club is unknown, a spoof, liquidated, or its owner is
     * a spoof account.
     *
     * @return array<string, mixed>|null
     */
    public function getClub(string $clubId): ?array
    {
        if (!Uuid::isValid($clubId)) {
            return null;
        }

        return $this->cache->get('public_directory_club_v1_' . $clubId, function (ItemInterface $item) use ($clubId): ?array {
            $item->expiresAfter(self::TTL);

            return $this->buildClub($clubId);
        });
    }

    /**
     * The clubs among $clubIds that have a public page (same rule as getClub()), for linking
     * the homepage's boards. Those draw frozen copies, so an id may belong to a club that is
     * gone, or not be a uuid at all; such ids are left out. One query, uncached.
     *
     * @param list<mixed> $clubIds
     *
     * @return array<string, array{id: string, name: string, ownerId: string, ownerName: string}> keyed by club id
     */
    public function clubLinks(array $clubIds): array
    {
        $ids = array_values(array_unique(array_filter(
            $clubIds,
            static fn (mixed $id): bool => is_string($id) && Uuid::isValid($id, Uuid::FORMAT_RFC_4122),
        )));
        if ($ids === []) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT c.id, c.name, u.id AS owner_id, u.name AS owner_name
               FROM club c
               JOIN "user" u ON u.id = c.user_id
              WHERE c.id IN (:ids)
                AND c.is_spoof = false
                AND c.liquidated_at IS NULL
                AND u.email NOT LIKE :spoof',
            ['ids' => $ids, 'spoof' => '%' . User::SPOOF_EMAIL_DOMAIN],
            ['ids' => ArrayParameterType::STRING],
        );

        $links = [];
        foreach ($rows as $row) {
            $links[(string) $row['id']] = [
                'id'        => (string) $row['id'],
                'name'      => (string) $row['name'],
                'ownerId'   => (string) $row['owner_id'],
                'ownerName' => self::ownerName($row['owner_name']),
            ];
        }

        return $links;
    }

    // ── Builders ────────────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    private function buildOwners(): array
    {
        $clubRows = $this->connection->fetchAllAssociative(
            'SELECT c.id, c.user_id, c.name, c.country, c.fan_count, c.current_season,
                    c.home_kit_config, c.away_kit_config, c.badge_config,
                    l.name AS league_name, l.tier AS league_tier
               FROM club c
               JOIN "user" u ON u.id = c.user_id
               LEFT JOIN league l ON l.id = c.current_league_id
              WHERE c.is_spoof = false
                AND c.liquidated_at IS NULL
                AND u.email NOT LIKE :spoof
              ORDER BY c.created_at ASC',
            ['spoof' => '%' . User::SPOOF_EMAIL_DOMAIN],
        );

        if ($clubRows === []) {
            return [];
        }

        $clubsByUser = [];
        foreach ($clubRows as $row) {
            $clubsByUser[(string) $row['user_id']][] = $this->presentClubRow($row);
        }

        $userRows = $this->connection->fetchAllAssociative(
            'SELECT u.id, u.name, u.nationality, u.appearance, u.created_at
               FROM "user" u
              WHERE u.id IN (:ids)',
            ['ids' => array_keys($clubsByUser)],
            ['ids' => \Doctrine\DBAL\ArrayParameterType::STRING],
        );

        $drawn = $this->dividendsByUser(array_keys($clubsByUser));

        $owners = [];
        foreach ($userRows as $row) {
            $id    = (string) $row['id'];
            $clubs = $clubsByUser[$id] ?? [];
            $since = new \DateTimeImmutable((string) $row['created_at']);

            $owners[] = [
                'id'          => $id,
                'name'        => self::ownerName($row['name']),
                'nationality' => $row['nationality'],
                'countryCode' => self::countryCodeForNationality($row['nationality']),
                'appearance'  => self::decodeJson($row['appearance']),
                'since'       => $since,
                'sinceTs'     => $since->getTimestamp(),
                'drawnPence'  => $drawn[$id] ?? 0,
                'fans'        => array_sum(array_column($clubs, 'fans')),
                'clubs'       => $clubs,
            ];
        }

        return $owners;
    }

    /** @return array<string, mixed>|null */
    private function buildOwner(string $userId): ?array
    {
        $user = $this->em->getRepository(User::class)->find($userId);
        if (!$user instanceof User || User::isSpoofEmail($user->getEmail())) {
            return null;
        }

        $clubs = array_values(array_filter(
            $this->clubRepository->findByUserIds([$userId]),
            static fn (Club $c): bool => !$c->isLiquidated(),
        ));
        if ($clubs === []) {
            return null;
        }

        $clubCards = [];
        $titles    = [];
        $cups      = [];
        foreach ($clubs as $club) {
            $card = $this->presentClub($club);
            $card['thisSeason'] = $this->seasonSoFar($club);
            $clubCards[] = $card;

            foreach ($this->titlesFor($club) as $t) {
                $titles[] = $t + ['clubName' => $club->getName()];
            }
            foreach ($this->cupsFor($club, true) as $cup) {
                $cups[] = $cup + ['clubName' => $club->getName()];
            }
        }

        $plots = [];
        foreach ($this->plotClaimRepository->findActiveForUserIds([$userId]) as $claim) {
            $location = $claim->getLocation();
            $plots[]  = [
                'town'         => $location->getTown(),
                'region'       => $location->getRegion(),
                'countryCode'  => $location->getCountryCode(),
                'countryLabel' => Country::tryFrom($location->getCountryCode())?->label(),
                'clubName'     => $claim->getClub()?->getName(),
            ];
        }

        $id = (string) $user->getId();

        // The ground on the share image: the best supported club's.
        $mainClub = array_reduce($clubs, static fn (?Club $best, Club $c): Club => $best === null || $c->getFanCount() > $best->getFanCount() ? $c : $best);

        return [
            'id'          => $id,
            'name'        => self::ownerName($user->getName()),
            'nationality' => $user->getNationality(),
            'countryCode' => self::countryCodeForNationality($user->getNationality()),
            'appearance'  => $user->getAppearance(),
            'since'       => $user->getCreatedAt(),
            'drawnPence'  => $this->dividendsByUser([$id])[$id] ?? 0,
            'clubs'       => $clubCards,
            'plots'       => $plots,
            'titles'      => $titles,
            'cupWins'     => $cups,
            'trophyCount' => array_sum(array_column($titles, 'titles')) + count($cups),
            'cardCount'   => $this->cardCount($id),
            'stadiumConfig' => $this->facilityConfigBuilder->buildStadium(
                $mainClub,
                $this->matchResultRepository->findRecentByClub($mainClub, self::RECENT_RESULTS),
            ),
        ];
    }

    /** @return array<string, mixed>|null */
    private function buildClub(string $clubId): ?array
    {
        $club = $this->clubRepository->find($clubId);
        if (!$club instanceof Club || $club->isSpoof() || $club->isLiquidated() || User::isSpoofEmail($club->getUser()->getEmail())) {
            return null;
        }

        $owner   = $club->getUser();
        $recent  = $this->matchResultRepository->findRecentByClub($club, self::RECENT_RESULTS);
        $sites   = $this->facilityConfigBuilder->buildAllSites($club, $recent);
        $titles  = $this->titlesFor($club);
        $cups    = $this->cupsFor($club, false);
        $cupWins = count(array_filter($cups, static fn (array $c): bool => $c['won']));

        $seasons = [];
        foreach (array_reverse($this->seasonRecordRepository->findByClub($club)) as $record) {
            $seasons[] = [
                'season'   => $record->getSeason(),
                'league'   => $record->getLeague()->getName(),
                'tier'     => $record->getLeague()->getTier(),
                'position' => $record->getFinalPosition(),
                'played'   => $record->getGamesPlayed(),
                'won'      => $record->getWins(),
                'drawn'    => $record->getDraws(),
                'lost'     => $record->getLosses(),
                'for'      => $record->getGoalsFor(),
                'against'  => $record->getGoalsAgainst(),
                'points'   => $record->getPoints(),
                'outcome'  => match (true) {
                    $record->getFinalPosition() === 1 => 'Champions',
                    $record->isPromoted()             => 'Promoted',
                    $record->isRelegated()            => 'Relegated',
                    default                           => null,
                },
            ];
        }

        return $this->presentClub($club) + [
            'owner' => [
                'id'          => (string) $owner->getId(),
                'name'        => self::ownerName($owner->getName()),
                'appearance'  => $owner->getAppearance(),
                'countryCode' => self::countryCodeForNationality($owner->getNationality()),
            ],
            'town'          => $club->getHomeLocation()?->getTown(),
            'region'        => $club->getHomeLocation()?->getRegion(),
            'formation'     => $club->getFormation()->value,
            'lastCrowd'     => $club->getLastWeeklyAttendance(),
            'founded'       => $club->getCreatedAt(),
            'thisSeason'    => $this->seasonSoFar($club),
            'recentResults' => array_map(self::presentResult(...), $recent),
            'stadiumConfig' => $this->facilityConfigBuilder->buildStadium($club, $recent),
            'facilities'    => $sites,
            'facilityCount' => self::countBuilt($sites),
            'seasons'       => $seasons,
            'titles'        => $titles,
            'trophyCount'   => array_sum(array_column($titles, 'titles')) + $cupWins,
            'cups'          => $cups,
            'players'       => $this->playersFor($club),
            'drawnPence'    => $this->clubDividends($club),
        ];
    }

    // ── Pieces ──────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $row */
    private function presentClubRow(array $row): array
    {
        $code = $row['country'] !== null ? (string) $row['country'] : null;

        return [
            'id'            => (string) $row['id'],
            'name'          => (string) $row['name'],
            'countryCode'   => $code,
            'countryLabel'  => $code !== null ? Country::tryFrom($code)?->label() : null,
            'league'        => $row['league_name'] ?? null,
            'tier'          => $row['league_tier'] !== null ? (int) $row['league_tier'] : null,
            'season'        => (int) $row['current_season'],
            'fans'          => (int) $row['fan_count'],
            'homeKitConfig' => self::decodeJson($row['home_kit_config']),
            'awayKitConfig' => self::decodeJson($row['away_kit_config']),
            'badgeConfig'   => self::decodeJson($row['badge_config']),
        ];
    }

    /** @return array<string, mixed> */
    private function presentClub(Club $club): array
    {
        $league = $club->getCurrentLeague();
        $code   = $club->getCountry();

        return [
            'id'            => (string) $club->getId(),
            'name'          => $club->getName(),
            'countryCode'   => $code,
            'countryLabel'  => $code !== null ? Country::tryFrom($code)?->label() : null,
            'league'        => $league?->getName(),
            'tier'          => $league?->getTier(),
            'season'        => $club->getCurrentSeason(),
            'fans'          => $club->getFanCount(),
            'homeKitConfig' => $club->getHomeKitConfig(),
            'awayKitConfig' => $club->getAwayKitConfig(),
            'badgeConfig'   => $club->getBadgeConfig(),
        ];
    }

    /**
     * The current season so far, counted from the synced match results. There is no live
     * league position on the server (the table lives on the device), so the page shows the
     * record, not a position.
     *
     * @return array{played: int, won: int, drawn: int, lost: int, for: int, against: int, points: int}
     */
    private function seasonSoFar(Club $club): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT COUNT(*) AS played,
                    COALESCE(SUM(CASE WHEN goals_for > goals_against THEN 1 ELSE 0 END), 0) AS won,
                    COALESCE(SUM(CASE WHEN goals_for = goals_against THEN 1 ELSE 0 END), 0) AS drawn,
                    COALESCE(SUM(CASE WHEN goals_for < goals_against THEN 1 ELSE 0 END), 0) AS lost,
                    COALESCE(SUM(goals_for), 0) AS gf,
                    COALESCE(SUM(goals_against), 0) AS ga
               FROM match_result
              WHERE club_id = :club AND season = :season',
            ['club' => (string) $club->getId(), 'season' => $club->getCurrentSeason()],
        ) ?: [];

        $won   = (int) ($row['won'] ?? 0);
        $drawn = (int) ($row['drawn'] ?? 0);

        return [
            'played'  => (int) ($row['played'] ?? 0),
            'won'     => $won,
            'drawn'   => $drawn,
            'lost'    => (int) ($row['lost'] ?? 0),
            'for'     => (int) ($row['gf'] ?? 0),
            'against' => (int) ($row['ga'] ?? 0),
            'points'  => $won * 3 + $drawn,
        ];
    }

    /**
     * League titles by tier, top division first. Same definition as the Club Spotlight's
     * honours board (a SeasonRecord with finalPosition 1), same trophy lookup.
     *
     * @return list<array{tier: int, titles: int, leagueName: ?string, trophy: ?array}>
     */
    private function titlesFor(Club $club): array
    {
        $country = $club->getCountry();
        $out     = [];
        foreach ($this->seasonRecordRepository->countTitlesByClubAndTier($club) as $row) {
            $league = $country !== null ? $this->leagueRepository->findByCountryAndTier($country, $row['tier']) : null;
            $out[]  = [
                'tier'       => (int) $row['tier'],
                'titles'     => (int) $row['titles'],
                'leagueName' => $league?->getName(),
                'trophy'     => $league?->getTrophy(),
            ];
        }
        usort($out, static fn (array $a, array $b): int => $a['tier'] <=> $b['tier']);

        return $out;
    }

    /**
     * The club's cups, newest first. $winsOnly for the owner profile's honours.
     *
     * @return list<array{name: string, won: bool, status: string, reached: ?string, entrants: int,
     *     trophy: ?array, branding: ?array, at: \DateTimeImmutable}>
     */
    private function cupsFor(Club $club, bool $winsOnly): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('e', 'ac', 't', 'r')
            ->from(CompetitionEntrant::class, 'e')
            ->join('e.activeCompetition', 'ac')
            ->join('ac.template', 't')
            ->leftJoin('e.eliminatedInRound', 'r')
            ->where('e.club = :club')
            ->andWhere('e.status != :withdrawn')
            ->setParameter('club', $club->getId(), 'uuid')
            ->setParameter('withdrawn', CompetitionEntrantStatus::WITHDRAWN)
            ->orderBy('e.registeredAt', 'DESC')
            ->setMaxResults(self::CUPS_LIMIT);

        if ($winsOnly) {
            $qb->andWhere('e.status = :winner')->setParameter('winner', CompetitionEntrantStatus::WINNER);
        }

        $out = [];
        /** @var CompetitionEntrant $entrant */
        foreach ($qb->getQuery()->getResult() as $entrant) {
            $competition = $entrant->getActiveCompetition();
            $template    = $competition->getTemplate();
            $status      = $entrant->getStatus();

            $out[] = [
                'name'     => $template->getName(),
                'won'      => $status === CompetitionEntrantStatus::WINNER,
                'status'   => match ($status) {
                    CompetitionEntrantStatus::WINNER     => 'Winners',
                    CompetitionEntrantStatus::ELIMINATED => 'Out',
                    CompetitionEntrantStatus::ACTIVE     => 'Still in',
                    default                              => 'Entered',
                },
                'reached'  => $entrant->getEliminatedInRound()?->getLabel(),
                'entrants' => $competition->getEntrantCapacity(),
                'trophy'   => $template->getTrophy(),
                'branding' => $template->getBranding(),
                'at'       => $entrant->getRegisteredAt(),
            ];
        }

        return $out;
    }

    /**
     * Players who have played for the club, most appearances first, from the synced career
     * stats. Names and counts only: abilities are never shown as numbers.
     *
     * @return list<array{name: string, apps: int, goals: int, assists: int, appearance: ?array}>
     */
    private function playersFor(Club $club): array
    {
        $stats = $this->em->getRepository(PlayerCareerStat::class)->findBy(
            ['club' => $club],
            ['appearances' => 'DESC', 'goals' => 'DESC'],
            self::PLAYERS_LIMIT,
        );

        return array_map(static fn (PlayerCareerStat $s): array => [
            'name'       => $s->getPlayerName(),
            'apps'       => $s->getAppearances(),
            'goals'      => $s->getGoals(),
            'assists'    => $s->getAssists(),
            'appearance' => $s->toFullAppearanceConfig(),
        ], $stats);
    }

    /** @return array{opponent: string, for: int, against: int, result: string, home: ?bool, season: int, week: int} */
    private static function presentResult(MatchResult $m): array
    {
        return [
            'opponent' => $m->getOpponentClubName() ?? 'Unknown',
            'for'      => $m->getGoalsFor(),
            'against'  => $m->getGoalsAgainst(),
            'result'   => match (true) {
                $m->getGoalsFor() > $m->getGoalsAgainst() => 'W',
                $m->getGoalsFor() < $m->getGoalsAgainst() => 'L',
                default                                   => 'D',
            },
            'home'     => $m->getIsHome(),
            'season'   => $m->getSeason(),
            'week'     => $m->getWeek(),
        ];
    }

    /**
     * Built facilities per site, counted the same way as the Club Spotlight template: the
     * three plot sites carry explicit booleans; the stadium's stands are built at sprite level 2+.
     *
     * @param array<string, array<string, mixed>> $sites
     * @return array{built: int, sites: array<string, int>}
     */
    private static function countBuilt(array $sites): array
    {
        $bySite = [];
        foreach (['training', 'medical', 'scouting'] as $site) {
            $bySite[$site] = count(array_filter($sites[$site] ?? [], static fn ($v): bool => $v === true));
        }
        $stadium = $sites['stadium'] ?? [];
        $bySite['stadium'] = count(array_filter(['shop', 'museum', 'carpark', 'media'], static fn (string $k): bool => (bool) ($stadium[$k] ?? false)))
            + count(array_filter(['north', 'east', 'south', 'west'], static fn (string $k): bool => ($stadium[$k . 'Built'] ?? false) === true));

        return ['built' => array_sum($bySite), 'sites' => $bySite];
    }

    /**
     * @param list<string> $userIds
     * @return array<string, int>
     */
    private function dividendsByUser(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT user_id, SUM(amount_pence) AS drawn
               FROM user_ledger
              WHERE type = :type AND user_id IN (:ids)
              GROUP BY user_id',
            ['type' => UserLedgerEntryType::DIVIDEND_DRAW->value, 'ids' => $userIds],
            ['ids' => \Doctrine\DBAL\ArrayParameterType::STRING],
        );

        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['user_id']] = (int) $row['drawn'];
        }

        return $out;
    }

    private function clubDividends(Club $club): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COALESCE(SUM(amount_pence), 0) FROM user_ledger WHERE type = :type AND club_id = :club',
            ['type' => UserLedgerEntryType::DIVIDEND_DRAW->value, 'club' => (string) $club->getId()],
        );
    }

    private function cardCount(string $userId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM owner_tournament_card WHERE owner_id = :id',
            ['id' => $userId],
        );
    }

    private static function ownerName(?string $name): string
    {
        $name = trim((string) $name);

        return $name !== '' ? $name : 'Anonymous';
    }

    private static function countryCodeForNationality(?string $nationality): ?string
    {
        if ($nationality === null || $nationality === '') {
            return null;
        }

        return Country::fromNationality($nationality)?->value;
    }

    private static function decodeJson(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : null;
    }
}
