<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Club;
use App\Entity\SyncRecord;
use App\Entity\User;
use App\Entity\UserLedger;
use App\Enum\UserLedgerEntryType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<UserLedger>
 */
class UserLedgerRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserLedger::class);
    }

    /**
     * The user's current overall centralized balance — the balanceAfterPence of their most
     * recently recorded entry, or 0 if they have none. Ordered by recordedAt then id (a
     * UuidV7 is itself time-ordered) so a tie on recordedAt still resolves deterministically.
     */
    public function getCurrentBalance(User $user): int
    {
        $result = $this->createQueryBuilder('l')
            ->select('l.balanceAfterPence')
            ->where('l.user = :user')
            ->setParameter('user', $user)
            ->orderBy('l.recordedAt', 'DESC')
            ->addOrderBy('l.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $result !== null ? (int) $result['balanceAfterPence'] : 0;
    }

    /**
     * Every user's current balance in one query, keyed by user id as a string.
     *
     * The bulk form of getCurrentBalance(), and it MUST agree with it row for row — the admin's
     * "New Adjustment" form renders each user's balance into the page so the before/after
     * preview needs no round trip, and a preview that disagreed with what append() will actually
     * read would mislead an operator about the figure they are about to commit. There is a test
     * asserting the two agree.
     *
     * Same ordering as getCurrentBalance() — recorded_at then id, a UuidV7 being itself
     * time-ordered — so a tie resolves identically in both.
     *
     * Raw SQL for `DISTINCT ON`, like findTopOwnersByDividends() below: "the latest row per user"
     * needs a window function or a lateral join in DQL, and this is one indexed pass over
     * idx_user_ledger_user_recorded instead.
     *
     * A user with no ledger rows is simply ABSENT from the result rather than present as 0.
     * Callers default to 0, matching getCurrentBalance()'s own answer for that case.
     *
     * @return array<string, int> user id => balance in pence
     */
    public function findBalancesByUser(): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            <<<'SQL'
                SELECT DISTINCT ON (l.user_id)
                       l.user_id,
                       l.balance_after_pence
                  FROM user_ledger l
                 ORDER BY l.user_id, l.recorded_at DESC, l.id DESC
            SQL,
        );

        $out = [];

        foreach ($rows as $row) {
            $out[(string) $row['user_id']] = (int) $row['balance_after_pence'];
        }

        return $out;
    }

    /**
     * Total pence drawn against one specific club — distinct from getCurrentBalance(), which
     * is the user's overall balance across every club they own. Used by the admin user profile
     * panel to show "earnings drawn from this club" alongside the club's own totalCareerEarnings.
     */
    public function getTotalDividendsByClub(Club $club): int
    {
        return (int) ($this->createQueryBuilder('l')
            ->select('SUM(l.amountPence)')
            ->where('l.club = :club')
            // FILTERED BY TYPE, and it must stay that way. This was an unfiltered
            // SUM(amountPence) when DIVIDEND_DRAW was the only entry kind. It no longer is:
            // LAND_PURCHASE and STADIUM_PURCHASE are stored NEGATIVE, so without this clause a
            // club's "earnings drawn" figure would be quietly reduced by its owner's spending.
            ->andWhere('l.type = :dividendDraw')
            ->setParameter('club', $club)
            ->setParameter('dividendDraw', UserLedgerEntryType::DIVIDEND_DRAW)
            ->getQuery()
            ->getSingleScalarResult() ?? 0);
    }

    /**
     * The owners who have drawn the most in dividends, biggest first — the landing page's
     * "Rich List" (OwnerSpotlightService).
     *
     * RANKED ON DIVIDENDS DRAWN, NOT ON BALANCE (Courtney, 2026-11-30). The board used to rank
     * on each owner's latest `balanceAfterPence`, which counts every credit on the account —
     * the go-live club-sale buyouts, starting grants, sell-backs, admin income — so its "DRAWN"
     * figure was really the whole balance (one owner showed £373m). `dividendsPence` is now
     * SUM(amountPence) over DIVIDEND_DRAW rows only, the same filter getTotalDividendsByClub()
     * and sumDividendsByClub() use. The overall balance still comes back as `balancePence`
     * (the latest row's balanceAfterPence, so it agrees with getCurrentBalance()) and is shown
     * beneath the dividends figure, but it plays no part in the order.
     *
     * Ties on dividends fall back to balance, then user id, so the order is deterministic.
     *
     * Raw SQL for `DISTINCT ON` (the latest balance row per user), which DQL cannot express.
     * Postgres-only, same as SyncRecordRepository::findTopAttendanceSince().
     *
     * Only owners with at least one dividend draw appear — absent, not listed at zero — and
     * only owners who hold a non-spoof club right now (see the SQL comment).
     *
     * @return array<array{userId: string, ownerName: ?string, ownerNationality: ?string,
     *     ownerAppearance: ?array, dividendsPence: int, balancePence: int}>
     */
    public function findTopOwnersByDividends(int $limit): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            "SELECT d.user_id                AS user_id,
                    d.dividends_pence        AS dividends_pence,
                    latest.balance_after_pence AS balance_pence,
                    u.name                   AS owner_name,
                    u.nationality            AS owner_nationality,
                    u.appearance             AS owner_appearance
             FROM (
                 SELECT l.user_id, SUM(l.amount_pence) AS dividends_pence
                   FROM user_ledger l
                  WHERE l.type = :dividendDraw
                  GROUP BY l.user_id
             ) AS d
             JOIN (
                 SELECT DISTINCT ON (b.user_id)
                        b.user_id, b.balance_after_pence
                   FROM user_ledger b
                  ORDER BY b.user_id, b.recorded_at DESC, b.id DESC
             ) AS latest ON latest.user_id = d.user_id
             JOIN \"user\" u ON u.id = d.user_id
             -- Only owners who hold a club RIGHT NOW (Courtney, 2026-11-27). The go-live buyout
             -- deletes every club and credits its owner, so without this the board would fill
             -- with owners showing 0 clubs until they buy a plot and found a new one. Spoof
             -- clubs (competition fillers) do not count, the same rule
             -- ClubRepository::findByUserIds() applies to the clubs listed.
             WHERE EXISTS (
                 SELECT 1 FROM club c
                  WHERE c.user_id = d.user_id
                    AND c.is_spoof = false
             )
             ORDER BY d.dividends_pence DESC, latest.balance_after_pence DESC, d.user_id
             LIMIT :limit",
            ['limit' => $limit, 'dividendDraw' => UserLedgerEntryType::DIVIDEND_DRAW->value],
            ['limit' => ParameterType::INTEGER],
        );

        return array_map(
            static fn (array $row): array => [
                'userId'           => (string) $row['user_id'],
                'ownerName'        => $row['owner_name'],
                'ownerNationality' => $row['owner_nationality'],
                // A json column comes back as a raw string over DBAL's fetchAllAssociative(),
                // unlike the hydrated arrays DQL returns.
                'ownerAppearance'  => $row['owner_appearance'] !== null
                    ? json_decode((string) $row['owner_appearance'], true)
                    : null,
                'dividendsPence'   => (int) $row['dividends_pence'],
                'balancePence'     => (int) $row['balance_pence'],
            ],
            $rows,
        );
    }

    /**
     * Where one owner stands on the Rich List (the game hub PA's line, Courtney 2026-12-18):
     * the same board as findTopOwnersByDividends() (dividends drawn, owners holding a non-spoof
     * club, ties broken on the latest balance), read for one user without a limit.
     *
     * `rank` is null when the owner is not on the board (no dividend drawn, or no club).
     * `abovePence` is the dividends of the owner one place higher (null at rank 1);
     * `lastPence` is the lowest figure on the board, for "draw a dividend to get on it".
     *
     * @return array{rank: ?int, total: int, dividendsPence: int, abovePence: ?int, lastPence: ?int}
     */
    public function findOwnerDividendRank(string $userId): array
    {
        $sql = "WITH d AS (
                    SELECT l.user_id, SUM(l.amount_pence) AS dividends_pence
                      FROM user_ledger l
                     WHERE l.type = :dividendDraw
                     GROUP BY l.user_id
                ), latest AS (
                    SELECT DISTINCT ON (b.user_id) b.user_id, b.balance_after_pence
                      FROM user_ledger b
                     ORDER BY b.user_id, b.recorded_at DESC, b.id DESC
                ), board AS (
                    SELECT d.user_id, d.dividends_pence,
                           ROW_NUMBER() OVER (
                               ORDER BY d.dividends_pence DESC, latest.balance_after_pence DESC, d.user_id
                           ) AS rank
                      FROM d
                      JOIN latest ON latest.user_id = d.user_id
                     WHERE EXISTS (
                         SELECT 1 FROM club c WHERE c.user_id = d.user_id AND c.is_spoof = false
                     )
                )
                SELECT (SELECT COUNT(*) FROM board)                AS total,
                       (SELECT MIN(dividends_pence) FROM board)    AS last_pence,
                       me.rank                                     AS rank,
                       me.dividends_pence                          AS dividends_pence,
                       above.dividends_pence                       AS above_pence
                  FROM (SELECT 1) AS one
                  LEFT JOIN board me ON me.user_id = CAST(:userId AS uuid)
                  LEFT JOIN board above ON above.rank = me.rank - 1";

        $row = $this->getEntityManager()->getConnection()->fetchAssociative($sql, [
            'dividendDraw' => UserLedgerEntryType::DIVIDEND_DRAW->value,
            'userId'       => $userId,
        ]) ?: [];

        return [
            'rank'           => isset($row['rank']) ? (int) $row['rank'] : null,
            'total'          => (int) ($row['total'] ?? 0),
            'dividendsPence' => (int) ($row['dividends_pence'] ?? 0),
            'abovePence'     => isset($row['above_pence']) ? (int) $row['above_pence'] : null,
            'lastPence'      => isset($row['last_pence']) ? (int) $row['last_pence'] : null,
        ];
    }

    /**
     * Total dividends drawn per club, shaped like the other aggregate leaderboard row
     * sets — backs the `career_earnings` category.
     *
     * Replaced `Club::$totalCareerEarnings` as that board's source: the accumulator is a
     * client-supplied running total of *every* income the club has ever had, whereas this
     * is money the owner actually took out. Clubs with no draws are absent, not zero —
     * LeaderboardCalculationService zeroes their stale rows explicitly.
     *
     * @return array<array{clubId: string, score: int, displayLabel: null}>
     */
    public function sumDividendsByClub(): array
    {
        $rows = $this->createQueryBuilder('l')
            ->select('IDENTITY(l.club) AS clubId', 'SUM(l.amountPence) AS score')
            // THE HIGHEST-CONSEQUENCE FILTER IN THIS CLASS. This feeds
            // LeaderboardCategory::CAREER_EARNINGS, which is PUBLIC. It was an unfiltered sum
            // when dividend draws were the only rows in the table; the first negative
            // LAND_PURCHASE row would have silently deflated a club's public career-earnings
            // score, and a club that spent more than it drew would have gone negative on a
            // leaderboard whose score column is unsigned.
            ->andWhere('l.type = :dividendDraw')
            // club IS NULL on account-level entries (grants, pre-club purchases); they belong
            // to no club and must not be grouped into one.
            ->andWhere('l.club IS NOT NULL')
            ->setParameter('dividendDraw', UserLedgerEntryType::DIVIDEND_DRAW)
            ->groupBy('l.club')
            ->getQuery()
            ->getArrayResult();

        return array_map(
            static fn (array $row): array => [
                'clubId'       => (string) $row['clubId'],
                'score'        => (int) $row['score'],
                'displayLabel' => null,
            ],
            $rows,
        );
    }

    /**
     * The backend-originated entry for this exact source, if one already exists.
     *
     * The read half of the idempotency guard that uq_user_ledger_backend_source enforces. Used
     * before writing so a repeated purchase returns the original entry rather than hitting the
     * unique index — a violation out of flush() would close the shared EntityManager, and this
     * runs on a user-facing write path.
     */
    public function findByBackendSource(
        string $sourceKind,
        string $sourceRef,
        UserLedgerEntryType $type,
    ): ?UserLedger {
        return $this->createQueryBuilder('l')
            ->where('l.sourceKind = :kind')
            ->andWhere('l.sourceRef = :ref')
            ->andWhere('l.type = :type')
            ->setParameter('kind', $sourceKind)
            ->setParameter('ref', $sourceRef)
            ->setParameter('type', $type)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * One page of a user's entries, newest first, for GET /api/account/ledger.
     *
     * KEYSET, NOT OFFSET. A ledger grows at the head: every new entry shifts an offset-paged
     * window, so a client reading page 2 after a sync lands on rows it already showed, or skips
     * rows entirely. A keyset cursor names a position rather than a distance, so inserts at the
     * head cannot disturb a page the client already holds.
     *
     * ORDERED BY recordedAt THEN id, exactly as getCurrentBalance() is, and for the same
     * reason: that method returns the balanceAfterPence of whichever row sorts first here, so
     * ordering the list any other way would let the headline balance disagree with the top row
     * of its own history. recordedAt is the historical server timestamp even for backfilled
     * rows (BackfillUserLedgerCommand passes SyncRecord::getServerTimestamp()), so this is a
     * true chronology and not an artefact of when the backfill ran. idx_user_ledger_user_recorded
     * serves it directly.
     *
     * Fetches limit + 1 rows so the caller can tell "more to come" from "that was the last page"
     * without a second COUNT query.
     *
     * @return UserLedger[] up to $limit + 1 rows
     */
    public function findPageForUser(
        User $user,
        int $limit,
        ?\DateTimeImmutable $afterRecordedAt = null,
        ?string $afterId = null,
        array $types = [],
    ): array {
        $qb = $this->createQueryBuilder('l')
            // JOIN-FETCHED so rendering `club` costs no extra query. Club is a to-one
            // association, so this is safe alongside setMaxResults() — the row count is
            // unchanged by the join, which is not true of fetch-joining a collection. LEFT,
            // because club is NULL on every account-level entry (grants, pre-club purchases).
            ->leftJoin('l.club', 'c')
            ->addSelect('c')
            ->where('l.user = :user')
            ->setParameter('user', $user)
            ->orderBy('l.recordedAt', 'DESC')
            ->addOrderBy('l.id', 'DESC')
            ->setMaxResults($limit + 1);

        // $types is a list of UserLedgerEntryType; empty means "every type", which is every
        // caller before the owner's bank breakdown needed one group's entries on their own.
        // The filter narrows the LIST only — the cursor still walks the same (recordedAt, id)
        // ordering, so paging a filtered list neither repeats nor skips a row.
        if ($types !== []) {
            $qb->andWhere('l.type IN (:types)')
                ->setParameter('types', $types);
        }

        if ($afterRecordedAt !== null && $afterId !== null) {
            // The row-wise comparison a keyset cursor needs. Spelled out rather than written as
            // a ROW() tuple because DQL has no tuple comparison: "strictly older, or the same
            // instant with a lower id".
            $qb->andWhere('(l.recordedAt < :cursorAt OR (l.recordedAt = :cursorAt AND l.id < :cursorId))')
                ->setParameter('cursorAt', $afterRecordedAt)
                ->setParameter('cursorId', $afterId);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * One row per entry type the user has, over their WHOLE ledger — what the owner's "what
     * makes up my balance" breakdown is drawn from (GET /api/account/ledger/summary).
     *
     * An aggregate rather than something the client derives from findPageForUser(), because a
     * page is not the ledger: summing 50 rows of a 300-row history gives subtotals that look
     * right and do not add up to the balance printed above them.
     *
     * Credits and debits are split per type, not just netted, because two types carry either
     * sign per row (REVERSAL, CUSTOM_INCOME — see the enum's sign-convention note). A net of
     * zero there can be hiding a credit and a deduction, and the client's money-in / money-out
     * totals need both halves. `debitsPence` stays SIGNED (zero or negative), like every other
     * amount this table reports.
     *
     * Ordered by the enum's declaration order, not by SQL, so the response is stable between
     * calls and does not reshuffle when an amount changes.
     *
     * @return list<array{type: UserLedgerEntryType, count: int, totalPence: int, creditsPence: int, debitsPence: int}>
     */
    public function summariseByTypeForUser(User $user): array
    {
        $rows = $this->createQueryBuilder('l')
            ->select(
                'l.type AS type',
                'COUNT(l.id) AS entryCount',
                'SUM(l.amountPence) AS totalPence',
                'SUM(CASE WHEN l.amountPence > 0 THEN l.amountPence ELSE 0 END) AS creditsPence',
                'SUM(CASE WHEN l.amountPence < 0 THEN l.amountPence ELSE 0 END) AS debitsPence',
            )
            ->where('l.user = :user')
            ->setParameter('user', $user)
            ->groupBy('l.type')
            ->getQuery()
            ->getArrayResult();

        $summary = array_map(
            static fn (array $row): array => [
                // Doctrine hydrates an enum-typed scalar as the enum on current versions and as
                // its backing string on older ones; accept either rather than pin the version.
                'type'         => $row['type'] instanceof UserLedgerEntryType
                    ? $row['type']
                    : UserLedgerEntryType::from((string) $row['type']),
                'count'        => (int) $row['entryCount'],
                'totalPence'   => (int) $row['totalPence'],
                'creditsPence' => (int) $row['creditsPence'],
                'debitsPence'  => (int) $row['debitsPence'],
            ],
            $rows,
        );

        $order = array_flip(array_map(
            static fn (UserLedgerEntryType $type): string => $type->value,
            UserLedgerEntryType::cases(),
        ));

        usort(
            $summary,
            static fn (array $a, array $b): int => $order[$a['type']->value] <=> $order[$b['type']->value],
        );

        return $summary;
    }

    /** @return UserLedger[] */
    public function findByUser(User $user): array
    {
        return $this->createQueryBuilder('l')
            ->where('l.user = :user')
            ->setParameter('user', $user)
            ->orderBy('l.recordedAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Every row for one user in CHAIN order: oldest first, the exact reverse of
     * getCurrentBalance()'s ordering (recordedAt, then id), so the last row here is the one
     * getCurrentBalance() reads. Used to re-chain balances after an admin deletes rows.
     *
     * @return UserLedger[]
     */
    public function findChainForUser(User $user): array
    {
        return $this->createQueryBuilder('l')
            ->where('l.user = :user')
            ->setParameter('user', $user)
            ->orderBy('l.recordedAt', 'ASC')
            ->addOrderBy('l.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Whether an entry has already been recorded for this exact (sync record, ledger-array
     * index) pair — the idempotency check that makes re-running app:backfill-user-ledger, or
     * re-processing a resent sync, a safe no-op. Backs uq_user_ledger_source_entry.
     */
    public function existsForSource(SyncRecord $syncRecord, int $ledgerIndex): bool
    {
        $result = $this->createQueryBuilder('l')
            ->select('1')
            ->where('l.sourceSyncRecord = :syncRecord')
            ->andWhere('l.sourceLedgerIndex = :ledgerIndex')
            ->setParameter('syncRecord', $syncRecord)
            ->setParameter('ledgerIndex', $ledgerIndex)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $result !== null;
    }
}
