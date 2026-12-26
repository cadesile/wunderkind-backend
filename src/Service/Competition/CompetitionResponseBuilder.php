<?php

declare(strict_types=1);

namespace App\Service\Competition;

use App\Entity\TournamentCard\OwnerTournamentCard;
use App\Repository\TournamentCard\OwnerTournamentCardRepository;

use App\Entity\Club;
use App\Entity\Competition\ActiveCompetition;
use App\Entity\Competition\CompetitionEntrant;
use App\Entity\Competition\CompetitionFixture;
use App\Entity\Competition\CompetitionResult;
use App\Entity\Competition\CompetitionRound;
use App\Entity\Competition\CompetitionTemplate;
use App\Entity\Competition\RewardTemplate;
use App\Enum\Appearance\TrophyFinish;
use App\Enum\Appearance\TrophyStyle;
use App\Enum\Competition\ActiveCompetitionStatus;
use App\Enum\Competition\CompetitionEntrantStatus;
use App\Enum\Competition\CompetitionFixtureStatus;
use App\Enum\Competition\CompetitionRoundStatus;
use App\Repository\Competition\CompetitionEntrantRepository;
use App\Repository\Competition\CompetitionFixtureRepository;
use App\Repository\Competition\CompetitionResultRepository;
use App\Repository\Competition\CompetitionRoundRepository;

/**
 * Builds the body of GET /api/competitions/{id}.
 *
 * Lifted out of CompetitionController for two reasons. The cron passes that change a bracket
 * need to prebuild this document, and they cannot reach a controller action to do it. And
 * ClubHubController was injecting CompetitionController purely to reuse
 * serializeInstanceSummary() — a controller depending on a controller.
 *
 * The split that matters here is **shared versus per-viewer**. Exactly one key of the
 * response varies by caller: `viewer`. Everything else — the summary, `entrants`, the whole
 * `rounds` bracket — is identical for everyone, which is what makes a single cached document
 * per competition correct rather than a cache keyed per club. sharedDocument() produces that
 * part (carrying `viewer => null`), and the request overwrites `viewer` and `serverTime` on
 * top of it.
 */
class CompetitionResponseBuilder
{
    /**
     * Shape version of the prebuilt `GET /api/competitions/{id}` document.
     *
     * Part of the state fingerprint, so bumping it invalidates every stored
     * `competition_response_cache` row AND every client ETag at once. Bump it in the same
     * commit as any change to the keys `sharedDocument()` emits — adding a field is not a
     * state change, so nothing else in the fingerprint would move and clients would keep
     * being served the old shape from cache, indefinitely for a competition that has already
     * COMPLETED.
     *
     * 2: `rounds[].roundId` added.
     * 3: `rounds[].fixtures[].winnerSide` added, and `home`/`away` now fall back to the
     *    result's frozen club copy when the entrant row is gone. The second half is why this
     *    bump matters more than usual: the brackets it repairs belong to COMPLETED
     *    competitions, whose state never moves again, so without it a damaged document would
     *    be served from cache forever.
     */
    private const DOCUMENT_SCHEMA_VERSION = 5; // 5: `cardsPerRound`, 2026-12-25

    public function __construct(
        private readonly CompetitionEntrantRepository $entrantRepository,
        private readonly CompetitionRoundRepository $roundRepository,
        private readonly CompetitionFixtureRepository $fixtureRepository,
        private readonly CompetitionResultRepository $resultRepository,
        private readonly EligibilityEvaluator $eligibilityEvaluator,
        private readonly ?OwnerTournamentCardRepository $ownerCardRepository = null,
    ) {}

