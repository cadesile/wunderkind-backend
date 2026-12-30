<?php

namespace App\Service;

use App\Dto\MatchResultDto;
use App\Dto\SyncRequest;
use App\Entity\Club;
use App\Entity\GameConfig;
use App\Entity\MatchResult;
use App\Entity\NpcClub;
use App\Entity\Player;
use App\Entity\PlayerCareerStatSnapshot;
use App\Entity\SyncRecord;
use App\Entity\TacticalAdvantage;
use App\Entity\Transfer;
use App\Entity\User;
use App\Enum\LeaderboardCategory;
use App\Enum\PlayerStatus;
use App\Enum\StaffRole;
use App\Enum\TransferType;
use App\Repository\ClubFacilityRepository;
use App\Repository\GameConfigRepository;
use App\Repository\InboxMessageRepository;
use App\Repository\UserLedgerRepository;
use App\Repository\LeaderboardEntryRepository;
use App\Repository\LeagueRepository;
use App\Repository\NpcClubRepository;
use App\Repository\PlayerCareerStatRepository;
use App\Repository\StaffCareerProfileRepository;
use App\Repository\SyncRecordRepository;
use App\Repository\TacticalAdvantageRepository;
use App\Service\Facility\ClientFacilityCatalogue;
use App\Service\Leaderboard\ActivePeriodService;
use App\Service\Leaderboard\LeaderboardPeriod;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

class SyncService
{
    /** A week advance this long (wall clock, ms) is well past the ~20 s median; see checkDebugLogThresholds(). */
    private const TICK_DURATION_WARN_MS = 60_000;

    public function __construct(
        private readonly ClubResolver                   $clubResolver,
        private readonly LeaderboardEntryRepository     $leaderboardEntryRepository,
        private readonly EntityManagerInterface         $em,
        private readonly EconomicService                $economicService,
        private readonly InboxService                   $inboxService,
        private readonly GameConfigRepository           $gameConfigRepository,
        private readonly ClientFacilityCatalogue        $clientFacilityCatalogue,
        private readonly NpcClubRepository              $npcClubRepository,
        private readonly LeagueRepository               $leagueRepository,
        private readonly TacticalAdvantageRepository    $tacticalAdvantageRepository,
        private readonly SyncRecordRepository           $syncRecordRepository,
        private readonly ClubFacilityRepository         $clubFacilityRepository,
        private readonly PlayerCareerStatRepository     $playerCareerStatRepository,
        private readonly StaffCareerProfileRepository   $staffCareerProfileRepository,
        private readonly LoggerInterface                 $logger,
        private readonly FacilityImageResolver           $facilityImageResolver,
        private readonly UserLedgerService               $userLedgerService,
        private readonly ActivePeriodService             $activePeriodService,
        private readonly \App\Service\Economy\EconomyConfigPublisher $economyConfigPublisher,
        private readonly \App\Service\Economy\LeagueSizeResolver      $leagueSizeResolver,
        private readonly \App\Service\Economy\LeaguePayoutResolver    $leaguePayoutResolver,
        private readonly \App\Service\IllicitActivity\IllicitActivitySyncProcessor $illicitActivityProcessor,
        private readonly ClubWriteLock                   $clubWriteLock,
        private readonly AdminMessageService             $adminMessageService,
        private readonly InboxMessageRepository          $inboxMessageRepository,
        private readonly UserLedgerRepository            $userLedgerRepository,
    ) {}

    /**
     * @return array{accepted: bool, weekNumber?: int, syncedAt?: string, club?: array, reason?: string, currentWeek?: int}
     */
    public function process(User $user, SyncRequest $request): array
    {
        // Attribute by the club the payload names, NOT by "the user's newest club" —
        // a user owns one club per save slot, and guessing merged their saves together.
        $club = $this->clubResolver->resolve($user, $request->clubId);
        if ($club === null) {
            throw new \RuntimeException('Club not found for user.');
        }

        // Idempotency (2026-11-28). The lock makes a concurrent resend WAIT for the first
        // copy to commit; the lookup inside it then finds that copy's SyncRecord and replays
        // it. Without the lock both copies miss the lookup and both apply. See ClubWriteLock.
        $idempotencyKey = self::idempotencyKeyFor($request);

        return $this->clubWriteLock->run(
            $club,
            fn (): array => $this->processLocked($user, $club, $request, $idempotencyKey),
        );
    }

    /**
     * The key that identifies this PAYLOAD across retries.
     *
     * The device's own key when it sent one. Otherwise (clients released before the field)
     * one derived from week + clientTimestamp: the timestamp is stamped when the payload is
     * built and the queued JSON is resent verbatim, so it is as stable across retries as a
     * minted key, while two genuinely different payloads never share it.
     */
    public static function idempotencyKeyFor(SyncRequest $request): string
    {
        $key = $request->idempotencyKey !== null ? trim($request->idempotencyKey) : '';
        if ($key !== '') {
            return substr($key, 0, 120);
        }

        return 'derived:' . hash('sha256', $request->weekNumber . '|' . $request->clientTimestamp);
    }

