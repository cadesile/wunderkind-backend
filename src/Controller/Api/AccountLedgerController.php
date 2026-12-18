<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\User;
use App\Entity\UserLedger;
use App\Enum\UserLedgerEntryType;
use App\Repository\UserLedgerRepository;
use App\Service\Location\EnrichmentQuotaService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The account's credit balance and its history — what the land step spends from.
 *
 * WHY THIS EXISTS AT ALL. Land and stadiums are charged to the ACCOUNT's UserLedger credit,
 * never to club.balance (SyncService::process() assigns club.balance absolutely from the
 * device, so a server-side deduction there survives until the next sync and then vanishes).
 * That made a read endpoint unavoidable the moment plots became purchasable: there was no
 * way for a client to show what it was about to spend. docs/api/land-plots.md already
 * instructed clients to read the balance from here before this controller existed.
 *
 * THE RESPONSE IS ENTITY-SHAPED, NOT SYNC-SHAPED, and the difference is a real trap. The
 * INBOUND sync contract (LedgerEntrySyncDto) uses `category` / `amount`; this endpoint
 * returns `type` / `amountPence`. Three reasons it is spelled this way and must not be
 * "harmonised" with the DTO:
 *
 *   1. docs/api/user-ledger.md's addendum already promised clients `type`, `amountPence` and
 *      a nullable `club`.
 *   2. `...Pence` is the convention for every endpoint built in this era (PlotHoldController,
 *      PlotClaimController, TelemetryController, ExcursionController).
 *   3. A bare `amount` key already means a row COUNT elsewhere in this API
 *      (PlayerController::index()), so reusing it for money would be actively misleading.
 *
 * Note also the units divergence documented in docs/api/user-ledger.md: inbound sync sends
 * every category EXCEPT dividend_draw at 100x true pence. Nothing is rescaled here — this
 * endpoint reports the stored figure, which is what the balance is actually computed from.
 *
 * NEVER CACHED. It is per-user money, and a cached balance shown against a live plot price is
 * how a player ends up seeing "affordable" for something they cannot buy.
 *
 * No access_control entry: the existing `^/api` catch-all in security.yaml already requires a
 * fully authenticated user, and a redundant line is noise. Gated on IS_AUTHENTICATED_FULLY
 * rather than ROLE_CLUB on purpose — credit exists before a club does, and a ROLE_CLUB gate
 * would appear to work in testing because User::getRoles() appends it unconditionally.
 */
#[Route('/api/account')]
class AccountLedgerController extends AbstractController
{
    private const DEFAULT_LIMIT = 50;
    private const MAX_LIMIT     = 200;