    /**
     * The viewer-independent response body: summary, entrants and the full bracket.
     *
     * `viewer` is present and null. Leaving the key in place means the request path
     * overwrites it rather than appending it, so the key order a client sees does not depend
     * on whether the response came from the cache or was just built.
     *
     * @return array<string, mixed>
     */
    public function sharedDocument(ActiveCompetition $activeCompetition): array
    {
        // Load every entrant once, up front. The rounds loop below reaches through each
        // fixture's home/away association, and those are lazy proxies — so without this the
        // bracket resolved them one SELECT at a time, up to 64 round trips before the
        // entrant listing at the end of this method asked for the same rows again. Doctrine's
        // identity map means that listing is now served from memory.
        $entrants = $this->entrantRepository->findByCompetitionOrderedByRegistration($activeCompetition);

        $roundEntities     = $this->roundRepository->findByCompetitionOrderedByIndex($activeCompetition);
        $roundsByIndex     = [];
        $fixturesByRoundId = [];
        $allFixtureIds     = [];
        foreach ($roundEntities as $round) {
            $roundsByIndex[$round->getRoundIndex()]          = $round;
            $fixtures                                        = $this->fixtureRepository->findByRoundOrderedBySlot($round);
            $fixturesByRoundId[$round->getId()->toRfc4122()] = $fixtures;
            foreach ($fixtures as $fixture) {
                $allFixtureIds[] = $fixture->getId();
            }
        }

        $resultsByFixtureId = $this->resultRepository->findByFixtureIds($allFixtureIds);
        $capacity           = $activeCompetition->getEntrantCapacity();
        $labels             = BracketLabeler::labelsForCapacity($capacity);

        $rounds = [];
        foreach ($labels as $i => $label) {
            $roundIndex = $i + 1;
            $key        = BracketLabeler::keyForLabel($label);
            $slotCount  = BracketLabeler::slotCountForRound($capacity, $roundIndex);
            $round      = $roundsByIndex[$roundIndex] ?? null;

            if ($round === null) {
                $placeholderFixtures = [];
                for ($slot = 0; $slot < $slotCount; $slot++) {
                    $placeholderFixtures[] = $this->buildTbdFixture($slot);
                }

                $rounds[] = [
                    'roundIndex'       => $roundIndex,
                    // Null, not absent: a `future` round has no CompetitionRound row yet, and
                    // a client that reads `roundId` must see the same key shape on every round.
                    'roundId'          => null,
                    'key'              => $key,
                    'label'            => $label,
                    'status'           => 'future',
                    'drawAt'           => null,
                    'scheduledAt'      => null,
                    'startedAt'        => null,
                    'kickoffAt'        => null,
                    'matchesResolveAt' => null,
                    'fixtures'         => $placeholderFixtures,
                ];
                continue;
            }

            $existingFixtures = $fixturesByRoundId[$round->getId()->toRfc4122()] ?? [];
            if ($existingFixtures === []) {
                $fixtures = [];
                for ($slot = 0; $slot < $slotCount; $slot++) {
                    $fixtures[] = $this->buildTbdFixture($slot);
                }
            } else {
                $fixtures = array_map(
                    function (CompetitionFixture $f) use ($resultsByFixtureId): array {
                        $resultEntity = $resultsByFixtureId[(string) $f->getId()] ?? null;

                        $score = null;
                        if ($resultEntity !== null) {
                            $score = [
                                'home'      => $resultEntity->getHomeScore(),
                                'away'      => $resultEntity->getAwayScore(),
                                'extraTime' => $resultEntity->isWentToExtraTime(),
                                'penalties' => $resultEntity->isWentToPenalties()
                                    ? ['home' => $resultEntity->getPenaltyHomeScore(), 'away' => $resultEntity->getPenaltyAwayScore()]
                                    : null,
                            ];
                        }

                        return [
                            'fixtureId'       => (string) $f->getId(),
                            'slotIndex'       => $f->getSlotIndex(),
                            'status'          => $f->getStatus()->value,
                            'homeEntrantId'   => $f->getHomeEntrant() !== null ? (string) $f->getHomeEntrant()->getId() : null,
                            'awayEntrantId'   => $f->getAwayEntrant() !== null ? (string) $f->getAwayEntrant()->getId() : null,
                            'winnerEntrantId' => $f->getWinnerEntrant() !== null ? (string) $f->getWinnerEntrant()->getId() : null,
                            // Which SIDE went through, rather than which entrant row did.
                            // `winnerEntrantId` is the richer handle and stays the primary
                            // one, but it is null for a side whose entrant row no longer
                            // exists, and a bracket still has to show who won that tie —
                            // see serializeFixtureSide() below for how a side outlives its
                            // entrant.
                            'winnerSide'      => $this->winnerSideOf($f, $resultEntity),
                            'score'           => $score,
                            'matchId'         => $f->getStatus() === CompetitionFixtureStatus::COMPLETE ? (string) $f->getId() : null,
                            'home'            => $this->serializeFixtureSide($f->getHomeEntrant(), $resultEntity?->getHomeClubJson()),
                            'away'            => $this->serializeFixtureSide($f->getAwayEntrant(), $resultEntity?->getAwayClubJson()),
                            // No `result` block. Per-fixture match detail — both lineups, the
                            // commentary timeline and the frozen club copies — was embedded
                            // here for every fixture, and `app:competition:benchmark` measured
                            // it at ~74% of an 805KB response at capacity 64 (lineups 41.5%,
                            // narrative 32.6%). GET /api/matches/{id} already serves exactly
                            // that per match, and `matchId` above is the handle for it, so the
                            // bracket was carrying a second copy of a payload nobody needed
                            // 63 of at once. Scores stay here in `score`, so a bracket still
                            // renders without a single extra request.
                        ];
                    },
                    $existingFixtures,
                );
            }

            // Round 2..N placeholder scheduledAt is endsAt until Round N-1 finishes; only expose drawAt when it is genuinely scheduled.
            $isGenuineDrawAt = $roundIndex === 1
                || $round->getStatus() !== CompetitionRoundStatus::DRAW_PENDING
                || (($roundsByIndex[$roundIndex - 1] ?? null)?->getStatus() === CompetitionRoundStatus::RESULTS_PUBLISHED);
            $drawAtIso    = $isGenuineDrawAt ? $round->getScheduledAt()->format(DATE_ATOM) : $round->getScheduledAt()->format(DATE_ATOM);
            $kickoffAtIso = $round->getMatchesResolveAt()?->format(DATE_ATOM);

            $rounds[] = [
                'roundIndex'       => $round->getRoundIndex(),
                // The handle a ROUND_DRAWN / ROUND_RESOLVING_SOON push is resolved by: those
                // payloads carry `competitionId` + `roundId` and no fixture, so without this
                // the client cannot tell which round a notification is about.
                'roundId'          => (string) $round->getId(),
                'key'              => $key,
                'label'            => $round->getLabel(),
                'status'           => $round->getStatus()->value,
                'drawAt'           => $drawAtIso,
                'scheduledAt'      => $round->getScheduledAt()->format(DATE_ATOM),
                'startedAt'        => $round->getStartedAt()?->format(DATE_ATOM),
                'kickoffAt'        => $kickoffAtIso,
                'matchesResolveAt' => $kickoffAtIso,
                'fixtures'         => $fixtures,
            ];
        }

        return array_merge($this->serializeInstanceSummary($activeCompetition, null), [
            'entrants' => array_map($this->serializeEntrantPreview(...), $entrants),
            'rounds'   => $rounds,
        ]);
    }