    /** @return array<string, mixed> */
    private function processLocked(User $user, Club $club, SyncRequest $request, string $idempotencyKey): array
    {
        $alreadyApplied = $this->syncRecordRepository->findOneBy([
            'club'           => $club,
            'idempotencyKey' => $idempotencyKey,
        ]);
        if ($alreadyApplied !== null) {
            // A resend of a payload already applied. Write NOTHING (no second SyncRecord, no
            // dividend draw, no transfer, no stat snapshot) and answer as the first copy did,
            // from the state that copy left behind.
            $this->logger->info('sync.duplicate_replayed', [
                'clubId'       => (string) $club->getId(),
                'weekNumber'   => $request->weekNumber,
                'syncRecordId' => (string) $alreadyApplied->getId(),
            ]);

            $fixtureIds = array_values(array_filter(
                array_map(static fn (MatchResultDto $r): string => $r->fixtureId, $request->matchResults),
                static fn (string $id): bool => $id !== '',
            ));

            return [
                ...$this->buildAcceptedResponse($user, $club, $request, $alreadyApplied->isRollback(), $fixtureIds),
                'replayed' => true,
            ];
        }

        $clientTimestamp = new \DateTimeImmutable($request->clientTimestamp);

        // Record every sync attempt for audit and anti-cheat review.
        $syncRecord = new SyncRecord(
            $club,
            $request->weekNumber,
            $clientTimestamp,
            [
                'earningsDelta'       => $request->earningsDelta,
                'balance'             => $request->balance,
                'totalCareerEarnings' => $request->totalCareerEarnings,
                'reputationDelta'     => $request->reputationDelta,
                'reputation'          => $request->reputation,
                'hallOfFamePoints'    => $request->hallOfFamePoints,
                'squadSize'           => $request->squadSize,
                'staffCount'          => $request->staffCount,
                'facilityLevels'      => $request->facilityLevels,
                'managerShifts'       => $request->managerShifts,
                // v2
                'squadAvgOvr'         => $request->squadAvgOvr,
                'form'                => $request->form,
                'leaguePosition'      => $request->leaguePosition,
                'seasonRecord'        => $request->seasonRecord,
                'playerStats'         => $request->playerStats,
                'staffStats'          => $request->staffStats,
                'signings'            => $request->signings,
                'transfers'           => array_map(fn($t) => [
                    'playerId'        => $t->playerId,
                    'playerName'      => $t->playerName,
                    'startingClub'    => $t->startingClub,
                    'destinationClub' => $t->destinationClub,
                    'grossFee'        => $t->grossFee,
                    'agentCommission' => $t->agentCommission,
                    'netProceeds'     => $t->netProceeds,
                    'type'            => $t->type,
                ], $request->transfers),
                'ledger'              => array_map(fn($e) => [
                    'category'    => $e->category,
                    'amount'      => $e->amount,
                    'description' => $e->description,
                    ...($e->week !== null ? ['week' => $e->week] : []),
                ], $request->ledger),
                'attendance'          => $request->attendance,
                // Archival only — no structured storage/processing yet (see SyncRequest).
                'fixtures'            => $request->fixtures,
                'relationships'       => $request->relationships,
                'promises'            => $request->promises,
                'excursions'          => $request->excursions,
                'illicitActivity'     => $request->illicitActivity,
            ],
        );
        $syncRecord->setIdempotencyKey($idempotencyKey);
        if ($request->log !== null) {
            $syncRecord->setDebugLog($request->log);
            $this->checkDebugLogThresholds($request->log);
        }
        $this->em->persist($syncRecord);

        // Cheats the device reports (2026-11-27). Record only: no balance, ledger or owner change.
        $this->illicitActivityProcessor->process($club, $request->illicitActivity, $syncRecord, $syncRecord->getServerTimestamp());

        // Centralize dividend draws reported in this payload's ledger onto the owning User —
        // see UserLedgerService. Not skipped on rollback: same precedent as Transfer/
        // PlayerCareerStatSnapshot, which also aren't retroactively undone by a rollback's
        // SyncRecord purge (SyncRecordRepository::deleteByClubFromWeek()).
        $this->userLedgerService->recordDividendDraws(
            $user,
            $club,
            $syncRecord,
            $request->ledger,
            $clientTimestamp,
            $syncRecord->getServerTimestamp(),
        );

        // Rollback detection: client sent a week behind the server's last recorded week.
        // Accept the sync but flag it, then purge any superseded future records so
        // the rollback becomes the new canonical timeline for this club.
        if ($request->weekNumber < $club->getLastSyncedWeek()) {
            $syncRecord->markRollback();
            // Flush the new record first so the DELETE doesn't also remove it.
            $this->em->flush();
            $this->syncRecordRepository->deleteByClubFromWeek($club, $request->weekNumber + 1);
            $this->logger->info('sync.rollback', [
                'clubId'       => (string) $club->getId(),
                'fromWeek'     => $club->getLastSyncedWeek(),
                'toWeek'       => $request->weekNumber,
            ]);
        }

        // ── Club state update (fat-client authoritative) ───────────────────
        // The client is the game engine. balance, totalCareerEarnings, and
        // reputation are accepted as authoritative snapshots from the device.
        // The server does NOT recalculate wages or sponsor payments — those
        // already run on-device and are reflected in the incoming balance.

        $club->setBalance($request->balance);
        $club->setTotalCareerEarnings($request->totalCareerEarnings);
        $club->setReputation(max(0, (int) round($request->reputation)));

        // hallOfFamePoints is NOT taken from the client — it is derived server-side from
        // SeasonRecord titles by HallOfFameScoreService, refreshed on conclude-season and by
        // app:leaderboards:generate. The incoming value is still recorded in the SyncRecord
        // payload above for diagnostics.

        $club->setLastSyncedWeek($request->weekNumber);
        $club->setLastSyncedAt(new \DateTimeImmutable());

        // Apply optional manager personality shifts (field may be absent in newer clients).
        if (!empty($request->managerShifts)) {
            $this->applyManagerShifts($club, $request->managerShifts);
        }

        // Record tutorial completion exactly once — never overwrite an existing timestamp.
        if ($request->tutorialCompletedAt !== null && $club->getTutorialCompletedAt() === null) {
            try {
                $club->setTutorialCompletedAt(new \DateTimeImmutable($request->tutorialCompletedAt));
            } catch (\Exception) { /* malformed timestamp — ignore */ }
        }

        // Fan/attendance snapshot — backs the 'fanatics' leaderboard.
        $club->applyAttendanceSnapshot($request->attendance);

        // Facility levels — backs the 'empire_index' leaderboard (computed by LeaderboardCalculationService, not here).
        if (!empty($request->facilityLevels)) {
            $this->processFacilityLevels($club, $request->facilityLevels);
        }

        // Player season stats — back the 'golden_boot'/'playmaker' leaderboards (computed by LeaderboardCalculationService, not here).
        if (!empty($request->playerStats)) {
            $this->processPlayerCareerStats($club, $request->playerStats, $syncRecord);
        }

        // Sync v2: currently-hired staff identity + avatar config — no stats concept, unlike playerStats above.
        if (!empty($request->staffStats)) {
            $this->processStaffCareerProfiles($club, $request->staffStats);
        }

        // ── Leaderboard upserts ───────────────────────────────────────────────
        // Only the "cheap" categories (plain Club scalar reads) are upserted on every
        // sync. empire_index/golden_boot/playmaker/hall_of_fame require cross-table aggregation
        // and are computed only by LeaderboardCalculationService (CLI command / cache-miss path).

        // career_earnings used to be here, scored from Club::$totalCareerEarnings. It is
        // now an aggregate over UserLedger dividend draws (see LeaderboardCategory::
        // isAggregate()) and is computed by app:leaderboards:generate instead, so a draw
        // reaches the board within one cron tick rather than instantly.
        $cheapCategories = [
            LeaderboardCategory::CLUB_REPUTATION,
            LeaderboardCategory::FANATICS,
        ];

        foreach ($cheapCategories as $category) {
            $score = match ($category) {
                LeaderboardCategory::CLUB_REPUTATION => $club->getReputation(),
                LeaderboardCategory::FANATICS        => $club->getTotalSeasonAttendance(),
            };

            // Which periods get rows is ActivePeriodService's call, not a hardcoded list
            // here: 'all-time' and the current ISO week stay on unconditionally (no
            // regression), and a monthly or quarterly key appears only once an admin has
            // ENABLED an award definition for this category. While a definition is
            // disabled, its key is not emitted, so no rows exist for it — which is what
            // makes a later re-enable measure growth from the re-enable rather than
            // retro-awarding the all-time leader.
            foreach ($this->activePeriodService->activePeriodsFor($category) as $period) {
                $entry = $this->leaderboardEntryRepository->findOrCreate($club, $category, $period);

                // 'all-time' is a standing and scores absolutely; every other period is a
                // GROWTH board and must go through observeCumulative(), which stamps a
                // baseline on first sighting and stores (cumulative - baseline). $score
                // here is a cumulative Club total either way — the distinction is entirely
                // in which mutator consumes it.
                if ($period === LeaderboardPeriod::ALL_TIME) {
                    $entry->setScore($score);
                } else {
                    $entry->observeCumulative($score);
                }
            }
        }

        // ── Economic lifecycle checks ─────────────────────────────────────────
        // No server-side financial year end. Investor payouts and the manager dividend are
        // computed on the device; the only one that reaches the server is the owner's
        // dividend, as a `dividend_draw` ledger entry that UserLedgerService turns into a
        // DIVIDEND_DRAW row (owner ruling 2026-11-25).
        $this->economicService->checkSponsorContracts($club, $club->getReputation());

        // ── Player attribute snapshots ────────────────────────────────────────
        if (!empty($request->players)) {
            $this->processPlayerUpdates($club, $request->players);
        }

        // ── Outgoing transfers (players leaving the AMP club) ─────────────────
        if (!empty($request->transfers)) {
            $this->processOutgoingTransfers($club, $request->transfers, $clientTimestamp);
        }

        // ── Signings (players joining the AMP club) ───────────────────────────
        if (!empty($request->signings)) {
            $this->processSignings($club, $request->signings, $clientTimestamp);
        }

        // ── Match result persistence ──────────────────────────────────────────
        $syncedFixtureIds = [];
        if (!empty($request->matchResults)) {
            $syncedFixtureIds = $this->processMatchResults($club, $request->matchResults);
        }

        $this->em->flush();

        // Auto-assign league on first sync if club has a country but no league.
        $this->maybeAutoAssignLeague($club);
        if ($club->getCurrentLeague() !== null) {
            $this->em->flush();
        }

        return $this->buildAcceptedResponse($user, $club, $request, $syncRecord->isRollback(), $syncedFixtureIds);
    }

