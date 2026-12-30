<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

class SyncRequest
{
    /**
     * The club this payload describes, captured on the client when the payload was
     * BUILT. Payloads queue on the device and can arrive after the user has switched
     * saves, so the club must travel with the payload rather than be resolved here.
     *
     * Nullable, and deliberately not NotBlank: clients released before this field
     * existed omit it, and ClubResolver falls back to the user's newest club for them.
     */
    #[Assert\Uuid]
    public ?string $clubId = null;

    /**
     * Minted by the device when it BUILDS the payload and resent unchanged on every retry,
     * so the server can tell a resend from a new week (2026-11-28: a timed-out sync was
     * retried while the first copy was still running, and both were applied). Optional:
     * older clients omit it and the server derives one from weekNumber + clientTimestamp.
     */
    #[Assert\Length(max: 120)]
    public ?string $idempotencyKey = null;

    #[Assert\Positive]
    public int $weekNumber;

    #[Assert\NotBlank]
    public string $clientTimestamp;

    /** Net change in earnings this week — may be negative (wages, upkeep). */
    public float $earningsDelta = 0;

    /** Client-authoritative balance after this week's tick. */
    public int $balance = 0;

    /**
     * Client-authoritative lifetime career earnings.
     *
     * @deprecated Still accepted and stored, but no longer the source for any board or
     * panel — see `Club::$totalCareerEarnings`. Owner earnings come from `UserLedger`
     * `dividend_draw` entries in `$ledger` instead.
     */
    public int $totalCareerEarnings = 0;

    /** Delta applied to reputation this week. */
    public float $reputationDelta = 0;

    /** Client-authoritative reputation score (float — server rounds to int on store). */
    public float $reputation = 0.0;

    /**
     * Accepted but IGNORED — the server derives Hall of Fame points from SeasonRecord titles
     * (see HallOfFameScoreService). Still recorded in the SyncRecord payload for diagnostics,
     * and still accepted so older clients don't fail validation.
     */
    #[Assert\PositiveOrZero]
    public float $hallOfFamePoints = 0;

    /** Number of players currently in the squad — informational / anti-cheat signal. */
    public int $squadSize = 0;

    /** Number of staff members currently employed — informational / anti-cheat signal. */
    public int $staffCount = 0;

    /**
     * Current facility upgrade levels, keyed by facility slug.
     * e.g. {"technicalZone": 1, "strengthSuite": 0, ...}
     *
     * @var array<string, int>
     */
    public array $facilityLevels = [];

    /**
     * Transfer summaries for players bought/sold during this tick.
     *
     * @var TransferSyncDto[]
     */
    #[Assert\Valid]
    #[Assert\All([new Assert\Type(TransferSyncDto::class)])]
    public array $transfers = [];

    /**
     * Archival snapshot of this week's financial ledger.
     *
     * @var LedgerEntrySyncDto[]
     */
    #[Assert\Valid]
    #[Assert\All([new Assert\Type(LedgerEntrySyncDto::class)])]
    public array $ledger = [];

    /**
     * @param array<array{playerId?: string, playerName?: string, startingClub?: string|null, destinationClub?: string, grossFee?: int, agentCommission?: int, netProceeds?: int, type?: string}|TransferSyncDto> $transfers
     */
    public function setTransfers(array $transfers): void
    {
        $this->transfers = array_map(static function (array|TransferSyncDto $item): TransferSyncDto {
            if ($item instanceof TransferSyncDto) {
                return $item;
            }
            $dto = new TransferSyncDto();
            $dto->playerId        = $item['playerId'] ?? '';
            $dto->playerName      = $item['playerName'] ?? '';
            $dto->playerPosition  = $item['playerPosition'] ?? '';
            $dto->startingClub    = isset($item['startingClub']) ? ($item['startingClub'] ?: null) : null;
            $dto->destinationClub = $item['destinationClub'] ?? '';
            $dto->grossFee        = (int) ($item['grossFee'] ?? 0);
            $dto->agentCommission = (int) ($item['agentCommission'] ?? 0);
            $dto->netProceeds     = (int) ($item['netProceeds'] ?? 0);
            $dto->type            = $item['type'] ?? '';
            return $dto;
        }, $transfers);
    }