    /**
     * The per-viewer block, composed onto a cached document at request time.
     *
     * Three single-row lookups, against reassembling up to 64 entrants and 63 fixtures.
     */
    public function viewerBlock(ActiveCompetition $activeCompetition, ?Club $viewerClub): ?array
    {
        return $this->buildViewerBlock(
            $activeCompetition,
            $viewerClub,
            $this->roundRepository->findCurrentRound($activeCompetition),
        );
    }

    /**
     * Fingerprint of every piece of state this response depends on — the freshness key for
     * the cached document, and the body of the ETag.
     */
    public function stateFingerprint(ActiveCompetition $activeCompetition): string
    {
        return $this->computeStateFingerprint($activeCompetition);
    }

    /**
     * `$stateFingerprint` is accepted so a caller that already has it — the request path,
     * which needs it for the cache lookup anyway — does not recompute it.
     */
    public function etagFor(ActiveCompetition $activeCompetition, ?Club $club, ?string $stateFingerprint = null): string
    {
        return $this->computeEtag($activeCompetition, $club, $stateFingerprint);
    }


    /**
     * `{champion, runnerUp}` for a final fixture the caller already holds — null in both keys
     * when there is no fixture, or no winner recorded on it yet.
     *
     * Runs no queries of its own. Both sides come from serializeEntrantSummary(), which reads
     * the entrant's stored club display block, so this is cheap enough to call per row of a
     * long list. That is the point: HallOfFameService builds a 50-row history page from the
     * batched finals and this method, where reusing serializeInstanceSummary() per row would
     * have run findCurrentRound, countForCompetition, findByCompetitionOrderedByIndex and
     * findFinalFixtureForCompetition — plus entry conditions and prizes — to read two keys.
     *
     * serializeInstanceSummary() delegates here, which is the part that matters for
     * correctness: `champion`/`runnerUp` cannot drift between the Hall of Fame and the cached
     * GET /api/competitions/{id} document, because there is only one copy of the logic.
     *
     * @return array{champion: ?array<string, mixed>, runnerUp: ?array<string, mixed>}
     */
    public function championPair(?CompetitionFixture $finalFixture): array
    {
        $winner = $finalFixture?->getWinnerEntrant();
        if ($winner === null) {
            return ['champion' => null, 'runnerUp' => null];
        }

        $home = $finalFixture->getHomeEntrant();
        $away = $finalFixture->getAwayEntrant();

        // Compared by id rather than by reference, matching CupResultsBoardService::isHome().
        // Identical while both sides come from one identity map, and not reliant on it — a
        // batched fetch-join feeding this from HallOfFameService is a different unit of work.
        $loser = ($home !== null && $away !== null)
            ? ($winner->getId()->equals($home->getId()) ? $away : $home)
            : null;

        return [
            'champion' => $this->serializeEntrantSummary($winner),
            'runnerUp' => $this->serializeEntrantSummary($loser),
        ];
    }

