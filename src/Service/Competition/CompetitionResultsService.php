<?php

namespace App\Service\Competition;

use App\Entity\Competition\CompetitionEntrant;
use App\Entity\Competition\CompetitionFixture;
use App\Entity\Competition\CompetitionResult;
use App\Entity\Competition\CompetitionResultAudit;
use App\Entity\Competition\CompetitionRound;
use App\Enum\Competition\ActiveCompetitionStatus;
use App\Enum\Competition\CompetitionEntrantStatus;
use App\Enum\Competition\CompetitionFixtureStatus;
use App\Enum\Competition\CompetitionRoundStatus;
use App\Enum\MessageSenderType;
use App\Repository\Competition\CompetitionEntrantSquadRepository;
use App\Repository\Competition\CompetitionFixtureRepository;
use App\Repository\Competition\CompetitionResultRepository;
use App\Repository\Competition\CompetitionRoundRepository;
use App\Service\Appearance\SeededRng;
use App\Service\InboxService;
use App\Service\MatchEngine\MatchEngineContext;
use App\Service\TournamentCard\TournamentCardService;
use App\Service\MatchEngine\MatchEngineInterface;
use App\Service\MatchEngine\MatchEngineRegistry;
use App\Service\MatchEngine\MatchEngineResult;
use App\Service\Notification\PushNotificationService;
use Doctrine\ORM\EntityManagerInterface;
use App\Message\Competition\ResolveCompetitionRoundMessage;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Owns the entire resolution + finalization phase (DRAWN -> RESULTS_PUBLISHED), and, for
 * a non-final round, schedules the next round's draw (writes its scheduledAt — the actual
 * draw itself is CompetitionDrawService's job, on a later tick). Behind
 * app:competition:resolve-rounds (cron every 1 min).
 *
 * The resolve claim (resolveLockedAt) deliberately does NOT flip status away from DRAWN —
 * unlike the draw claim, a round can sit "claimed, partially resolved" for a while under
 * forceResolveFixture() (one admin click per fixture); status only becomes
 * RESULTS_PUBLISHED once every fixture is actually processed, inside finalizeRound(). The
 * resolveLockedAt column alone is sufficient to keep an overlapping scheduled tick out —
 * findDueForResults() still matches a DRAWN row mid-force-resolution, but the claim's
 * `resolveLockedAt IS NULL` condition correctly rejects that second claim.
 */
class CompetitionResultsService
{
    /**
     * Sealed-results copy for the tournament's own completion push.
     *
     * Deliberately identical for champions and runners-up, and deliberately saying nothing
     * about who won: the final is a sealed tie like any other, and this push is rendered by
     * the OS. The outcome still reaches the client, in the `result` key of the `data` payload.
     */
    private const COMPETITION_COMPLETED_TITLE = 'Tournament complete';
    private const COMPETITION_COMPLETED_BODY  = 'The final has been played — tap to reveal the result.';