    /**
     * @param array<array{category?: string, amount?: int, description?: string}|LedgerEntrySyncDto> $ledger
     */
    public function setLedger(array $ledger): void
    {
        $this->ledger = array_map(static function (array|LedgerEntrySyncDto $item): LedgerEntrySyncDto {
            if ($item instanceof LedgerEntrySyncDto) {
                return $item;
            }
            $dto              = new LedgerEntrySyncDto();
            $dto->category    = $item['category'] ?? '';
            $dto->amount      = (int) ($item['amount'] ?? 0);
            $dto->description = $item['description'] ?? '';
            $dto->week        = isset($item['week']) && is_numeric($item['week']) ? (int) $item['week'] : null;
            return $dto;
        }, $ledger);
    }

    /**
     * @var MatchResultDto[]
     */
    #[Assert\Valid]
    #[Assert\All([new Assert\Type(MatchResultDto::class)])]
    public array $matchResults = [];

    /**
     * @param array<array{opponentClubId?: string, goalsFor?: int, goalsAgainst?: int, week?: int}|MatchResultDto> $matchResults
     */
    public function setMatchResults(array $matchResults): void
    {
        $this->matchResults = array_map(static function (array|MatchResultDto $item): MatchResultDto {
            if ($item instanceof MatchResultDto) {
                return $item;
            }
            $dto                   = new MatchResultDto();
            // v2
            $dto->fixtureId        = $item['fixtureId'] ?? '';
            $dto->leagueId         = $item['leagueId'] ?? '';
            $dto->season           = (int) ($item['season'] ?? 0);
            $dto->round            = (int) ($item['round'] ?? 0);
            $dto->opponentClubId   = $item['opponentClubId'] ?? '';
            $dto->opponentClubName = $item['opponentClubName'] ?? '';
            $dto->homeGoals        = (int) ($item['homeGoals'] ?? 0);
            $dto->awayGoals        = (int) ($item['awayGoals'] ?? 0);
            $dto->isHome           = (bool) ($item['isHome'] ?? false);
            $dto->playedAt         = $item['playedAt'] ?? '';
            // v1 legacy
            $dto->goalsFor         = (int) ($item['goalsFor'] ?? 0);
            $dto->goalsAgainst     = (int) ($item['goalsAgainst'] ?? 0);
            $dto->week             = (int) ($item['week'] ?? 1);
            return $dto;
        }, $matchResults);
    }

    /**
     * Manager personality shift deltas sent by the client each week.
     * Keys: 'temperament', 'discipline', 'ambition'. Values: signed int deltas.
     *
     * @var array<string, int>
     */
    public array $managerShifts = [];

    public function setBalance(int|float $balance): void
    {
        $this->balance = (int) $balance;
    }

    public function setTotalCareerEarnings(int|float $totalCareerEarnings): void
    {
        $this->totalCareerEarnings = (int) $totalCareerEarnings;
    }

    // ── v2 fields ─────────────────────────────────────────────────────────

    /**
     * Mean overall rating of all active players at sync time. Integer, rounded.
     */
    public int $squadAvgOvr = 0;

    public function setSquadAvgOvr(int|float $squadAvgOvr): void
    {
        $this->squadAvgOvr = (int) $squadAvgOvr;
    }

    /**
     * Last ≤5 league results, newest first. Values: 'W' | 'D' | 'L'.
     *
     * @var string[]
     */
    public array $form = [];

    /** AMP's current league table position (1 = top). null = no league. */
    public ?int $leaguePosition = null;

    /**
     * Season running totals at the time of sync.
     *
     * @var array{wins: int, draws: int, losses: int, goalsFor: int, goalsAgainst: int, points: int}
     */
    public array $seasonRecord = [];

    /**
     * Season-to-date stats per AMP player with ≥1 appearance. `appearanceConfig` (sync v2,
     * optional — absent/null on older clients) is the player's personal-traits-only avatar
     * config (no kit colors, which are club-derived and never sent here) — see
     * PlayerCareerStat::$appearanceConfig.
     *
     * @var array<array{playerId: string, appearances: int, goals: int, assists: int, averageRating: float, appearanceConfig?: array{hair: string, hairColor: string, headband: bool, skin: string, face: string, facial: string, lip: string}|null}>
     */
    public array $playerStats = [];

    /**
     * Sync v2: one entry per currently-hired staff member, purely to deliver each one's
     * avatar config — no stats/performance concept for staff, unlike playerStats. Optional
     * top-level field, absent/empty on older clients. `appearanceConfig` carries the staff
     * sprite shape (persists outfit/trousers/glasses, unlike players) — see
     * StaffCareerProfile::$appearanceConfig.
     *
     * @var array<array{staffId: string, staffName: string, staffRole: string, appearanceConfig?: array<string, mixed>|null}>
     */
    public array $staffStats = [];