    public function serializeInstanceSummary(ActiveCompetition $instance, ?Club $viewerClub = null): array
    {
        $template        = $instance->getTemplate();
        $currentRound    = $this->roundRepository->findCurrentRound($instance);
        $capacity        = $instance->getEntrantCapacity();
        $registeredCount = $this->entrantRepository->countForCompetition($instance);
        $totalRounds     = (int) round(log($capacity, 2));
        $entryFeePence   = $template->getEntryFeePence();

        // The status check stays at the CALL SITE, not inside championPair(): a competition
        // that has not completed must cost zero fixture queries, and it is the only caller
        // that can know that without asking.
        ['champion' => $champion, 'runnerUp' => $runnerUp] = $this->championPair(
            $instance->getStatus() === ActiveCompetitionStatus::COMPLETED
                ? $this->fixtureRepository->findFinalFixtureForCompetition($instance)
                : null,
        );

        // Client-facing counter, not the cache key — kept additive so an existing client
        // comparing it numerically is unaffected by the fingerprint change.
        $version = 1 + $registeredCount + count($this->roundRepository->findByCompetitionOrderedByIndex($instance));

        return [
            'instanceId'            => (string) $instance->getId(),
            'templateId'            => (string) $template->getId(),
            'templateName'          => $template->getName(),
            'status'                => $instance->getStatus()->value,
            'registrationOpensAt'   => $instance->getRegistrationOpenedAt()->format(DATE_ATOM),
            'startsAt'              => $instance->getStartsAt()?->format(DATE_ATOM),
            'endsAt'                => $instance->getEndsAt()?->format(DATE_ATOM),
            'completedAt'           => $instance->getCompletedAt()?->format(DATE_ATOM),
            'cancelledAt'           => $instance->getCancelledAt()?->format(DATE_ATOM),
            'cancelReason'          => $instance->getCancellationReason(),
            'trophy'                => $this->normalizeTrophy($template->getTrophy()),
            // Tournament branding (2026-12-15): {primaryColour, secondaryColour, logo}. Read live off the
            // template like the trophy; the logo is always set (generated from the template id when not stored).
            'branding'              => $template->getBranding(),
            'entrantCapacity'       => $capacity,
            'registeredCount'       => $registeredCount,
            'slotsRemaining'        => max(0, $capacity - $registeredCount),
            'bracketSize'           => $capacity,
            'byeCount'              => 0,
            'totalRounds'           => $totalRounds,
            'durationOption'        => $instance->getDurationOption()->value,
            'durationHours'         => $instance->getDurationOption()->toHours(),
            'entryConditions'       => $this->serializeEntryConditions($template),
            'entryFeePence'         => $entryFeePence,
            // cardLimit = every card slot in the cup; cardsPerRound null = running since before 2026-12-25.
            'cardLimit'             => $instance->getCardSlots(),
            'cardsPerRound'         => $instance->getCardsPerRound(),
            'entryFeePerRound'      => $entryFeePence,
            'entryFeePerRoundPence' => $entryFeePence,
            'prizes'                => $this->serializePrizes($template),
            'champion'              => $champion,
            'runnerUp'              => $runnerUp,
            'nextRoundLabel'        => $currentRound?->getLabel(),
            'nextRoundAt'           => $this->nextRoundDueAt($currentRound),
            'version'               => $version,
            'viewer'                => $this->buildViewerBlock($instance, $viewerClub, $currentRound),
        ];
    }