    /**
     * The accepted-sync response. Reads only: shared by a first apply and by a replay.
     *
     * @param string[] $syncedFixtureIds
     * @return array<string, mixed>
     */
    private function buildAcceptedResponse(User $user, Club $club, SyncRequest $request, bool $isRollback, array $syncedFixtureIds): array
    {
        $syncedAt = $club->getLastSyncedAt() ?? new \DateTimeImmutable();

        // Fetch runtime config to embed in response. Read-only: if no row exists
        // getConfig() always returns the singleton row (creating with defaults if absent),
        // so the ternary fallback below is now only a safety net for truly unexpected nulls.
        $gameConfig = $this->gameConfigRepository->getConfig();

        $gameConfigData = $gameConfig !== null ? [
            'cliqueRelationshipThreshold'                => $gameConfig->getCliqueRelationshipThreshold(),
            'cliqueSquadCapPercent'                      => $gameConfig->getCliqueSquadCapPercent(),
            'cliqueMinTenureWeeks'                       => $gameConfig->getCliqueMinTenureWeeks(),
            'baseXP'                                     => $gameConfig->getBaseXP(),
            'baseInjuryProbability'                      => $gameConfig->getBaseInjuryProbability(),
            'regressionUpperThreshold'                   => $gameConfig->getRegressionUpperThreshold(),
            'regressionLowerThreshold'                   => $gameConfig->getRegressionLowerThreshold(),
            'reputationDeltaBase'                        => $gameConfig->getReputationDeltaBase(),
            'reputationDeltaFacilityMultiplier'          => $gameConfig->getReputationDeltaFacilityMultiplier(),
            'injuryMinorWeight'                          => $gameConfig->getInjuryMinorWeight(),
            'injuryModerateWeight'                       => $gameConfig->getInjuryModerateWeight(),
            'injurySeriousWeight'                        => $gameConfig->getInjurySeriousWeight(),
            'scoutMoraleThreshold'                       => $gameConfig->getScoutMoraleThreshold(),
            'scoutRevealWeeks'                           => $gameConfig->getScoutRevealWeeks(),
            'scoutAbilityErrorRange'                     => $gameConfig->getScoutAbilityErrorRange(),
            'scoutMaxAssignments'                        => $gameConfig->getScoutMaxAssignments(),
            'missionGemRollThresholds'                   => $gameConfig->getMissionGemRollThresholds(),
            'playerFeeMultiplier'                        => $gameConfig->getPlayerFeeMultiplier(),
            'defaultMoraleMin'                           => $gameConfig->getDefaultMoraleMin(),
            'defaultMoraleMax'                           => $gameConfig->getDefaultMoraleMax(),
            'incidentLowProfessionalismThreshold'        => $gameConfig->getIncidentLowProfessionalismThreshold(),
            'incidentLowProfessionalismChance'           => $gameConfig->getIncidentLowProfessionalismChance(),
            'incidentHighDeterminationThreshold'         => $gameConfig->getIncidentHighDeterminationThreshold(),
            'incidentHighDeterminationChance'            => $gameConfig->getIncidentHighDeterminationChance(),
            'incidentAltercationBaseChance'              => $gameConfig->getIncidentAltercationBaseChance(),
            'incidentAltercationSeriousBase'             => $gameConfig->getIncidentAltercationSeriousBase(),
            'incidentAltercationSeriousTemperamentScale' => $gameConfig->getIncidentAltercationSeriousTemperamentScale(),
            'guardianConvinceMoraleBoost'                => $gameConfig->getGuardianConvinceMoraleBoost(),
            'guardianConvinceGuardianLoyaltyBoost'       => $gameConfig->getGuardianConvinceGuardianLoyaltyBoost(),
            'guardianConvinceGuardianDemandIncrease'     => $gameConfig->getGuardianConvinceGuardianDemandIncrease(),
            'guardianIgnoreMoralePenalty'                => $gameConfig->getGuardianIgnoreMoralePenalty(),
            'guardianIgnoreLoyaltyTraitPenalty'          => $gameConfig->getGuardianIgnoreLoyaltyTraitPenalty(),
            'guardianIgnoreGuardianLoyaltyPenalty'       => $gameConfig->getGuardianIgnoreGuardianLoyaltyPenalty(),
            'guardianIgnoreGuardianDemandIncrease'       => $gameConfig->getGuardianIgnoreGuardianDemandIncrease(),
            'guardianIgnoreSiblingMoralePenalty'         => $gameConfig->getGuardianIgnoreSiblingMoralePenalty(),
            'guardianIgnoreSiblingLoyaltyTraitPenalty'   => $gameConfig->getGuardianIgnoreSiblingLoyaltyTraitPenalty(),
            // Same rule as GET /api/game-config and /api/club/status (global || this account's
            // override). This used to send the global switch alone, and the app applies every
            // sync's block, so each sync switched a per-account debug panel back off.
            'debugLoggingEnabled'                        => DebugLoggingResolver::resolve($gameConfig, $user),
            // Youth
            'youthScholarshipWagePence'     => $gameConfig->getYouthScholarshipWagePence(),
            // League finances
            'smallSponsorMin'               => $gameConfig->getSmallSponsorMin(),
            'smallSponsorMax'               => $gameConfig->getSmallSponsorMax(),
            'mediumSponsorMin'              => $gameConfig->getMediumSponsorMin(),
            'mediumSponsorMax'              => $gameConfig->getMediumSponsorMax(),
            'largeSponsorMin'               => $gameConfig->getLargeSponsorMin(),
            'largeSponsorMax'               => $gameConfig->getLargeSponsorMax(),
            'leaguePositionDecreasePercent' => $gameConfig->getLeaguePositionDecreasePercent(),
            // Sponsor & investor offer probabilities
            'sponsorProbabilityLocal'     => $gameConfig->getSponsorProbabilityLocal(),
            'sponsorProbabilityRegional'  => $gameConfig->getSponsorProbabilityRegional(),
            'sponsorProbabilityNational'  => $gameConfig->getSponsorProbabilityNational(),
            'sponsorProbabilityElite'     => $gameConfig->getSponsorProbabilityElite(),
            'investorProbabilityLocal'    => $gameConfig->getInvestorProbabilityLocal(),
            'investorProbabilityRegional' => $gameConfig->getInvestorProbabilityRegional(),
            'investorProbabilityNational' => $gameConfig->getInvestorProbabilityNational(),
            'investorProbabilityElite'    => $gameConfig->getInvestorProbabilityElite(),
            // Staff limits per club
            'maxCoachesPerClub'             => $gameConfig->getMaxCoachesPerClub(),
            'maxManagersPerClub'            => $gameConfig->getMaxManagersPerClub(),
            'maxDirectorsOfFootballPerClub' => $gameConfig->getMaxDirectorsOfFootballPerClub(),
            'maxFacilityManagersPerClub'    => $gameConfig->getMaxFacilityManagersPerClub(),
            'maxChairmensPerClub'           => $gameConfig->getMaxChairmensPerClub(),
            'maxScoutsPerClub'              => $gameConfig->getMaxScoutsPerClub(),
            // From starter_config, not the game_config column of nearly the same name — see
            // EconomyConfigPublisher::leaguePlayerAbilityRanges(). The source is a StarterConfig
            // read, so it is identical in both branches of this ternary and does not depend on
            // a GameConfig row existing.
            'leaguePlayerAbilityRanges'     => $this->economyConfigPublisher->leaguePlayerAbilityRanges(),
            'managerDividendPercent'        => $gameConfig->getManagerDividendPercent(),
            'transferBudgetPercent'         => $gameConfig->getTransferBudgetPercent(),
            'seasonTicketHolderPercent'     => $gameConfig->getSeasonTicketHolderPercent(),
            // ── Economy (2026-11-12) ──────────────────────────────────────────────────────
            //
            // SPREAD FROM ONE BUILDER INTO BOTH BRANCHES OF THIS TERNARY, deliberately, and
            // the fallback below spreads the SAME call with a null config. Six keys written
            // out twice is how the two branches drift, and the drift is silent in the worst
            // direction: a key missing from the fallback only shows up in the no-config case,
            // which is the case nobody exercises by hand. SyncServiceGameConfigParityTest
            // asserts the two key sets are identical and in the same order.
            //
            // `seasonTicketHolderPercent` above is NOT duplicated in that block — it is
            // already live on this surface and on /api/game-config.
            ...$this->economyConfigPublisher->clientBlock($gameConfig, $club->getCountry()),
        ] : [
            'cliqueRelationshipThreshold'                => 20,
            'cliqueSquadCapPercent'                      => 30,
            'cliqueMinTenureWeeks'                       => 3,
            'baseXP'                                     => 10,
            'baseInjuryProbability'                      => 0.05,
            'regressionUpperThreshold'                   => 14,
            'regressionLowerThreshold'                   => 7,
            'reputationDeltaBase'                        => 0.5,
            'reputationDeltaFacilityMultiplier'          => 1.2,
            'injuryMinorWeight'                          => 60,
            'injuryModerateWeight'                       => 30,
            'injurySeriousWeight'                        => 10,
            'scoutMoraleThreshold'                       => 40,
            'scoutRevealWeeks'                           => 2,
            'scoutAbilityErrorRange'                     => 30,
            'scoutMaxAssignments'                        => 5,
            'missionGemRollThresholds'                   => [0.25, 0.75, 0.85, 0.94],
            'playerFeeMultiplier'                        => 1000.0,
            'defaultMoraleMin'                           => 50,
            'defaultMoraleMax'                           => 80,
            'incidentLowProfessionalismThreshold'        => 6,
            'incidentLowProfessionalismChance'           => 0.3,
            'incidentHighDeterminationThreshold'         => 15,
            'incidentHighDeterminationChance'            => 0.25,
            'incidentAltercationBaseChance'              => 0.10,
            'incidentAltercationSeriousBase'             => 0.2,
            'incidentAltercationSeriousTemperamentScale' => 0.5,
            'guardianConvinceMoraleBoost'                => 5,
            'guardianConvinceGuardianLoyaltyBoost'       => 8,
            'guardianConvinceGuardianDemandIncrease'     => 1,
            'guardianIgnoreMoralePenalty'                => 8,
            'guardianIgnoreLoyaltyTraitPenalty'          => 3,
            'guardianIgnoreGuardianLoyaltyPenalty'       => 12,
            'guardianIgnoreGuardianDemandIncrease'       => 2,
            'guardianIgnoreSiblingMoralePenalty'         => 5,
            'guardianIgnoreSiblingLoyaltyTraitPenalty'   => 2,
            'debugLoggingEnabled'                        => $user->isDebugLoggingEnabled(),
            // Youth
            //
            // READ from the entity, never restated — and pointedly NOT 0 like the sponsor
            // bands below. This block is what a client gets when there is no GameConfig row
            // at all, and the client's guard is `?? fallback`, not falsiness, so a 0 here
            // would sail past it and scholars would be free. 0 has to stay a legitimate
            // admin choice (a club that pays its scholars nothing), which is exactly why it
            // cannot also mean "unset" — and why a wrong default here would not announce
            // itself the way a wrong probability or threshold would.
            'youthScholarshipWagePence'     => GameConfig::DEFAULT_YOUTH_SCHOLARSHIP_WAGE_PENCE,
            // League finances
            'smallSponsorMin'               => 0,
            'smallSponsorMax'               => 0,
            'mediumSponsorMin'              => 0,
            'mediumSponsorMax'              => 0,
            'largeSponsorMin'               => 0,
            'largeSponsorMax'               => 0,
            'leaguePositionDecreasePercent' => 5,
            // Sponsor & investor offer probabilities
            'sponsorProbabilityLocal'     => 0.30,
            'sponsorProbabilityRegional'  => 0.20,
            'sponsorProbabilityNational'  => 0.10,
            'sponsorProbabilityElite'     => 0.05,
            'investorProbabilityLocal'    => 0.20,
            'investorProbabilityRegional' => 0.12,
            'investorProbabilityNational' => 0.06,
            'investorProbabilityElite'    => 0.02,
            // Staff limits per club
            'maxCoachesPerClub'             => 15,
            'maxManagersPerClub'            => 1,
            'maxDirectorsOfFootballPerClub' => 1,
            'maxFacilityManagersPerClub'    => 1,
            'maxChairmensPerClub'           => 1,
            'maxScoutsPerClub'              => 3,
            // NOT `[]` any more. These bands live on StarterConfig, which exists whether or
            // not a GameConfig row does, so the no-config branch can and should serve the real
            // table — an empty list here meant a client with no GameConfig row fell through to
            // its own defaults while a client with one got eight countries' worth.
            'leaguePlayerAbilityRanges'     => $this->economyConfigPublisher->leaguePlayerAbilityRanges(),
            'managerDividendPercent'        => 5.0,
            'transferBudgetPercent'         => 20.0,
            'seasonTicketHolderPercent'     => 60,
            // The same builder, with no config — it falls back to a fresh GameConfig, so these
            // defaults are the column defaults by construction rather than literals restated
            // here. That is the `youthScholarshipWagePence` lesson a few lines up: the client
            // guards with `?? fallback`, not falsiness, so a restated 0 would sail past it.
            ...$this->economyConfigPublisher->clientBlock(null, $club->getCountry()),
        ];

        $facilityTemplates = array_map(
            fn (array $t) => [...$t, 'images' => $this->facilityImageResolver->resolve($t['slug'])],
            $this->clientFacilityCatalogue->forRequest(),
        );

        $tacticalMatrix = array_map(fn (TacticalAdvantage $ta) => [
            'style'         => $ta->getStyle()->value,
            'opponentStyle' => $ta->getOpponentStyle()->value,
            'multiplier'    => $ta->getMultiplier(),
        ], $this->tacticalAdvantageRepository->findAll());

        $gameConfigData['tacticalMatrix'] = $tacticalMatrix;
        $gameConfigData['staffRoles'] = array_column(StaffRole::cases(), 'value');

        $achievements = $this->detectAchievements($request);

        return [
            'accepted'          => true,
            'isRollback'        => $isRollback,
            'weekNumber'        => $request->weekNumber,
            'syncedAt'          => $syncedAt->format(\DateTimeInterface::ATOM),
            'facilityTemplates' => $facilityTemplates,
            'club'              => [
                'id'                   => (string) $club->getId(),
                'reputation'           => $club->getReputation(),
                'totalCareerEarnings'  => $club->getTotalCareerEarnings(),
                'hallOfFamePoints'     => $club->getHallOfFamePoints(),
                'balance'              => $club->getBalance(),
                'hasDebt'              => $club->hasDebt(),
                'formation'            => $club->getFormation()->value,
                'tutorialCompletedAt'  => $club->getTutorialCompletedAt()?->format(\DateTimeInterface::ATOM),
                'manager'              => [
                    'temperament' => $club->getManagerTemperament(),
                    'discipline'  => $club->getManagerDiscipline(),
                    'ambition'    => $club->getManagerAmbition(),
                ],
            ],
            'gameConfig'        => $gameConfigData,
            'league'            => $this->buildLeagueSnapshot($club, $gameConfig),
            'syncedFixtureIds'  => $syncedFixtureIds,
            'achievements'      => $achievements,
            ...$this->pendingSignals($user, $club),
        ];
    }