    /**
     * Players signed into the squad this week (incoming transfers).
     *
     * @var array<array{playerId: string, playerName: string, position: string, age: int, overallRating: int, fee: int, fromClub: string|null}>
     */
    public array $signings = [];

    /**
     * Player attribute snapshots sent by the client each week.
     * Each entry: {playerId, pace, technical, vision, power, stamina, heart, height, weight, morale}
     *
     * @var array<array{playerId: string, pace?: int, technical?: int, vision?: int, power?: int, stamina?: int, heart?: int, height?: int, weight?: int, morale?: int}>
     */
    public array $players = [];

    /**
     * Fan base and attendance snapshot for this week.
     * weeklyAttendance is null on weeks with no home fixture.
     * Missing from older clients defaults to all-zero / null.
     *
     * @var array{fanCount: int, fanSentiment: int, fanMorale: int, weeklyAttendance: int|null, fanEventBooked: bool}
     */
    public array $attendance = [
        'fanCount'         => 0,
        'fanSentiment'     => 0,
        'fanMorale'        => 0,
        'weeklyAttendance' => null,
        'fanEventBooked'   => false,
    ];

    /**
     * @param array{fanCount?: int, fanSentiment?: int, fanMorale?: int, weeklyAttendance?: int|null, fanEventBooked?: bool} $attendance
     */
    public function setAttendance(array $attendance): void
    {
        $this->attendance = [
            'fanCount'         => (int) ($attendance['fanCount'] ?? 0),
            'fanSentiment'     => (int) ($attendance['fanSentiment'] ?? 0),
            'fanMorale'        => (int) ($attendance['fanMorale'] ?? 0),
            'weeklyAttendance' => isset($attendance['weeklyAttendance']) ? (int) $attendance['weeklyAttendance'] : null,
            'fanEventBooked'   => ($attendance['fanEventBooked'] ?? false) === true,
        ];
    }

    /**
     * ISO 8601 timestamp of when the client completed new-game SETUP — see
     * `Club::$tutorialCompletedAt` for why the name says "tutorial".
     *
     * Sent on EVERY sync, not once: the client holds the value in its own club
     * state and resends it, which is harmless because this is recorded
     * idempotently and never overwritten (SyncService). Null from a client whose
     * setup predates 2026-11-02; those clubs need a server-side backfill rather
     * than a guess here.
     */
    public ?string $tutorialCompletedAt = null;

    /**
     * Full per-fixture detail for every AMP fixture since the last sync (same window as
     * matchResults, just richer) — scorers/assists/cards/player ratings. Archived verbatim
     * into SyncRecord.payload only; no structured storage/processing yet.
     *
     * @var array<int, array<string, mixed>>
     */
    public array $fixtures = [];

    /**
     * Current-value relationship/bond snapshot — no delta/history in a single payload; a
     * bond's timeline is reconstructed from successive syncs, not this field alone.
     *
     * @var array<int, array<string, mixed>>
     */
    public array $relationships = [];

    /**
     * Every promise, active and resolved, unfiltered — grows monotonically over a long save
     * since resolved ones are never purged client-side. Archived as-is on every sync.
     *
     * @var array<int, array<string, mixed>>
     */
    public array $promises = [];

    /**
     * Every excursion booking, resolved and pending, unfiltered.
     *
     * @var array<int, array<string, mixed>>
     */
    public array $excursions = [];

    /**
     * Every cheat the save has done (2026-11-27), active and ended: the FULL list on every sync,
     * not windowed by week. Null means the client didn't send the field ("no change"); [] means
     * none. Validated record by record by IllicitActivityValidator, so a bad record is dropped
     * without failing the sync. Stored in club_illicit_activity and archived on the SyncRecord.
     *
     * @var array<int, array<string, mixed>>|null
     */
    public ?array $illicitActivity = null;

    /**
     * Optional debug diagnostics — only present when gameConfig.debugLoggingEnabled === true on the client.
     * Stored verbatim on SyncRecord; never fails validation if absent.
     * A value of -1 on any numeric field means the scan failed — treat as unavailable, not zero.
     *
     * @var array{
     *   capturedAt: string,
     *   platform: string,
     *   tickDurationMs: int,
     *   storage: array{
     *     sqlite: array{
     *       totalKb: float,
     *       keyCount: int,
     *       topKeys: array<array{key: string, kb: float}>,
     *       leagueStatsKeyCount: int,
     *       playerAppKeyCount: int
     *     },
     *     fileSystem: array{
     *       totalKb: float,
     *       directories: array<array{dir: string, fileCount: int, totalKb: float}>
     *     }
     *   }
     * }|null
     */
    public ?array $log = null;
}