    private function buildViewerBlock(ActiveCompetition $instance, ?Club $viewerClub, ?CompetitionRound $currentRound): ?array
    {
        if ($viewerClub === null) {
            return null;
        }

        $entrant     = $this->entrantRepository->findByCompetitionAndClub($instance, $viewerClub);
        $relation    = $entrant !== null ? $entrant->getStatus()->value : 'none';
        $eligibility = null;
        $ownerEntry  = null;

        if ($instance->getStatus() === ActiveCompetitionStatus::REGISTERING) {
            // Which of the owner's clubs holds their one place in this cup. Not an eligibility
            // reason: the client keeps REGISTER tappable and explains the rule on the tap.
            $ownerClub = $this->entrantRepository->findOwnerEntry($instance, $viewerClub->getUser(), $viewerClub)?->getClub();
            if ($ownerClub !== null) {
                $ownerEntry = ['clubId' => (string) $ownerClub->getId(), 'clubName' => $ownerClub->getName()];
            }

            $eval        = $this->eligibilityEvaluator->evaluate($instance->getTemplate(), $viewerClub);
            $eligibility = [
                'eligible' => $eval->eligible,
                'reasons'  => $eval->structuredReasons,
            ];
        }

        $nextMatchId = null;
        $snapshot    = null;

        if ($entrant !== null && $entrant->getStatus() !== CompetitionEntrantStatus::WITHDRAWN) {
            $pendingFixture = $this->fixtureRepository->findNextPendingFixtureForEntrant($entrant);
            $nextMatchId    = $pendingFixture !== null ? (string) $pendingFixture->getId() : null;

            $locksAt = null;
            if ($currentRound !== null && $currentRound->getStatus() === CompetitionRoundStatus::DRAW_PENDING) {
                $locksAt = $currentRound->getScheduledAt()->format(DATE_ATOM);
            }

            $acceptedAt = $entrant->getClientSnapshotAt() ?? $entrant->getRegisteredAt()->format(DATE_ATOM);
            $snapshot   = [
                'version'    => $entrant->getSnapshotVersion(),
                'acceptedAt' => is_string($acceptedAt) ? $acceptedAt : $entrant->getRegisteredAt()->format(DATE_ATOM),
                'locksAt'    => $locksAt,
                // The viewer's own submission state. Safe to put here specifically because
                // the `viewer` block is composed per request — the rest of this document is
                // served from competition_response_cache, where a value that changes seconds
                // after registration would be stale under a fingerprint that does not include
                // it. Deliberately not added to serializeEntrantSummary(): one club does not
                // need to watch another's write land, and that path IS cached.
                'status'     => $entrant->getSquadState()->clientValue(),
                'settled'    => $entrant->getSquadState()->isSettled(),
            ];
        }

        // The viewer's own tournament cards in this entry. Per-viewer block only, never the
        // cached shared document: no other club may see what an entry is holding.
        $cards = [];
        if ($entrant !== null && $entrant->getStatus() !== CompetitionEntrantStatus::WITHDRAWN && $this->ownerCardRepository !== null) {
            $cards = array_map(
                static fn (OwnerTournamentCard $c) => $c->toArray(),
                $this->ownerCardRepository->findBy(['entrant' => $entrant], ['enteredAt' => 'ASC', 'id' => 'ASC']),
            );
        }

        return [
            'relation'    => $relation,
            'entrantId'   => $entrant !== null && $entrant->getStatus() !== CompetitionEntrantStatus::WITHDRAWN ? (string) $entrant->getId() : null,
            'eligibility' => $eligibility,
            'ownerEntry'  => $ownerEntry,
            'nextMatchId' => $nextMatchId,
            'snapshot'    => $snapshot,
            'cards'       => $cards,
            'cardLimit'   => $instance->getCardSlots(),
            'cardsPerRound' => $instance->getCardsPerRound(),
        ];
    }