    /**
     * Prewarming the bracket response is deliberately NOT done here.
     *
     * It used to be, and it was wrong twice over:
     *
     *  - The cache write went through the shared EntityManager, and a failed `flush()` closes
     *    it. The `catch (\Throwable)` around the prewarm logged and continued, but the next
     *    due round in this loop was then claimed by raw SQL and died on
     *    `EntityManagerClosed` — leaving `*_locked_at` set with nothing able to reclaim it,
     *    so that round was stuck permanently.
     *  - Even on success it could store a stale document as fresh. The state version comes
     *    from live SQL aggregates, but this tick has already loaded the competition's
     *    entrants, and Doctrine does not re-hydrate an already-managed entity. A resubmission
     *    committing mid-tick is counted in the version and absent from the document.
     *
     * There is no safe way to get fresh reads from inside this loop: `em->clear()` would
     * detach the round the loop is still iterating, which `claim*()` refreshes. So the
     * prewarm belongs off the tick entirely, as a queued message — see
     * `docs/superpowers/plans/2026-10-28-tournament-concurrency-and-queues.md` §3.4. Until
     * then the next reader builds it, in its own request, from fresh state.
     */

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CompetitionRoundRepository $roundRepository,
        private readonly CompetitionFixtureRepository $fixtureRepository,
        private readonly CompetitionResultRepository $resultRepository,
        private readonly CompetitionEntrantSquadRepository $squadRepository,
        private readonly CompetitionScheduleCalculator $scheduleCalculator,
        private readonly MatchEngineRegistry $matchEngineRegistry,
        private readonly RewardApplierService $rewardApplierService,
        private readonly PushNotificationService $pushNotificationService,
        private readonly MessageBusInterface $messageBus,
        private readonly ?InboxService $inboxService = null,
        private readonly ?TournamentCardService $cardService = null,
    ) {}

    /**
     * Queues every due round for resolution, one message each.
     *
     * What the cron calls, and the change that matters most for running many tournaments
     * concurrently: resolving a round runs the match engine and narrative generation for
     * every fixture in it, up to 32, and this tick used to do that for *every* due round
     * inline in one process. It now writes one row per due round and the consumer decides
     * how fast to drain them.
     *
     * Dispatch is not deduped — see dispatchDueDraws() for why that is deliberate rather
     * than an oversight.
     *
     * @return int Number of rounds queued.
     */
    public function dispatchDueResults(\DateTimeImmutable $now): int
    {
        $queued = 0;
        foreach ($this->roundRepository->findDueForResults($now) as $round) {
            $this->messageBus->dispatch(new ResolveCompetitionRoundMessage((string) $round->getId()));
            $queued++;
        }

        return $queued;
    }

    /**
     * Publishes one round's results if its claim can be taken.
     *
     * The single per-round implementation, shared by the queue handler and by
     * publishDueResults() below, so the synchronous and queued paths cannot drift.
     *
     * @return bool False when another tick (or handler) holds the lease, or the round is no
     *              longer DRAWN — both ordinary, not errors.
     */
    public function publishResultsIfClaimable(CompetitionRound $round, \DateTimeImmutable $now): bool
    {
        if (!$this->claimResults($round, $now)) {
            return false;
        }

        $this->publishResults($round, $now);

        return true;
    }

    /**
     * Publishes results for every due round inline.
     *
     * Kept as the synchronous driver: it is what the tests exercise, and a usable fallback if
     * the `competition` consumer is not running. Production goes through
     * dispatchDueResults().
     *
     * @return int Number of rounds this call actually published results for.
     */
    public function publishDueResults(\DateTimeImmutable $now): int
    {
        $published = 0;
        foreach ($this->roundRepository->findDueForResults($now) as $round) {
            if ($this->publishResultsIfClaimable($round, $now)) {
                $published++;
            }
        }

        return $published;
    }

    /**
     * Admin-only test tool: forces a single DRAWN round's PENDING fixture to resolve
     * immediately, bypassing the round's matchesResolveAt wait entirely — for exercising
     * round-by-round competition processing locally without waiting out real durations.
     * Shares the same claim, resolution, and round-finalization logic as the scheduled
     * cron path (publishDueResults()), just triggered per-fixture instead of per-due-round,
     * so a forced result is indistinguishable from a naturally processed one.
     *
     * Returns null when the tie was a walkover (a side's club no longer exists), which has
     * no match and so no result row.
     *
     * @throws \RuntimeException if the fixture is already resolved, is a bye (nothing to
     *         simulate — no opposing entrant), or its round isn't currently DRAWN (not yet
     *         drawn, or already RESULTS_PUBLISHED/CANCELLED).
     */
    public function forceResolveFixture(CompetitionFixture $fixture): ?CompetitionResult
    {
        if ($fixture->getProcessedAt() !== null) {
            throw new \RuntimeException('This fixture has already been resolved.');
        }
        if ($fixture->getHomeEntrant() === null || $fixture->getAwayEntrant() === null) {
            throw new \RuntimeException('This fixture has no opposing entrant yet — nothing to simulate.');
        }

        $round = $fixture->getRound();
        if ($round->getStatus() !== CompetitionRoundStatus::DRAWN) {
            throw new \RuntimeException('This round is no longer processable.');
        }

        $now = new \DateTimeImmutable();

        if ($round->getResolveLockedAt() === null) {
            if (!$this->claimResults($round, $now)) {
                throw new \RuntimeException('Could not claim this round for processing — a scheduled tick may be running it right now. Try again.');
            }
        }

        $this->resolveFixture($fixture, $round, $now);
        $this->em->flush();

        $remainingFixtures  = $this->fixtureRepository->findByRoundOrderedBySlot($round);
        $roundFullyResolved = true;
        $winners             = [];
        foreach ($remainingFixtures as $roundFixture) {
            if ($roundFixture->getProcessedAt() === null) {
                $roundFullyResolved = false;
                break;
            }
            if ($roundFixture->getWinnerEntrant() !== null) {
                $winners[] = $roundFixture->getWinnerEntrant();
            }
        }

        if ($roundFullyResolved) {
            $this->finalizeRound($round, $now, $winners);
        }

        // A walkover (one side's club is gone) settles the tie without a match, so it has no
        // result row: null, and the caller says so.
        if ($fixture->getStatus() === CompetitionFixtureStatus::BYE) {
            return null;
        }

        return $this->resultRepository->findOneBy(['fixture' => $fixture])
            ?? throw new \RuntimeException('Fixture was resolved but no result was recorded — this should never happen.');
    }

    /**
     * Claim-lock: an atomic conditional UPDATE, not ORM flush+catch. Deliberately leaves
     * `status` at DRAWN — see class docblock.
     */
    /**
     * Takes the resolve lease for this round, or reports that someone else holds it.
     *
     * `resolve_locked_at IS NULL` used to make a claim unreleasable: the claim commits here
     * through raw SQL, so **any** later failure — a DB error, a timeout, anything thrown
     * between here and the end of the round — left the lock set with no predicate that could
     * ever match it again. The round stayed DRAWN and claimed, every later tick skipped it,
     * and the only recovery was an admin force-resolving each fixture by hand.
     *
     * A claim older than CompetitionRound::CLAIM_LEASE_SECONDS is now reclaimable. Retrying
     * is safe: publishResults() skips any fixture that already carries `processedAt`, and a
     * round's work lands in one flush, so a reclaimed round either continues from where the
     * last attempt stopped or redoes work that was never committed.
     */
    private function claimResults(CompetitionRound $round, \DateTimeImmutable $now): bool
    {
        $affected = $this->em->getConnection()->executeStatement(
            <<<'SQL'
            UPDATE competition_round
               SET resolve_locked_at = :now
             WHERE id = :id
               AND status = :drawn
               AND (resolve_locked_at IS NULL OR resolve_locked_at < :reclaimBefore)
            SQL,
            [
                'now'           => $now->format('Y-m-d H:i:s'),
                'id'            => $round->getId()->toRfc4122(),
                'drawn'         => CompetitionRoundStatus::DRAWN->value,
                'reclaimBefore' => $now->modify(sprintf('-%d seconds', CompetitionRound::CLAIM_LEASE_SECONDS))->format('Y-m-d H:i:s'),
            ],
        );

        if ($affected === 0) {
            return false;
        }

        $this->em->refresh($round);

        return true;
    }

    private function publishResults(CompetitionRound $round, \DateTimeImmutable $now): void
    {
        $winners = [];
        foreach ($this->fixtureRepository->findByRoundOrderedBySlot($round) as $fixture) {
            if ($fixture->getProcessedAt() !== null) {
                // Defensive: already resolved by a prior partial run (e.g. forceResolveFixture).
                if ($fixture->getWinnerEntrant() !== null) {
                    $winners[] = $fixture->getWinnerEntrant();
                }
                continue;
            }

            $winner = $this->resolveFixture($fixture, $round, $now);
            if ($winner !== null) {
                $winners[] = $winner;
            }
        }

        $this->finalizeRound($round, $now, $winners);
    }

    /**
     * Post-loop side effects — only called once every fixture in $round has been resolved.
     *
     * @param list<CompetitionEntrant> $winners
     */
    private function finalizeRound(CompetitionRound $round, \DateTimeImmutable $now, array $winners): void
    {
        $activeCompetition = $round->getActiveCompetition();

        $round->setStatus(CompetitionRoundStatus::RESULTS_PUBLISHED);
        // Released in the same flush as the status, so
        // `resolve_locked_at IS NOT NULL AND status = 'drawn'` means exactly "being resolved
        // right now, or a tick died mid-round" — which is monitorable, and is what the lease
        // in claimResults() reclaims.
        $round->setResolveLockedAt(null);
        $round->setCompletedAt($now);

        if ($this->isFinalRound($round)) {
            // The final's losers aren't passed in $winners — re-derive them from the round's own
            // fixtures (cheap: only ever runs once per competition, when it actually ends) so the
            // runner-up(s) can be told the tournament is over too, not just the champion.
            $runnersUp = [];
            foreach ($this->fixtureRepository->findByRoundOrderedBySlot($round) as $fixture) {
                $fixtureWinner = $fixture->getWinnerEntrant();
                $home          = $fixture->getHomeEntrant();
                $away          = $fixture->getAwayEntrant();
                if ($fixtureWinner !== null && $home !== null && $away !== null) {
                    $runnersUp[] = $fixtureWinner === $home ? $away : $home;
                }
            }

            foreach ($winners as $winner) {
                $this->cardService?->closeRun($winner, $round->getRoundIndex() + 1);
                $winner->setStatus(CompetitionEntrantStatus::WINNER);
                $this->rewardApplierService->applyVictorPrize($winner, $activeCompetition);
            }
            $activeCompetition->setStatus(ActiveCompetitionStatus::COMPLETED);
            $activeCompetition->setCompletedAt($now);

            // Both sides get IDENTICAL neutral copy — the winners' old "Champions!" gave a
            // sealed final away on the lock screen just as plainly as a scoreline would. Still
            // two calls rather than one, because the `result` key differs per side and is part
            // of the published contract; it rides in `data`, which the OS never renders.
            $this->pushNotificationService->notifyUsers(
                self::userIdsOf($winners),
                self::COMPETITION_COMPLETED_TITLE,
                self::COMPETITION_COMPLETED_BODY,
                ['type' => 'COMPETITION_COMPLETED', 'competitionId' => (string) $activeCompetition->getId(), 'result' => 'WON'],
            );
            if ($runnersUp !== []) {
                $this->pushNotificationService->notifyUsers(
                    self::userIdsOf($runnersUp),
                    self::COMPETITION_COMPLETED_TITLE,
                    self::COMPETITION_COMPLETED_BODY,
                    ['type' => 'COMPETITION_COMPLETED', 'competitionId' => (string) $activeCompetition->getId(), 'result' => 'RUNNER_UP'],
                );
            }
        } else {
            // Every winner of an earlier round earns half of the next round's prize (the
            // final pays the full victorPrize). Delivered as inbox offers like the final's.
            foreach ($winners as $winner) {
                $this->rewardApplierService->applyRoundPrize($winner, $activeCompetition, $round->getRoundIndex(), $round->getLabel());
            }
            $this->scheduleNextRoundDraw($round, $now);
        }

        $this->em->flush();

        // Prune the engine inputs only once COMPLETED is actually committed.
        //
        // These rows are the match engine's only source for each entrant's XI, staff and
        // club tuning keys, so dropping them is safe exactly when no further fixture can
        // resolve — and not one statement earlier. deleteForCompetition() is raw SQL and
        // commits on its own, so running it before the flush above would, on a failed
        // flush, leave a competition that is not COMPLETED with no way to resolve its
        // remaining fixtures. Ordering it after is the difference between a pruned finished
        // bracket and a permanently stuck live one.
        if ($activeCompetition->getStatus() === ActiveCompetitionStatus::COMPLETED) {
            $this->squadRepository->deleteForCompetition((string) $activeCompetition->getId());
        }
    }

    /**
     * Writes the next round's scheduledAt = now + intermissionSeconds. Drawing it is
     * CompetitionDrawService's job, on a later tick.
     *
     * **The final is the exception: it is scheduled for `now`, so the next draw tick picks it
     * up immediately.** Once the semi-final has resolved there are exactly two entrants left
     * and therefore exactly one possible fixture — the draw cannot reveal anything, so making
     * the two finalists sit through an intermission before being told who they already know
     * they are playing is dead time. Every other round keeps its intermission, where the draw
     * genuinely resolves which of the remaining winners meet.
     *
     * This sets the clock rather than calling CompetitionDrawService inline on purpose: the
     * draw stays behind its own atomic claim-lock (the single path that moves a round out of
     * DRAW_PENDING), there is no service cycle between results and draw, and the final still
     * gets drawRound()'s normal fixture seeding, inbox messages and push. The cost is up to
     * one cron tick (60s) rather than literal immediacy.
     */
    private function scheduleNextRoundDraw(CompetitionRound $completedRound, \DateTimeImmutable $now): void
    {
        $activeCompetition = $completedRound->getActiveCompetition();
        $nextRound         = $this->roundRepository->findByCompetitionAndIndex($activeCompetition, $completedRound->getRoundIndex() + 1);
        if ($nextRound === null) {
            return;
        }

        $roundCount          = count(BracketLabeler::labelsForCapacity($activeCompetition->getEntrantCapacity()));

        if ($nextRound->getRoundIndex() === $roundCount) {
            $nextRound->setScheduledAt($now);

            return;
        }

        $totalSeconds         = $activeCompetition->getEndsAt()->getTimestamp() - $activeCompetition->getStartsAt()->getTimestamp();
        $intervalSeconds       = $this->scheduleCalculator->intervalSeconds($totalSeconds, $roundCount);
        [, $intermissionSeconds] = $this->scheduleCalculator->splitInterval($intervalSeconds, $activeCompetition->getTemplate()->getIntermissionRatio());

        $nextRound->setScheduledAt($now->modify(sprintf('+%d seconds', $intermissionSeconds)));
    }

    private function resolveFixture(CompetitionFixture $fixture, CompetitionRound $round, \DateTimeImmutable $now): ?CompetitionEntrant
    {
        $home = $fixture->getHomeEntrant();
        $away = $fixture->getAwayEntrant();

        if ($home === null || $away === null) {
            // The no-registration-deadline design means byes shouldn't occur in Phase 1 (capacities
            // are powers of 2, locking only happens on exact capacity fill) — this is a defensive
            // fallback, not an expected path: advance whichever side exists so a stuck edge case
            // doesn't wedge the whole bracket.
            $survivor = $home ?? $away;
            $fixture->setStatus(CompetitionFixtureStatus::BYE);
            $fixture->setWinnerEntrant($survivor);
            $fixture->setProcessedAt($now);
            if ($survivor !== null) {
                $this->cardService?->releaseRound($survivor, $round->getRoundIndex());
            }

            return $survivor;
        }

        // A side whose club is gone (sold, liquidated or deleted mid-competition) forfeits:
        // the other side goes through on a walkover and no match is played. See
        // resolveWalkover().
        $homeGone = $home->getClub() === null;
        $awayGone = $away->getClub() === null;
        if ($homeGone || $awayGone) {
            // Both gone: nobody can play, so the home entry is carried through and will
            // forfeit its next tie in turn (or win nothing, prizes skip a club-less entry).
            $winner = ($homeGone && !$awayGone) ? $away : $home;

            return $this->resolveWalkover($fixture, $round, $now, $winner, $winner === $home ? $away : $home);
        }

        $engine = $this->matchEngineRegistry->resolveFor($round->getMatchEngineIdentifier());

        // Both squads in one query. The engine reads the XI, staff and club tuning keys from
        // these rows and nowhere else, so this is the one place a resolution pass touches
        // competition_entrant_squad.
        $squads   = $this->squadRepository->findByEntrants([$home, $away]);
        $homeSide = MatchEngineSideFactory::fromEntrant($home, $squads[(string) $home->getId()] ?? null);
        $awaySide = MatchEngineSideFactory::fromEntrant($away, $squads[(string) $away->getId()] ?? null);

        // Tournament cards: counters resolve first, what is left becomes engine thresholds.
        // Each side that brought cards also gets a replay of the tie without them (same seed,
        // no narrative) for the post-match verdict. See TournamentCardService::recordTie().
        $cardsBySide = ['home' => [], 'away' => []];
        $cardPlan    = null;
        if ($this->cardService !== null) {
            $cardsBySide = ['home' => $this->cardService->enteredCards($home, $round->getRoundIndex()), 'away' => $this->cardService->enteredCards($away, $round->getRoundIndex())];
            if ($cardsBySide['home'] !== [] || $cardsBySide['away'] !== []) {
                $cardPlan = $this->cardService->plan($cardsBySide['home'], $cardsBySide['away']);
            }
        }

        $context     = MatchEngineContext::forCupTie((string) $fixture->getId(), $round->getMatchEngineIdentifier(), $cardPlan?->modifiers);
        $matchResult = $engine->resolve($homeSide, $awaySide, $context);

        $replays = [];
        if ($cardPlan !== null && $this->cardService !== null) {
            foreach (['home', 'away'] as $side) {
                if ($cardsBySide[$side] !== []) {
                    $without        = $this->cardService->planWithout($cardsBySide['home'], $cardsBySide['away'], $side);
                    $replays[$side] = $engine->resolve($homeSide, $awaySide, $context->withCards($without->modifiers));
                }
            }
        }

        // Detached the moment the engine has run, because nothing below this line reads them
        // again. Left managed, each squad is held twice for the rest of the round — the
        // entity, plus the UnitOfWork's original-data copy of its decoded players/staff JSON
        // — so a 32-fixture pass ends up holding 64 of them at once. That accumulation, not
        // any single fixture, is what a snapshot near SnapshotValidator::MAX_SNAPSHOT_BYTES
        // would turn into an OOM in a consumer bounded at 256M, so this is the counterpart
        // to that cap rather than an optimisation. em->clear() is not available here: it
        // would detach the round the caller is still iterating (see processRound's note).
        foreach ($squads as $squad) {
            $this->em->detach($squad);
        }

        $usedTiebreak = false;
        $winner       = match (true) {
            $matchResult->homeScore > $matchResult->awayScore => $home,
            $matchResult->awayScore > $matchResult->homeScore => $away,
            $matchResult->wentToPenalties => ($matchResult->penaltyHomeScore > $matchResult->penaltyAwayScore ? $home : $away),
            // Defensive fallback only — DeterministicEngine now guarantees a decisive result
            // via extra time + penalties, so this branch is unreachable in practice; kept in
            // case an engine that hasn't implemented ET/penalties yet (e.g. a future real AI
            // tier) ever produces a level score.
            default => (function () use ($home, $away, $fixture, &$usedTiebreak): CompetitionEntrant {
                $usedTiebreak = true;

                return $this->breakTie($home, $away, $fixture);
            })(),
        };
        $loser = $winner === $home ? $away : $home;

        $homeClubJson = $this->clubJsonOf($home);
        $awayClubJson = $this->clubJsonOf($away);

        $result = new CompetitionResult(
            $fixture,
            $matchResult->homeScore,
            $matchResult->awayScore,
            $round->getMatchEngineIdentifier(),
            $homeClubJson,
            $awayClubJson,
            $matchResult->homeLineup,
            $matchResult->awayLineup,
        );
        $result->setNarrativePayload($matchResult->narrativePayload);
        $result->setReport($matchResult->report);
        $result->setShootoutInfo($matchResult->wentToExtraTime, $matchResult->wentToPenalties, $matchResult->penaltyHomeScore, $matchResult->penaltyAwayScore);

        // The event log and the derivation audit go to their own row. Both are admin-only,
        // and holding them on the result meant every public bracket read, every
        // GET /api/matches/{id} and every club-hub query decoded them. Persisted in the same
        // flush as the result, so Doctrine orders the inserts by the association and the
        // audit cannot land before the row it points at.
        $audit = new CompetitionResultAudit(
            $result,
            $matchResult->eventLog,
            $this->buildComputationAudit(
                $fixture,
                $round,
                $home,
                $away,
                $winner,
                $engine,
                $matchResult,
                $usedTiebreak,
            ),
        );
        $this->em->persist($result);
        $this->em->persist($audit);

        if ($cardPlan !== null && $this->cardService !== null) {
            $this->cardService->recordTie($result, $round, $home, $away, $winner, $cardPlan, $matchResult, $cardsBySide, $replays);
        }
        // The beaten side's cards for rounds it will not reach go back to its owner.
        $this->cardService?->closeRun($loser, $round->getRoundIndex() + 1);

        $fixture->setStatus(CompetitionFixtureStatus::COMPLETE);
        $fixture->setWinnerEntrant($winner);
        $fixture->setProcessedAt($now);

        $loser->setStatus(CompetitionEntrantStatus::ELIMINATED);
        $loser->setEliminatedInRound($round);

        // Every fixture's result — not just when a round completes — gets its own push, as a
        // SINGLE call to both sides with copy that reveals nothing: no scoreline, no outcome in
        // the title. This reverses a deliberate September decision to send two pushes titled
        // "Victory!"/"Eliminated", and it is not a style preference — a cup tie of the player's
        // own is sealed until they reveal it in MatchUX, and `SendPushNotificationMessageHandler`
        // sends every push via `withNotification(...)`, so the OS renders the title and body
        // itself on a locked screen. The client can suppress its own foreground banner but not
        // the notification shade, so neutral copy here is the only place the seal can hold.
        // **Do not restore per-outcome titles, and do not put the scoreline in the body.**
        // One call rather than two because the `data` payload is identical for both sides, so
        // client-side handling (fetch by fixtureId) is unaffected by which side received it.
        // FCM data values must be strings and the message has a hard
        // ~4KB size cap, so (unlike this method's other side effects) the full result payload
        // isn't embedded here — same notify-only contract as ROUND_DRAWN/NEW_REGISTRANT. The
        // client re-fetches with the `fixtureId` below, from **GET /api/matches/{fixtureId}**.
        // It used to be told to re-fetch GET /api/competitions/{id} and read that fixture's
        // `result` block; the bracket no longer carries one, because per-fixture match detail
        // measured at ~74% of an 805KB response at capacity 64 and the match endpoint already
        // served the same thing.
        // Frozen display names, not the live clubs': the scoreline is a label, and it has to
        // read the same after an entrant's club is deleted as it did when the tie was played.
        $scoreline     = sprintf('%s %d-%d %s', $home->getDisplayName(), $matchResult->homeScore, $matchResult->awayScore, $away->getDisplayName());
        $competitionId = (string) $round->getActiveCompetition()->getId();
        $fixtureId     = (string) $fixture->getId();
        $templateName  = $round->getActiveCompetition()->getTemplate()->getName();

        if ($this->inboxService !== null) {
            foreach ([$home, $away] as $sideEntrant) {
                // An entry can outlive its club (CompetitionEntrant::$club); there is then no
                // inbox to deliver to, and the other side must still get its mail.
                $sideClub = $sideEntrant->getClub();
                if ($sideClub === null) {
                    continue;
                }
                $this->inboxService->createMessage(
                    club: $sideClub,
                    senderType: MessageSenderType::COMPETITION,
                    senderName: $templateName,
                    subject: sprintf('Match Result (%s): %s', $round->getLabel(), $scoreline),
                    body: sprintf('Full-time in the %s of the %s: %s.', $round->getLabel(), $templateName, $scoreline),
                    offerData: [
                        'type'          => 'MATCH_RESULT',
                        'link'          => ['kind' => 'match', 'id' => $fixtureId],
                        'competitionId' => $competitionId,
                        'roundId'       => (string) $round->getId(),
                        'fixtureId'     => $fixtureId,
                    ],
                    relatedEntityType: 'competition_fixture',
                    relatedEntityId: $fixtureId,
                );
            }

            $this->inboxService->createMessage(
                club: $loser->getClub(),
                senderType: MessageSenderType::COMPETITION,
                senderName: $templateName,
                subject: sprintf('Eliminated from %s', $templateName),
                body: sprintf('Your club was knocked out in the %s of the %s (%s).', $round->getLabel(), $templateName, $scoreline),
                offerData: [
                    'type'          => 'COMPETITION_ELIMINATED',
                    'link'          => ['kind' => 'competition', 'id' => $competitionId],
                    'competitionId' => $competitionId,
                    'roundId'       => (string) $round->getId(),
                    'fixtureId'     => $fixtureId,
                ],
                relatedEntityType: 'active_competition',
                relatedEntityId: $competitionId,
            );
        }

        $resultData = [
            'type'          => 'MATCH_RESULT',
            'competitionId' => $competitionId,
            'roundId'       => (string) $round->getId(),
            'fixtureId'     => $fixtureId,
        ];

        $this->pushNotificationService->notifyUsers(
            array_values(array_unique(self::userIdsOf([$winner, $loser]))),
            'Full time',
            sprintf('Your %s result is in — tap to reveal.', $round->getLabel()),
            $resultData,
        );

        return $winner;
    }

    /**
     * Settles a tie one side has forfeited because its club no longer exists.
     *
     * Courtney (2026-12-05): a club sold while its competition is under way loses its next
     * game, then it is gone. No match is simulated: the fixture is marked BYE (a tie settled
     * without a match, which the bracket already renders with both names and the winner
     * flagged, and which no match list shows as a played game), with the survivor as winner.
     * The survivor still earns this round's prize through finalizeRound(), because it is
     * returned as a winner like any other; a club-less winner earns nothing there because
     * RewardApplierService skips an entry with no club.
     */
    private function resolveWalkover(
        CompetitionFixture $fixture,
        CompetitionRound $round,
        \DateTimeImmutable $now,
        CompetitionEntrant $winner,
        CompetitionEntrant $loser,
    ): CompetitionEntrant {
        $fixture->setStatus(CompetitionFixtureStatus::BYE);
        $fixture->setWinnerEntrant($winner);
        $fixture->setProcessedAt($now);

        // Nobody played, so this round's cards were not used on either side.
        $this->cardService?->closeRun($loser, $round->getRoundIndex());
        $this->cardService?->releaseRound($winner, $round->getRoundIndex());
        $loser->setStatus(CompetitionEntrantStatus::ELIMINATED);
        $loser->setEliminatedInRound($round);

        $winnerClub = $winner->getClub();
        if ($winnerClub !== null) {
            $competitionId = (string) $round->getActiveCompetition()->getId();
            $templateName  = $round->getActiveCompetition()->getTemplate()->getName();

            $this->inboxService?->createMessage(
                club: $winnerClub,
                senderType: MessageSenderType::COMPETITION,
                senderName: $templateName,
                subject: sprintf('Walkover (%s): %s withdrew', $round->getLabel(), $loser->getDisplayName()),
                body: sprintf(
                    '%s have withdrawn from the %s, so you go through the %s on a walkover.',
                    $loser->getDisplayName(),
                    $templateName,
                    $round->getLabel(),
                ),
                offerData: [
                    'type'          => 'COMPETITION_WALKOVER',
                    'link'          => ['kind' => 'competition', 'id' => $competitionId],
                    'competitionId' => $competitionId,
                    'roundId'       => (string) $round->getId(),
                    'fixtureId'     => (string) $fixture->getId(),
                ],
                relatedEntityType: 'active_competition',
                relatedEntityId: $competitionId,
            );
        }

        return $winner;
    }

    /**
     * Owning user ids for a set of entrants, skipping any whose club has been deleted.
     *
     * An entry outlives its club (CompetitionEntrant::$club) so that it stays displayable in
     * the bracket; there is no one left to push to for such an entry, and a null here would
     * take the whole notification — everybody else's included — down with it.
     *
     * @param  list<CompetitionEntrant> $entrants
     * @return list<string>
     */
    private static function userIdsOf(array $entrants): array
    {
        $userIds = [];
        foreach ($entrants as $entrant) {
            $club = $entrant->getClub();
            if ($club !== null) {
                $userIds[] = (string) $club->getUser()->getId();
            }
        }

        return $userIds;
    }

    /**
     * The club copy frozen onto a result.
     *
     * This is now a plain read: the entrant already stores the resolved display block, so
     * there is nothing left to normalise at resolve time. It used to re-run the whole
     * normaliser over the entrant's full snapshot on every fixture.
     *
     * @return array<string, mixed>
     */
    private function clubJsonOf(CompetitionEntrant $entrant): array
    {
        return $entrant->getClubDisplayJson();
    }

    private function breakTie(CompetitionEntrant $home, CompetitionEntrant $away, CompetitionFixture $fixture): CompetitionEntrant
    {
        $rng = new SeededRng(SeededRng::hashId($fixture->getId()->toRfc4122() . ':tiebreak'));

        return $rng->chance(0.5) ? $home : $away;
    }

    private function isFinalRound(CompetitionRound $round): bool
    {
        $labels = BracketLabeler::labelsForCapacity($round->getActiveCompetition()->getEntrantCapacity());

        return $round->getRoundIndex() === count($labels);
    }

    /**
     * Builds or enriches the engine-agnostic computation audit stored on CompetitionResult,
     * ensuring every tournament match result records how it was derived regardless of which
     * MatchEngineInterface resolved the fixture.
     *
     * @return array<string, mixed>
     */
    private function buildComputationAudit(
        CompetitionFixture $fixture,
        CompetitionRound $round,
        CompetitionEntrant $home,
        CompetitionEntrant $away,
        CompetitionEntrant $winner,
        MatchEngineInterface $engine,
        MatchEngineResult $matchResult,
        bool $usedTiebreak,
    ): array {
        $requestedEngine = ($round->getMatchEngineIdentifier() ?? \App\Enum\Competition\MatchEngineIdentifier::DETERMINISTIC)->value;
        $audit           = $matchResult->computationAudit ?? [
            'schemaVersion' => 1,
            'engine'        => [
                'requestedEngine' => $requestedEngine,
                'resolvedBy'      => $requestedEngine,
                'engineClass'     => $engine::class,
                'delegatedFrom'   => null,
                'fallbackReason'  => null,
            ],
            'fixture' => [
                'fixtureId'  => $fixture->getId()->toRfc4122(),
                'rngSeed'    => SeededRng::hashId($fixture->getId()->toRfc4122()),
                'allowDraws' => false,
            ],
            'entrants' => [
                // Club id and name off the entry rather than the live club row, which an
                // entry outlives (CompetitionEntrant::$club). An audit record of a tie that
                // was played must not depend on both clubs still existing to be written.
                'home' => [
                    'entrantId'       => (string) $home->getId(),
                    'clubId'          => $home->getClubIdValue(),
                    'clubName'        => $home->getDisplayName(),
                    'seed'            => $home->getSeed(),
                    'snapshotVersion' => $home->getSnapshotVersion(),
                ],
                'away' => [
                    'entrantId'       => (string) $away->getId(),
                    'clubId'          => $away->getClubIdValue(),
                    'clubName'        => $away->getDisplayName(),
                    'seed'            => $away->getSeed(),
                    'snapshotVersion' => $away->getSnapshotVersion(),
                ],
            ],
        ];

        $audit['engine'] = array_merge($audit['engine'] ?? [], [
            'requestedEngine' => $requestedEngine,
            'engineClass'     => $engine::class,
        ]);

        $audit['round'] = [
            'competitionId' => (string) $round->getActiveCompetition()->getId(),
            'roundId'       => (string) $round->getId(),
            'roundIndex'    => $round->getRoundIndex(),
            'label'         => $round->getLabel(),
            'slotIndex'     => $fixture->getSlotIndex(),
        ];

        $resolutionMethod = $usedTiebreak
            ? 'tiebreak_coin_flip'
            : ($matchResult->wentToPenalties ? 'penalties' : ($matchResult->wentToExtraTime ? 'extra_time' : 'regulation'));

        $audit['outcome'] = array_merge($audit['outcome'] ?? [], [
            'homeScore'        => $matchResult->homeScore,
            'awayScore'        => $matchResult->awayScore,
            'wentToExtraTime'  => $matchResult->wentToExtraTime,
            'wentToPenalties'  => $matchResult->wentToPenalties,
            'penaltyHomeScore' => $matchResult->penaltyHomeScore,
            'penaltyAwayScore' => $matchResult->penaltyAwayScore,
            'usedTiebreak'     => $usedTiebreak,
            'tiebreakSeed'     => $usedTiebreak ? SeededRng::hashId($fixture->getId()->toRfc4122() . ':tiebreak') : null,
            'winnerSide'       => $winner === $home ? 'home' : 'away',
            'winnerEntrantId'  => (string) $winner->getId(),
            'winnerClubId'     => $winner->getClubIdValue(),
            'resolutionMethod' => $resolutionMethod,
        ]);

        return $audit;
    }

}