    /**
     * `GET /api/account/enrichment-quota` — how many AI land valuations this account has left.
     *
     * Its own endpoint rather than a field on starter-config, because the ceiling alone is not
     * the useful fact: a client needs the ceiling AND this account's spend against it to decide
     * whether to offer the "get a valuation" button, and the spend is per-account so it could
     * never live on a shared, cacheable config read.
     *
     * Here rather than on LocationController because it describes the ACCOUNT, not a town — the
     * same family as the ledger above, and still correct to call when the player is nowhere near
     * the land screens.
     */
    /**
     * `GET /api/account/rich-list-rank`: where this owner stands on the homepage Rich List
     * (dividends drawn), for the game hub PA's line (Courtney, 2026-12-18). Read once when the
     * hub opens. Private and uncacheable: it is one account's standing.
     */
    #[Route('/rich-list-rank', name: 'api_account_rich_list_rank', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function richListRank(UserLedgerRepository $ledger): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->json($ledger->findOwnerDividendRank((string) $user->getId()))->setPrivate()->setMaxAge(0);
    }

    #[Route('/enrichment-quota', name: 'api_account_enrichment_quota', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function enrichmentQuota(EnrichmentQuotaService $quota): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        // Private and uncacheable: it is one account's spend, and it changes on that account's
        // own next request. A shared cache here would serve one player's allowance to another.
        return $this->json($quota->quotaFor($user))->setPrivate()->setMaxAge(0);
    }

    #[Route('/ledger', name: 'api_account_ledger', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function ledger(Request $request, UserLedgerRepository $ledgerRepository): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        $limit = (int) $request->query->get('limit', (string) self::DEFAULT_LIMIT);
        $limit = max(1, min(self::MAX_LIMIT, $limit));

        $cursor = $request->query->get('cursor');

        if ($cursor !== null && $cursor !== '') {
            $decoded = $this->decodeCursor((string) $cursor);

            if ($decoded === null) {
                return $this->json([
                    'error'   => 'invalid_cursor',
                    'message' => 'The cursor is not one this endpoint issued.',
                ], Response::HTTP_BAD_REQUEST);
            }

            [$afterRecordedAt, $afterId] = $decoded;
        } else {
            $afterRecordedAt = null;
            $afterId         = null;
        }

        // `types=a,b` narrows the list to those entry types — what the bank breakdown uses to
        // open one group. An unknown type is a 400 for the same reason a bad cursor is: a
        // filter that is silently dropped returns the WHOLE ledger under a heading that claims
        // to be one group of it. `balancePence` below is deliberately NOT narrowed.
        $types = [];
        $rawTypes = trim((string) $request->query->get('types', ''));

        if ($rawTypes !== '') {
            foreach (array_unique(array_map('trim', explode(',', $rawTypes))) as $value) {
                $type = UserLedgerEntryType::tryFrom($value);

                if ($type === null) {
                    return $this->json([
                        'error'   => 'invalid_type',
                        'message' => sprintf('"%s" is not a ledger entry type.', mb_substr($value, 0, 40)),
                    ], Response::HTTP_BAD_REQUEST);
                }

                $types[] = $type;
            }
        }

        // limit + 1 rows come back, so "there is another page" needs no COUNT query.
        $rows    = $ledgerRepository->findPageForUser($user, $limit, $afterRecordedAt, $afterId, $types);
        $hasMore = count($rows) > $limit;
        $page    = $hasMore ? array_slice($rows, 0, $limit) : $rows;

        $last = $page !== [] ? $page[count($page) - 1] : null;

        return $this->json([
            // The chain head, i.e. the balanceAfterPence of whichever entry sorts first in this
            // same ordering — so this figure and $page[0]['balanceAfterPence'] always agree.
            'balancePence' => $ledgerRepository->getCurrentBalance($user),
            'entries'      => array_map($this->present(...), $page),
            'nextCursor'   => $hasMore && $last !== null ? $this->encodeCursor($last) : null,
        ])
            // Per-user money: no shared cache, no browser cache, no revalidation window.
            ->setPrivate()
            ->setMaxAge(0);
    }

    /**
     * `GET /api/account/ledger/summary` — what the balance is made up of, by entry type.
     *
     * ITS OWN ENDPOINT, NOT A FIELD ON `/ledger`. The hub reads `/ledger?limit=1` on every mount
     * purely for the balance; hanging a whole-ledger GROUP BY on that response would run the
     * aggregate for a caller that throws it away. The breakdown screen is the only reader.
     *
     * GROUPED BY TYPE AND NO FURTHER. The client folds types into its own display groups
     * ("builds", "land & sales"), the same way it already localises a row on its type. Doing
     * that grouping here would put a presentation decision in the API and make every regroup a
     * backend release.
     *
     * `balancePence` is the chain head, exactly as on `/ledger`, and is NOT recomputed from the
     * rows. The two agree because `balanceAfter = balanceBefore + amount` is a constructor
     * invariant and every ledger opens at zero — but the headline is the stored figure, so if
     * they ever did diverge this endpoint reports the same balance the rest of the app spends
     * from rather than a second opinion.
     */
    #[Route('/ledger/summary', name: 'api_account_ledger_summary', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function ledgerSummary(UserLedgerRepository $ledgerRepository): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        $rows = $ledgerRepository->summariseByTypeForUser($user);

        return $this->json([
            'balancePence' => $ledgerRepository->getCurrentBalance($user),
            'entryCount'   => array_sum(array_column($rows, 'count')),
            'creditsPence' => array_sum(array_column($rows, 'creditsPence')),
            // SIGNED, zero or negative — the same convention as `amountPence`.
            'debitsPence'  => array_sum(array_column($rows, 'debitsPence')),
            'byType'       => array_map(
                static fn (array $row): array => [
                    'type'         => $row['type']->value,
                    'label'        => $row['type']->label(),
                    'count'        => $row['count'],
                    'totalPence'   => $row['totalPence'],
                    'creditsPence' => $row['creditsPence'],
                    'debitsPence'  => $row['debitsPence'],
                ],
                $rows,
            ),
        ])
            // Per-user money, same as `/ledger`: never shared, never reused.
            ->setPrivate()
            ->setMaxAge(0);
    }

    /** @return array<string, mixed> */
    private function present(UserLedger $entry): array
    {
        $club = $entry->getClub();

        return [
            'id'                => (string) $entry->getId(),
            'type'              => $entry->getType()->value,
            'label'             => $entry->getType()->label(),
            // SIGNED. Purchases are negative; see UserLedgerEntryType's sign convention.
            'amountPence'       => $entry->getAmountPence(),
            'balanceAfterPence' => $entry->getBalanceAfterPence(),
            // NULL on account-level entries — a grant, or a plot bought before founding a club.
            // Also null once the club it referred to has been deleted, which is why
            // club_name_at_claim is frozen on plot_claim rather than read back through here.
            'club'              => $club !== null
                ? ['id' => (string) $club->getId(), 'name' => $club->getName()]
                : null,
            'description'       => $entry->getDescription(),
            'occurredAt'        => $entry->getOccurredAt()->format(\DateTimeInterface::ATOM),
            'recordedAt'        => $entry->getRecordedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    /**
     * Opaque cursor naming the last row of a page: its recordedAt to the microsecond, plus its
     * id as the tie-break — the exact pair findPageForUser() orders on.
     *
     * Base64url-encoded to make it clear it is not a client-composable value. Microseconds are
     * not optional: two entries written in the same sync share a recordedAt to the second, and a
     * cursor that rounded would either repeat or skip them.
     */
    private function encodeCursor(UserLedger $entry): string
    {
        return rtrim(strtr(base64_encode(
            $entry->getRecordedAt()->format('Y-m-d\TH:i:s.u') . '|' . $entry->getId(),
        ), '+/', '-_'), '=');
    }

    /** @return array{0: \DateTimeImmutable, 1: string}|null null when the cursor is unusable */
    private function decodeCursor(string $cursor): ?array
    {
        $raw = base64_decode(strtr($cursor, '-_', '+/'), true);

        if ($raw === false || !str_contains($raw, '|')) {
            return null;
        }

        [$at, $id] = explode('|', $raw, 2);

        $recordedAt = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.u', $at);

        // A malformed cursor is a 400, never a silently-ignored one. Silently restarting from
        // the head would make a paging client loop over page 1 for ever with no error to see.
        if ($recordedAt === false || !\Symfony\Component\Uid\Uuid::isValid($id)) {
            return null;
        }

        return [$recordedAt, $id];
    }
}