    /**
     * Fingerprints every input the cached document reads.
     *
     * This replaced an additive integer (`1 + registeredCount + roundState +
     * snapshotVersionSum`), which failed in two independent ways:
     *
     *  - **It collided.** `countForCompetition()` excludes withdrawn entrants while
     *    `sumSnapshotVersions()` includes them, so a withdrawal netted -1 and another club's
     *    resubmission netted +1. They cancelled, the cached row still matched, and a stale
     *    bracket was served — behind a 304, since the anonymous ETag was also unchanged.
     *  - **It was incomplete.** It omitted the competition's own status, cancellation and
     *    completion, and every template field the document embeds. Cancelling a REGISTERING
     *    competition changes no round and no entrant count, so the body stayed stale
     *    indefinitely; a template edit never reached a running competition at all.
     *
     * Every component below is therefore something the document actually renders. Counts are
     * kept as separate labelled components rather than summed, so no two different states can
     * produce the same string.
     */
    private function computeStateFingerprint(ActiveCompetition $instance): string
    {
        $template = $instance->getTemplate();

        $roundStates = [];
        foreach ($this->roundRepository->findByCompetitionOrderedByIndex($instance) as $r) {
            $roundStates[] = $r->getRoundIndex() . ':' . $r->getStatus()->value
                . ':' . ($r->getScheduledAt()?->getTimestamp() ?? 0)
                . ':' . ($r->getMatchesResolveAt()?->getTimestamp() ?? 0)
                . ':' . ($r->getStartedAt()?->getTimestamp() ?? 0);
        }

        // Template fields are hashed rather than versioned because CompetitionTemplate
        // carries no updatedAt: what matters is that the values the document embeds are the
        // ones it was built from.
        $templatePart = json_encode([
            'name'              => $template->getName(),
            'trophy'            => $template->getTrophy(),
            'branding'          => $template->getBranding(),
            'entrantCapacity'   => $instance->getEntrantCapacity(),
            'entryFeePence'     => $template->getEntryFeePence(),
            'victorPrize'       => $template->getVictorPrize(),
            'minClubReputation' => $template->getMinClubReputation(),
            'minClubAgeSeasons' => $template->getMinClubAgeSeasons(),
            'allowedTiers'      => $template->getAllowedTiers(),
            'rewards'           => array_map(
                static fn (RewardTemplate $reward) => [$reward->getSlug(), $reward->getName(), $reward->getDescription(), $reward->getEffects()],
                $template->getRewardTemplates()->toArray(),
            ),
        ], JSON_THROW_ON_ERROR);

        $components = [
            // Bumped whenever the SHAPE of the built document changes, not its data. Nothing
            // else here would move: a new key is not new state, so every stored row and every
            // client ETag would still validate and clients would keep the old shape
            // indefinitely (a COMPLETED competition's state never changes again).
            'schema'           => self::DOCUMENT_SCHEMA_VERSION,
            'competition'      => (string) $instance->getId(),
            'status'           => $instance->getStatus()->value,
            'startsAt'         => $instance->getStartsAt()?->getTimestamp() ?? 0,
            'endsAt'           => $instance->getEndsAt()?->getTimestamp() ?? 0,
            'completedAt'      => $instance->getCompletedAt()?->getTimestamp() ?? 0,
            'cancelledAt'      => $instance->getCancelledAt()?->getTimestamp() ?? 0,
            'cancelReason'     => $instance->getCancellationReason(),
            'activeEntrants'   => $this->entrantRepository->countForCompetition($instance),
            'snapshotVersions' => $this->entrantRepository->sumSnapshotVersions($instance),
            'entrantRows'      => $this->entrantRepository->countAllForCompetition($instance),
            // Who, not just how many — see entrantDigest().
            'entrants'         => $this->entrantRepository->entrantDigest($instance),
            'rounds'           => $roundStates,
            'template'         => $templatePart,
        ];

        return substr(hash('sha256', json_encode($components, JSON_THROW_ON_ERROR)), 0, 32);
    }

    private function computeEtag(ActiveCompetition $instance, ?Club $club, ?string $stateFingerprint = null): string
    {
        $version = $stateFingerprint ?? $this->stateFingerprint($instance);
        $clubPart        = $club !== null ? (string) $club->getId() : 'anon';
        $entrantVersion  = 0;
        if ($club !== null) {
            $entrant        = $this->entrantRepository->findByCompetitionAndClub($instance, $club);
            $entrantVersion = $entrant !== null ? $entrant->getSnapshotVersion() : 0;
        }

        // `%s`, not `%d`: $version is a 32-character hex hash, and `%d` parsed only its
        // leading decimal run — 42% of fingerprints collapsed to `0` and two different states
        // projected to the same integer about 18% of the time, so roughly one real bracket
        // change in five was served to a polling client as a 304 with the previous bracket
        // behind it. The `%d` was correct when this was an additive integer; it was not updated
        // when the fingerprint became a hash.
        return sprintf('W/"%s-%s-%s-%s-%d"', $instance->getId(), $instance->getStatus()->value, $version, $clubPart, $entrantVersion);
    }