    /**
     * No polling (2026-12-02): what the device would otherwise poll for. It fetches
     * /api/messages/pending or /api/inbox only when these say there is something, and writes the
     * owner balance straight into its cache. Never fails a sync: on error the keys are left out
     * and the device falls back to its boot fetch.
     *
     * @return array<string, mixed>
     */
    private function pendingSignals(User $user, Club $club): array
    {
        try {
            return [
                'ownerBalancePence' => $this->userLedgerRepository->getCurrentBalance($user),
                'pending'           => [
                    'adminMessages'    => count($this->adminMessageService->findPendingForClub($club)),
                    'competitionInbox' => $this->inboxMessageRepository->competitionInboxSummary($club),
                ],
            ];
        } catch (\Throwable $e) {
            $this->logger->warning('sync.pending_signals_failed', ['error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * Applies incremental manager personality trait shifts sent by the client.
     * Each trait is clamped to [0, 100] by the Club setters.
     *
     * @param array<string, int> $shifts  e.g. ['temperament' => 2, 'discipline' => -1]
     */
    private function applyManagerShifts(Club $club, array $shifts): void
    {
        if (isset($shifts['temperament'])) {
            $club->setManagerTemperament($club->getManagerTemperament() + (int) $shifts['temperament']);
        }
        if (isset($shifts['discipline'])) {
            $club->setManagerDiscipline($club->getManagerDiscipline() + (int) $shifts['discipline']);
        }
        if (isset($shifts['ambition'])) {
            $club->setManagerAmbition($club->getManagerAmbition() + (int) $shifts['ambition']);
        }
    }

    /**
     * Apply player attribute snapshots from the client (fat-client authoritative).
     * Only updates players that belong to the syncing club.
     */
    private function processPlayerUpdates(Club $club, array $players): void
    {
        foreach ($players as $data) {
            if (empty($data['playerId'])) {
                continue;
            }

            $player = $this->findPlayerByClientId($data['playerId']);
            if ($player === null) {
                continue;
            }

            if (isset($data['pace']))      { $player->setPace((int) $data['pace']); }
            if (isset($data['technical'])) { $player->setTechnical((int) $data['technical']); }
            if (isset($data['vision']))    { $player->setVision((int) $data['vision']); }
            if (isset($data['power']))     { $player->setPower((int) $data['power']); }
            if (isset($data['stamina']))   { $player->setStamina((int) $data['stamina']); }
            if (isset($data['heart']))     { $player->setHeart((int) $data['heart']); }
            if (isset($data['height']))    { $player->setHeight((int) $data['height']); }
            if (isset($data['weight']))    { $player->setWeight((int) $data['weight']); }
            if (isset($data['morale']))    { $player->setMorale((int) $data['morale']); }
        }
    }

    /**
     * Upserts ClubFacility rows from the client's facility-level snapshot.
     *
     * @param array<string, int> $facilityLevels keyed by facility slug
     */
    private function processFacilityLevels(Club $club, array $facilityLevels): void
    {
        foreach ($facilityLevels as $slug => $level) {
            $facility = $this->clubFacilityRepository->findOrCreate($club, (string) $slug);
            $facility->setLevel((int) $level);
        }
    }

    /**
     * Upserts PlayerCareerStat rows from the client's season-to-date player stats, and
     * appends a PlayerCareerStatSnapshot per player so the history survives a season
     * reset — PlayerCareerStat itself is overwritten in place and only ever reflects
     * the current season, so it alone can't answer "career total across all seasons"
     * (see PlayerCareerStatSnapshotRepository).
     *
     * playerStats is a cumulative snapshot (not a per-tick delta), so PlayerCareerStat
     * overwrites rather than accumulates — replaying a sync can't double-count. The
     * snapshot row is append-only by design; a replayed sync just adds a duplicate
     * data point with the same value, which the reset-aware total handles as a
     * zero-delta step, not double-counted activity.
     *
     * `appearanceConfig` (sync v2) is optional and handled separately from the always-present
     * stat fields above: only written when the incoming entry actually carries the key (via
     * `array_key_exists`, not `??`) — an older client that omits it entirely must not wipe
     * out a config a newer client already sent for this player.
     *
     * @param array<array{playerId: string, playerName?: string, appearances: int, goals: int, assists: int, averageRating: float, appearanceConfig?: array<string, mixed>|null}> $playerStats
     */
    private function processPlayerCareerStats(Club $club, array $playerStats, SyncRecord $syncRecord): void
    {
        foreach ($playerStats as $data) {
            if (empty($data['playerId'])) {
                continue;
            }

            $playerName   = $data['playerName'] ?? $data['playerId'];
            $appearances  = (int) ($data['appearances'] ?? 0);
            $goals        = (int) ($data['goals'] ?? 0);
            $assists      = (int) ($data['assists'] ?? 0);

            $stat = $this->playerCareerStatRepository->findOrCreate($club, (string) $data['playerId'], (string) $playerName);
            $stat->applySnapshot($appearances, $goals, $assists, (string) $playerName);

            if (array_key_exists('appearanceConfig', $data)) {
                $stat->setAppearanceConfig($data['appearanceConfig']);
            }

            $this->em->persist(new PlayerCareerStatSnapshot(
                $club,
                (string) $data['playerId'],
                (string) $playerName,
                $appearances,
                $goals,
                $assists,
                $syncRecord->getServerTimestamp(),
                $syncRecord,
            ));
        }
    }

    /**
     * Upserts StaffCareerProfile rows from sync v2's staffStats — one entry per
     * currently-hired staff member, purely for identity + avatar config. No stats
     * concept here (unlike playerStats above), so staffId/staffName/staffRole are
     * overwritten unconditionally every sync; `appearanceConfig` follows the same
     * omitted-key-preserves-existing-value rule as PlayerCareerStat's (see
     * processPlayerCareerStats()).
     *
     * @param array<array{staffId: string, staffName: string, staffRole: string, appearanceConfig?: array<string, mixed>|null}> $staffStats
     */
    private function processStaffCareerProfiles(Club $club, array $staffStats): void
    {
        foreach ($staffStats as $data) {
            if (empty($data['staffId'])) {
                continue;
            }

            $staffName = (string) ($data['staffName'] ?? $data['staffId']);
            $staffRole = (string) ($data['staffRole'] ?? '');

            $profile = $this->staffCareerProfileRepository->findOrCreate($club, (string) $data['staffId'], $staffName, $staffRole);
            $profile->refreshIdentity($staffName, $staffRole);

            if (array_key_exists('appearanceConfig', $data)) {
                $profile->setAppearanceConfig($data['appearanceConfig']);
            }
        }
    }

    /**
     * Persists MatchResult entities from sync payload.
     * Uses fixtureId as idempotency key — re-sending the same fixture is a safe no-op.
     *
     * @param  MatchResultDto[] $results
     * @return string[]         IDs of fixtures successfully recorded
     */
    private function processMatchResults(Club $club, array $results): array
    {
        $syncedIds = [];

        foreach ($results as $dto) {
            // Idempotency: skip if this fixtureId has already been stored.
            if ($dto->fixtureId !== '') {
                $existing = $this->em->getRepository(MatchResult::class)
                    ->findOneBy(['fixtureId' => $dto->fixtureId]);
                if ($existing !== null) {
                    $syncedIds[] = $dto->fixtureId;
                    continue;
                }
            }

            // Derive goalsFor/Against from v2 home/away fields if provided,
            // falling back to legacy v1 fields.
            $goalsFor     = $dto->homeGoals !== 0 || $dto->awayGoals !== 0
                ? ($dto->isHome ? $dto->homeGoals : $dto->awayGoals)
                : $dto->goalsFor;
            $goalsAgainst = $dto->homeGoals !== 0 || $dto->awayGoals !== 0
                ? ($dto->isHome ? $dto->awayGoals : $dto->homeGoals)
                : $dto->goalsAgainst;

            $season = $dto->season > 0 ? $dto->season : $club->getCurrentSeason();
            $week   = $dto->round > 0  ? $dto->round  : $dto->week;

            $matchResult = new MatchResult(
                club:         $club,
                goalsFor:     $goalsFor,
                goalsAgainst: $goalsAgainst,
                week:         $week,
                season:       $season,
            );

            if ($dto->fixtureId !== '')        { $matchResult->setFixtureId($dto->fixtureId); }
            if ($dto->opponentClubName !== '')  { $matchResult->setOpponentClubName($dto->opponentClubName); }
            $matchResult->setIsHome($dto->isHome);
            if ($dto->homeGoals > 0 || $dto->awayGoals > 0) {
                $matchResult->setHomeGoals($dto->homeGoals);
                $matchResult->setAwayGoals($dto->awayGoals);
            }
            if ($dto->round > 0)               { $matchResult->setRound($dto->round); }
            if ($dto->playedAt !== '') {
                try {
                    $matchResult->setPlayedAt(new \DateTimeImmutable($dto->playedAt));
                } catch (\Exception) { /* invalid date — skip */ }
            }

            $this->em->persist($matchResult);

            if ($dto->fixtureId !== '') {
                $syncedIds[] = $dto->fixtureId;
            }
        }

        return $syncedIds;
    }

    /**
     * Server-detected milestones derived from the form array sent by the client.
     *
     * @return array<array{type: string, description: string, weekNumber: int}>
     */
    private function detectAchievements(SyncRequest $request): array
    {
        $form         = $request->form;
        $weekNumber   = $request->weekNumber;
        $achievements = [];

        if (empty($form)) {
            return [];
        }

        $last5 = array_slice($form, 0, 5);
        $last3 = array_slice($form, 0, 3);

        if (count($last5) === 5 && !in_array('L', $last5, true)) {
            $achievements[] = [
                'type'        => 'unbeaten_run_5',
                'description' => 'Unbeaten in the last 5 league games — keep the momentum going!',
                'weekNumber'  => $weekNumber,
            ];
        }

        if (count($last3) === 3 && $last3 === ['W', 'W', 'W']) {
            $achievements[] = [
                'type'        => 'winning_streak_3',
                'description' => 'Three wins on the bounce — the squad is flying!',
                'weekNumber'  => $weekNumber,
            ];
        }

        // Clean-sheet run: last 3 results and goals against all 0.
        if (count($request->matchResults) >= 3) {
            $last3Results = array_slice(array_reverse($request->matchResults), 0, 3);
            $cleanSheets  = array_filter($last3Results, function (MatchResultDto $r): bool {
                $ga = $r->homeGoals !== 0 || $r->awayGoals !== 0
                    ? ($r->isHome ? $r->awayGoals : $r->homeGoals)
                    : $r->goalsAgainst;
                return $ga === 0;
            });
            if (count($cleanSheets) === 3) {
                $achievements[] = [
                    'type'        => 'clean_sheet_run_3',
                    'description' => '3 consecutive clean sheets — the defence is impenetrable!',
                    'weekNumber'  => $weekNumber,
                ];
            }
        }

        return $achievements;
    }

    /**
     * One-time auto-assignment: if the club has no current league and has a country set,
     * assign the lowest-tier league for that country.
     * No-op on all subsequent syncs once league is assigned.
     */
    private function maybeAutoAssignLeague(Club $club): void
    {
        if ($club->getCurrentLeague() !== null) {
            return;
        }

        if ($club->getCountry() === null) {
            return;
        }

        $league = $this->leagueRepository->findLowestTierForCountry($club->getCountry());
        if ($league === null) {
            return;
        }

        $club->setCurrentLeague($league);
        $this->em->persist($club);
    }

    /**
     * Builds the league snapshot array for the sync response.
     * Returns null if the club has no current league.
     */
    private function buildLeagueSnapshot(Club $club, GameConfig $gameConfig): ?array
    {
        $league = $club->getCurrentLeague();
        if ($league === null) {
            return null;
        }

        $clubs = $this->npcClubRepository->findByLeague($league);

        $sponsorPot = 0;
        foreach ($league->getLeagueSponsors() as $ls) {
            $sponsorPot += (int) $ls->getRolledValue();
        }

        return [
            'id'                            => (string) $league->getId(),
            'tier'                          => $league->getTier(),
            'name'                          => $league->getName(),
            'country'                       => $league->getCountry(),
            'season'                        => $club->getCurrentSeason(),
            'promotionSpots'                => $league->getPromotionSpots(),
            'reputationTier'                => $league->getLeagueReputationTier()?->value,
            // RESOLVED, exactly like the payouts here. `tvDeal` is DERIVED whenever a pool is
            // authored — `LeagueTierDefaultDiff:103` already states that rule — but
            // `syncTvDeal()` runs ONLY on an admin save (`LeagueAdminController:95`/`:201`) and
            // `LeagueService:82` deliberately skips it at generation, so a generated pooled
            // league keeps a NULL column for ever. Publishing the raw column therefore sent
            // NULL, and the app's `Math.max(0, league.tvDealPence)` (`seasonFinances.ts:80`)
            // turned that into £0 of TV income. `derivedTvDealPence()` returns null when there
            // is no pool, so this is INERT for every league that authors its deal directly.
            'tvDeal'                        => $this->leagueSizeResolver->tvDealFor($league),
            'sponsorPot'                    => (int) $sponsorPot,
            // RESOLVED, `league column ?? base x ratio x country factor`. Same keys, same
            // nullable-int types, same position in the array — so the key-set-and-order parity
            // contract between this branch and the no-config branch below is untouched. Only
            // the VALUE moves, and only once an operator authors the ratios.
            'prizeMoney'                    => $this->leaguePayoutResolver->prizeFor($league, $gameConfig),
            'leaguePositionPot'             => $this->leaguePayoutResolver->positionPotFor($league, $gameConfig),
            // RESOLVED `league ?? gameConfig`. Same key, same type, and the same VALUE for
            // every league that has no override — which is all of them until an operator sets
            // one, so this is additive in effect as well as in shape.
            'leaguePositionDecreasePercent' => $league->getLeaguePositionDecreasePercent()
                ?? $gameConfig->getLeaguePositionDecreasePercent(),
            // ADDITIVE, and ADDED HERE RATHER THAN TO THE WORLD PACK. The pack's league block
            // is the cached surface gated by WorldInitializationService::WORLD_PACK_VERSION —
            // a key there forces a bump that invalidates every country. This snapshot is built
            // per sync, so it costs nothing. Same resolution the NPC-club `locationId` work
            // reached, per .context/shared/api-backwards-compatibility.md.
            'tvPoolPence'                   => $this->leagueSizeResolver->tvPoolPenceFor($league),
            'clubCount'                     => $this->leagueSizeResolver->sizeOf($league),
            // Resolved whole-value, `league ?? gameConfig`. Null when neither is authored,
            // which is the shipped state — a key an old build does not read, and a new build
            // reads as "no parachute scheme" rather than as an empty one to pay out.
            'parachute'                     => $this->leaguePayoutResolver->parachuteFor($league, $gameConfig),
            'clubs'                         => array_map(fn(NpcClub $c) => [
                'id'             => (string) $c->getId(),
                'name'           => $c->getName(),
                'reputation'     => $c->getReputation(),
                'tier'           => $c->getTier(),
                'primaryColor'   => $c->getPrimaryColor(),
                'secondaryColor' => $c->getSecondaryColor(),
                'identity'       => $c->getIdentity(),
                'stadiumName'    => $c->getStadiumName(),
                'facilities'     => $c->getFacilities(),
                'formation'      => $c->getFormation()->value,
                'personality'    => [
                    'playingStyle'       => $c->getPlayingStyle(),
                    'financialApproach'  => $c->getFinancialApproach(),
                    'managerTemperament' => $c->getManagerTemperament(),
                ],
            ], $clubs),
        ];
    }

    /**
     * Persists Transfer records for players leaving the AMP club.
     * Also mirrors a SIGNING record on the receiving NPC club if the destination name matches.
     *
     * @param \App\Dto\TransferSyncDto[] $transfers
     */
    private function processOutgoingTransfers(Club $club, array $transfers, \DateTimeImmutable $syncedAt): void
    {
        foreach ($transfers as $dto) {
            $player = null;
            if (!empty($dto->playerId)) {
                $player = $this->findPlayerByClientId($dto->playerId);
            }

            $type = TransferType::tryFrom($dto->type) ?? TransferType::SALE;

            // AMP club record (player leaving)
            $transfer = new Transfer(
                player:              $player,
                club:                $club,
                destinationClubName: $dto->destinationClub,
                type:                $type,
                occurredAt:          $syncedAt,
            );
            $transfer->setPlayerName($dto->playerName ?: ($player?->getName()));
            $transfer->setPlayerPosition($dto->playerPosition ?: null);
            $transfer->setClubLeaving(
                $dto->startingClub
                ?? ($type === TransferType::SIGNING ? 'Free Agent' : $club->getName())
            );
            $transfer->setFee($dto->grossFee);
            $transfer->setAgentCommission($dto->agentCommission);
            $transfer->setNetProceeds($dto->netProceeds);
            $transfer->setSyncedAt($syncedAt);
            $this->em->persist($transfer);

            // Update player status
            if ($player !== null) {
                $player->setStatus(
                    $type === TransferType::AGENT_ASSISTED
                        ? PlayerStatus::TRANSFERRED_VIA_AGENT
                        : PlayerStatus::TRANSFERRED
                );
            }
        }
    }

    /**
     * Persists Transfer records for players signing into the AMP club.
     * Also mirrors a departure record on the source NPC club if the fromClub name matches.
     *
     * @param array<array{playerId: string, playerName: string, position: string, age: int, overallRating: int, fee: int, fromClub: string|null}> $signings
     */
    private function processSignings(Club $club, array $signings, \DateTimeImmutable $syncedAt): void
    {
        foreach ($signings as $signing) {
            $player = null;
            if (!empty($signing['playerId'])) {
                $player = $this->findPlayerByClientId($signing['playerId']);
            }

            $fromClub = $signing['fromClub'] ?? null;
            $fee      = (int) ($signing['fee'] ?? 0);
            $name     = $signing['playerName'] ?? ($player?->getName() ?? '');
            $position = $signing['position'] ?? null;

            // AMP club record (player arriving)
            $transfer = new Transfer(
                player:              $player,
                club:                $club,
                destinationClubName: $club->getName(),
                type:                TransferType::SIGNING,
                occurredAt:          $syncedAt,
            );
            $transfer->setPlayerName($name);
            $transfer->setPlayerPosition($position);
            $transfer->setClubLeaving($fromClub ?? 'Free Agent');
            $transfer->setFee($fee);
            $transfer->setSyncedAt($syncedAt);
            $this->em->persist($transfer);
        }
    }

    /**
     * Emits warning logs when debug diagnostic values exceed alert thresholds.
     * Value -1 on any storage field means the read failed — treated as unknown, not zero.
     *
     * @param array<string, mixed> $log
     */
    private function checkDebugLogThresholds(array $log): void
    {
        $context = [
            'platform'      => $log['platform']      ?? 'unknown',
            'capturedAt'    => $log['capturedAt']     ?? null,
            'tickDurationMs'=> $log['tickDurationMs'] ?? null,
        ];

        // tickDurationMs is the app's wall clock from pressing Advance to building this
        // sync (useWeeklyTick → collectDebugLog), i.e. most of a week advance. 3000 ms
        // dated from before the weekly tick grew: today's median wait is ~20 s, so a
        // 4.2 s tick (WUNDERKIND-BACKEND-2) was a fast one, not a regression. Only a tick
        // well past the normal range is worth a warning; normal tick timing is tracked
        // per phase by the app's own "Week Advanced" analytics event.
        if (isset($log['tickDurationMs']) && $log['tickDurationMs'] > self::TICK_DURATION_WARN_MS) {
            $this->logger->warning('sync.debug: tick duration regression', array_merge($context, [
                'tickDurationMs' => $log['tickDurationMs'],
                'threshold'      => self::TICK_DURATION_WARN_MS,
            ]));
        }

        $storage = $log['storage'] ?? [];
        $sqlite  = $storage['sqlite'] ?? [];

        $totalKb = $sqlite['totalKb'] ?? -1;
        if ($totalKb !== -1 && $totalKb > 4500) {
            $this->logger->warning('sync.debug: storage approaching SQLite ceiling', array_merge($context, [
                'totalKb'   => $totalKb,
                'threshold' => 4500,
            ]));
        }

        $playerAppKeyCount = $sqlite['playerAppKeyCount'] ?? -1;
        if ($playerAppKeyCount !== -1 && $playerAppKeyCount > 500) {
            $this->logger->warning('sync.debug: playerAppKeyCount indicates pruning failure', array_merge($context, [
                'playerAppKeyCount' => $playerAppKeyCount,
                'threshold'         => 500,
            ]));
        }
    }

    /**
     * Resolves a pool Player from a client-supplied identifier, or null.
     *
     * Player::$id is a uuid column, but signings/transfers/updates carry ids the client
     * generated for players it already owns — pool rows are deleted the moment they're signed
     * (see MarketPoolService::assignToClub), so those ids are arbitrary strings, exactly as
     * PlayerCareerStat::$playerId documents. Passing one straight to find() made Doctrine's
     * UuidType throw a ConversionException, which SyncController does not catch: the whole
     * sync 500'd and every transfer, match result and career stat in the payload was lost.
     *
     * Every caller already treats a null player as "no pool row" and falls back to the
     * denormalised name/position on the Transfer, so degrading to null is safe.
     */
    private function findPlayerByClientId(mixed $id): ?Player
    {
        if (!is_string($id) || $id === '' || !Uuid::isValid($id)) {
            return null;
        }

        return $this->em->getRepository(Player::class)->find($id);
    }
}