    public function serializeEntrantSummary(?CompetitionEntrant $entrant): ?array
    {
        if ($entrant === null) {
            return null;
        }

        // Straight off the stored display block. This used to re-run the full club
        // normaliser over the entrant's whole snapshot, once per entrant AND twice more per
        // fixture, which is how a 64-club bracket came to decode every squad in it several
        // times over in a single request.
        return $this->serializeClubDisplayJson(
            $entrant->getClubDisplayJson(),
            (string) $entrant->getId(),
            $entrant->getSeed(),
        );
    }

    /**
     * One side of a fixture, from the entrant row when it is still there and from the result's
     * frozen copy of the same block when it is not.
     *
     * A side can outlive its entrant. `competition_entrant.club_id` cascades on club deletion
     * and the fixture's three entrant columns are ON DELETE SET NULL, so deleting a club —
     * which `app:clubs:purge-spoof` did on every deploy until 2026-11-02, to the spoof clubs
     * that fill competitions — used to blank that club out of every bracket it had ever
     * played in, including completed ones. Both halves of that are fixed: the entrant row now survives a club deletion (see
     * CompetitionEntrant::$club), and this fallback repairs the brackets damaged before it did.
     *
     * CompetitionResult only cascades from the FIXTURE, so its `homeClubJson`/`awayClubJson` —
     * which CompetitionResultsService::clubJsonOf() writes from this same
     * `getClubDisplayJson()` block — survive anything short of the competition itself being
     * deleted. `entrantId` and `seed` are genuinely gone in that case and are emitted null; a
     * client must therefore display a side from `home`/`away` rather than by resolving
     * `homeEntrantId` against `entrants[]`.
     *
     * @param  array<string, mixed>|null $frozenClubJson
     * @return array<string, mixed>|null
     */
    private function serializeFixtureSide(?CompetitionEntrant $entrant, ?array $frozenClubJson): ?array
    {
        if ($entrant !== null) {
            return $this->serializeEntrantSummary($entrant);
        }

        if ($frozenClubJson === null || !isset($frozenClubJson['clubId'])) {
            return null;
        }

        return $this->serializeClubDisplayJson($frozenClubJson, null, null);
    }

    /**
     * Which side won, for a client that cannot resolve `winnerEntrantId`.
     *
     * Read off the winning entrant where there is one. Where there is not — the winner's
     * entrant row predates the ON DELETE SET NULL fix above, or was deleted with its
     * competition's clubs — it is derived from the stored score instead, penalties first,
     * which is the same order the engine decided the tie in. Null for anything unplayed, and
     * for a draw with no shoot-out, which a cup tie should never be but a corrupt result row
     * could claim to be.
     */
    private function winnerSideOf(CompetitionFixture $fixture, ?CompetitionResult $result): ?string
    {
        $winner = $fixture->getWinnerEntrant();
        if ($winner !== null) {
            if ($fixture->getHomeEntrant() !== null && $winner->getId()->equals($fixture->getHomeEntrant()->getId())) {
                return 'home';
            }
            if ($fixture->getAwayEntrant() !== null && $winner->getId()->equals($fixture->getAwayEntrant()->getId())) {
                return 'away';
            }
        }

        if ($result === null) {
            return null;
        }

        if ($result->isWentToPenalties()) {
            $home = (int) $result->getPenaltyHomeScore();
            $away = (int) $result->getPenaltyAwayScore();
        } else {
            $home = $result->getHomeScore();
            $away = $result->getAwayScore();
        }

        return $home === $away ? null : ($home > $away ? 'home' : 'away');
    }

    /**
     * The client-facing club block, built from a stored `clubDisplayJson` payload.
     *
     * `$entrantId`/`$seed` are passed rather than read, because the one caller that has no
     * entrant row to read them from is exactly the case this split exists for.
     *
     * @param  array<string, mixed> $normalized
     * @return array<string, mixed>
     */
    private function serializeClubDisplayJson(array $normalized, ?string $entrantId, ?int $seed): array
    {
        $summary = [
            'entrantId'      => $entrantId,
            'clubId'         => $normalized['clubId'],
            'clubName'       => $normalized['clubName'],
            'name'           => $normalized['name'],
            'abbreviation'   => $normalized['abbreviation'],
            'country'        => $normalized['country'],
            'ovr'            => $normalized['ovr'],
            'reputation'     => $normalized['reputation'],
            'reputationTier' => $normalized['reputationTier'],
            'tier'           => $normalized['tier'],
            'seed'           => $seed,
            'homeKitConfig'  => $normalized['homeKitConfig'],
            'awayKitConfig'  => $normalized['awayKitConfig'],
            'badgeConfig'    => $normalized['badgeConfig'],
            'identity'       => $normalized['identity'],
            'stadium'        => $normalized['stadium'],
            'badgeShape'     => $normalized['badgeShape'],
            'homePrimary'    => $normalized['homePrimary'],
            'homeSecondary'  => $normalized['homeSecondary'],
            'awayPrimary'    => $normalized['awayPrimary'],
            'awaySecondary'  => $normalized['awaySecondary'],
            'formation'      => $normalized['formation'] ?? null,
        ];

        if (isset($normalized['stadiumName'])) {
            $summary['stadiumName'] = $normalized['stadiumName'];
        }
        if (isset($normalized['playingStyle'])) {
            $summary['playingStyle'] = $normalized['playingStyle'];
        }

        return $summary;
    }

    /** Pre-bracket entrant listing (used before rounds/fixtures exist) — same club display fields as serializeEntrantSummary(), plus registration metadata. */
    public function serializeEntrantPreview(CompetitionEntrant $entrant): array
    {
        return [
            ...$this->serializeEntrantSummary($entrant),
            'registeredAt' => $entrant->getRegisteredAt()->format(DATE_ATOM),
            'status'       => $entrant->getStatus()->value,
            // Whether the squad submitted with this registration has actually been stored.
            // Distinct from `status` above: `status` is the entry's standing in the
            // competition (registered / active / eliminated), this is the state of the
            // payload that came with it. See docs/api/competition-registration-status.md.
            'submissionStatus' => $entrant->getSquadState()->clientValue(),
        ];
    }

    private function buildTbdFixture(int $slotIndex): array
    {
        return [
            'fixtureId'       => null,
            'slotIndex'       => $slotIndex,
            'status'          => 'tbd',
            'homeEntrantId'   => null,
            'awayEntrantId'   => null,
            'winnerEntrantId' => null,
            'winnerSide'      => null,
            'score'           => null,
            'matchId'         => null,
            'home'            => null,
            'away'            => null,
            // No `result` key, matching a real fixture's shape — see the note there.
        ];
    }

    private function nextRoundDueAt(?CompetitionRound $currentRound): ?string
    {
        if ($currentRound === null) {
            return null;
        }

        $dueAt = $currentRound->getStatus() === CompetitionRoundStatus::DRAWN
            ? $currentRound->getMatchesResolveAt()
            : $currentRound->getScheduledAt();

        return $dueAt?->format(DATE_ATOM);
    }

    public function normalizeTrophy(?array $trophy): ?array
    {
        if ($trophy === null) {
            return null;
        }

        $styleRaw  = (string) ($trophy['style'] ?? 'classic');
        $finishRaw = (string) ($trophy['finish'] ?? 'gold');

        $style  = TrophyStyle::tryFrom($styleRaw)?->value ?? TrophyStyle::CLASSIC->value;
        $finish = TrophyFinish::tryFrom($finishRaw)?->value ?? TrophyFinish::GOLD->value;

        return [
            'style'           => $style,
            'finish'          => $finish,
            'ribbons'         => (bool) ($trophy['ribbons'] ?? false),
            'ribbonPrimary'   => is_string($trophy['ribbonPrimary'] ?? null) ? $trophy['ribbonPrimary'] : '#c8202f',
            'ribbonSecondary' => is_string($trophy['ribbonSecondary'] ?? null) ? $trophy['ribbonSecondary'] : '#f4f3ee',
        ];
    }

    private function serializePrizes(CompetitionTemplate $template): array
    {
        $victorPrize = $template->getVictorPrize();

        return [
            'victorPrize'      => $victorPrize,
            'victorPrizePence' => $victorPrize,
            'bonusRewards'     => array_map(
                static fn (RewardTemplate $reward) => [
                    'slug'        => $reward->getSlug(),
                    'name'        => $reward->getName(),
                    'description' => $reward->getDescription(),
                    'effects'     => $reward->getEffects(),
                ],
                $template->getRewardTemplates()->toArray(),
            ),
        ];
    }

    private function serializeEntryConditions(CompetitionTemplate $template): array
    {
        return [
            'minClubReputation' => $template->getMinClubReputation(),
            'minClubAgeSeasons' => $template->getMinClubAgeSeasons(),
            'allowedTiers'      => $template->getAllowedTiers(),
        ];
    }
}
