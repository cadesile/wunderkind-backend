# Service-Layer Responsibilities

`src/Service/` — responsibilities drawn from each file's imports/
constructor and, where present, its class docblock — not guessed from
filename alone.

- **`AccountDeletionService`** — permanently deletes a user account and
  every club they own, including cascade-uncovered data, in one
  transaction. `BLOCKING_CLUB_DEPENDENTS` is the hand-maintained list of
  club dependents whose FK is NO-ACTION at the DB level and so must be
  deleted before their club; **a new entity with a non-nullable `club` FK
  must be added here and to `DeleteAdminController::cleanClubForeignKeys()`
  (the admin's own delete path), or both deletes raise
  `ForeignKeyConstraintViolationException`** — as `UserLedger` did in
  production. `AccountDeletionServiceTest` builds one row per dependent, so
  the regression is only caught for entities actually present in that
  fixture.
  **`deleteAccountsBulk(list<User>)` is the set-based sibling** — same tables,
  same order, same `BLOCKING_CLUB_DEPENDENTS` const, but one statement per
  table per chunk (200 accounts) instead of per account, and the leaderboard
  cache invalidated once at the end rather than per account. It exists because
  the per-account path opens a transaction and invalidates every leaderboard
  category each time: clearing the 3,604 spoof accounts a test database had
  accumulated did not finish inside 115s that way, versus **17.7s** in bulk.
  Use it for any purge; `deleteAccount()` stays the path for a single GDPR
  erasure. Its one caller today is `app:clubs:purge-spoof`.
  **`releaseUnstartedCompetitionEntries()` runs on both paths, and is a deletion that is
  deliberately NARROW.** `competition_entrant.club_id` became ON DELETE SET NULL on
  2026-11-02 so an entry outlives its club and finished brackets keep naming it (see
  `03_data/output/migrations.md`). That is right for a competition with a bracket and wrong
  for one still REGISTERING: an orphan there would hold its capacity slot for ever, and
  `lockIfComplete()` waits on every entrant having a stored squad, so the competition could
  never fill or lock again. So entries in a REGISTERING competition are released and
  everything from SCHEDULED onwards is kept — the same split as the `FriendlyChallenge` line
  beside it, where an unaccepted challenge goes and a played one stays. No refund: the
  account being deleted has no balance left to pay into.
- **`Admin/DashboardStatsService`** — computes admin dashboard growth/
  leaderboard/pool stats; Postgres-dialect-specific SQL confined here.
- **`Admin/StatBuckets`** — bucketing helper backing dashboard facet
  charts.
- **`AdminMessageService`** — resolves which announcements a club should
  see and records that it has seen them. `isEligible()` is public
  specifically so `ResolveAdminMessageAudienceForPushMessageHandler` can
  reuse the exact same group-targeting rules for push's eager
  (all-clubs-at-once) resolution instead of this poll path's per-request
  lazy check — the two must never diverge.
- **`Appearance/AppearanceGeneratorService`** — deterministically
  generates a Player/Staff/Scout/Agent's 15-key sprite `appearance` config
  (id/role/age/nationality-seeded). As of the pixel-sprite rewrite there is
  **no frontend generator to stay bit-identical with** for this shape — only
  rendering code (`sprite.ts`/`PlayerSprite.tsx`) exists in `wunderkind-app`
  — so the draw order is a backend-only design, not a cross-repo invariant.
- **`Appearance/SeededRng`** — seeded LCG PRNG used by the generator above.
  No longer load-bearing as a cross-repo bit-parity contract (see above);
  kept as the generator's RNG utility.
- **`ArchetypeResolverService`** — read-only preview of archetype
  matching against `PlayerArchetype::$traitWeights`.
- **`ArchetypeShowcaseService`** — picks a best-match positive/negative
  archetype pair per player for marketing display.
- **`AudienceCriteriaEvaluator`** — evaluates admin-authored JSON
  audience-targeting criteria, failing closed (under-deliver rather than
  broadcast) on malformed input.
- **`ClubInitializationService`** — creates/initializes a `Club` for a
  `User` (name uniqueness via `ClubNameTakenException`, country/
  starter-config wiring).
- **`ClubNameNormalizer`** — normalizes club names; mirrored exactly by
  the client's `clubName.ts` — cross-repo invariant.
- **`ClubResolver`** — resolves *which* club a request is about, for
  accounts that own more than one (one club per local save/game). Live
  requests (`InboxController`, `CompetitionController`, `ClubController`,
  `FinanceController`, `LeagueController`, `MarketController`,
  `AdminMessageController`, `InitializeController`) call
  `resolveFromRequest()`, which reads the **`X-Club-Id` header** — the
  client sets it from whichever save is currently loaded. Deferred/queued
  payloads that are built on-device and may be delivered long after the
  save has switched (`SyncRequest`, `ConcludeSeasonRequest`) instead carry
  a `clubId` field in the request **body**, resolved via `resolve($user,
  $clubId)`. Either path throws `ClubMismatchException` (→ 4xx) if the id
  names a club the caller doesn't own. Omitting the id — the only
  behavior pre-dating this mechanism — falls back to
  `ClubRepository::findByUser()`, i.e. a guess at "the newest club",
  kept only so older, unpatched clients keep working. Not documented in
  `docs/api/` as of 2026-09-24; this entry is the source of truth for the
  header name/contract until a proper API doc exists.
- **`CommunityStatsService`** — computes community-wide stats (most
  transfers/wins/development/seasons/trophies) from match/transfer/season
  repositories. Every ranked row is decorated with the club's
  `country`/`homeKitConfig`/`awayKitConfig`/`badgeConfig` via one
  `ClubRepository::findByIdsKeyed()` lookup over the already-ranked ids — the
  same identity block `LeaderboardItemDto` emits, so one client-side renderer
  serves both boards.
  `getMostDevelopment()` ranks `Transfer::$developmentPoints`, **a field nothing
  writes** (`TransferSyncDto` has no such member; the only writer is
  `app:seed-community-stats-fixtures`), so it returns an all-zero column in
  production. Kept as a published endpoint; the landing page shows
  `getMostWins()` in its place.
- **`Competition/BracketLabeler`** — generates stable round labels used
  as keys into `CompetitionTemplate::roundEngineConfig` and stored on
  `CompetitionRound::label`.
- **`Competition/CompetitionScheduleCalculator`** — pure, stateless
  interval math (no DB): splits a round's time-budget
  (`totalDurationSeconds / roundCount`, via `intervalSeconds()`) into a
  pre-resolve "reveal" window and a post-results "intermission" window
  (`splitInterval()`, ratio from `CompetitionTemplate::intermissionRatio`,
  floored at 120s per half — under that, the split is skipped entirely
  and the whole budget goes to reveal), plus `firstRoundLeadTimeSeconds()`
  (round 1's own pre-draw lead time, reusing the same ratio against round
  1's own budget rather than a second config value). Shared by
  `CompetitionLockService`, `CompetitionDrawService` and
  `CompetitionResultsService` below.
- **`Competition/CompetitionLockService`** — locks a competition instance
  the instant the last slot fills: computes the full round schedule and
  persists every `CompetitionRound` row as `DRAW_PENDING` (round 1's
  `scheduledAt` = now + `CompetitionScheduleCalculator`'s lead time; later
  rounds get a non-binding placeholder, overwritten before ever queried).
  No fixtures are seeded here and no push is sent — drawing (including
  round 1's) is exclusively `CompetitionDrawService`'s job now, symmetric
  across every round.
- **`Competition/CompetitionRegistrationService`** — registers entrants,
  using `SELECT ... FOR UPDATE` on the `ActiveCompetition` row to
  serialize concurrent last-slot registrations. Also owns the static
  snapshot club/lineup normalizers (`normalizeSnapshotClub()`,
  `normalizeClubData()`, `formatLineupForClient()`,
  `formatSnapshotXiForClient()`) shared by competition
  registration/resubmit, `CompetitionResultsService`, `CompetitionResult::toClientSummary()`,
  `MatchQueryService`, `CompetitionController`, and `FriendlyChallengeService`
  so the client's `TournamentSnapshotBuilder` payload (`club.identity` with
  resolved `home`/`away` kit configs + 7 badge keys, `club.kitHomeConfig` /
  `kitAwayConfig` / `badgeConfig`, `club.stadium`, `club.stadiumName`, and
  `players[].appearance`) is preserved and returned consistently across all
  entrant, match summary/detail, friendly challenge, and result payloads
  (preferring `identity.badgeShape` / `badgeConfig.badgeShape` over the
  client's hardcoded root `club.badgeShape = "shield"` legacy placeholder,
  explicitly validating `playingStyle` against `PlayingStyle` enum, and
  omitting `stadiumName` and `playingStyle` rather than emitting `null`
  when unset per `wunderkind-app/docs/api/match-detail-club-fields.md`).
  **`formatSnapshotXiForClient()` backs the pre-match lineup**: an unplayed
  cup fixture or accepted friendly returns both clubs' registered snapshot
  XIs as `homeLineup`/`awayLineup` instead of two empty arrays, projected
  onto the exact key set a played lineup carries (`name`, `position`,
  `appearance`, `goals`, `assists`, `yellowCards`, `redCards`, `rating`) with
  counters at `0` and `rating` **null** — a played rating runs 1.0-10.0, so
  `0` would render as the worst performance ever rather than "not played".
  A projection rather than a pass-through because `formatLineupForClient()`
  only backfills `appearance` and strips `id`, so raw snapshot players would
  leak the snapshot's wider shape (`currentAbility`, `dateOfBirth`, …) and
  carry none of the per-match keys. Submitted order is preserved, unlike a
  played lineup, which the engine sorts by ability. **Both clubs' XIs are
  visible pre-match by explicit product decision** — note this is live
  information, not merely stale, and **the draw does not freeze it**: a round
  resolves against whatever snapshot the entrant holds at resolve time
  (`DeterministicEngine::playersOf()` reads the side built from the entrant's live
  `competition_entrant_squad` row), and
  `resubmit` stays open while any round is `DRAW_PENDING`. Since every round
  but the last has a later `DRAW_PENDING` round behind it, resubmit remains
  open through that round's draw and up to its resolution — a club can change
  the XI that plays an already-drawn fixture after seeing its opponent's. Only
  the final locks at its own draw, nothing being `DRAW_PENDING` behind it. So
  there is no "drawn and locked" state to gate on for a non-final round; the
  alternatives are a real squad-lock concept or a viewer-scoped payload (own XI
  only until the result exists). Closes
  `wunderkind-app/docs/api/match-detail-club-fields.md` §4a; its §4 is the product
  question this answers.
- **`Competition/CompetitionDrawService`** — owns the draw phase
  (`DRAW_PENDING` → `DRAWN`) behind `app:competition:draw-rounds` (every 1
  min via cron — see `02_architecture/output/structure.md`). Atomically
  claims + draws every due round (round 1: pairs entrants by seed; round
  N>1: pairs the previous round's winners), sets `startedAt` +
  `matchesResolveAt` (via `CompetitionScheduleCalculator`), flips
  `ActiveCompetition` `SCHEDULED`→`RUNNING` on round 1, and sends a
  `PushNotificationService` `ROUND_DRAWN` push to every entrant placed
  into the round. `forceDrawRound()` is an admin-only bypass of a round's
  `scheduledAt` wait (mirrors `CompetitionResultsService::
  forceResolveFixture()` below).
- **`CompetitionRegistrationService` also owns the split**, as of the snapshot
  restructure (see `03_data/output/schema.md`'s "The split rows"):
  `clubDisplayBlock()` picks the bounded display key set,
  `clubEngineBlock()` lifts out the three keys only the match engine reads
  (`CLUB_ENGINE_KEYS`), `splitSnapshot()` is the one place deciding what lands
  where, and `snapshotEnvelopeFrom()` reassembles the old envelope for the two
  callers that genuinely want it (spoof cloning, the admin viewer).
  **`splitSnapshot()` is public and serves both domains** — `FriendlyChallengeService`
  calls it from `postChallenge()`/`acceptChallenge()` and reads `ovr` back out of the
  result, because `FriendlyChallenge` stores that as a matchmaking column of its own.
  It had its own copy until 2026-10-28, and the copies had drifted: the friendly one
  recomputed OVR from the XI unconditionally, so a device-supplied `club.ovr` was
  honoured on a competition registration and discarded on a friendly post of the
  identical envelope. The shared rule is: a numeric `club.ovr` wins, else derive from
  the XI.
  `normalizeClubData()` itself is untouched — the pickers front it — which is
  why `FriendlyChallengeService` keeps using it exactly as before.
  `repointClubData()` moves **both** `id` and `clubId` when a snapshot is
  re-pointed at a different club: the normaliser resolves identity as
  `clubId ?? id ?? fallback`, so setting only one leaves the stale other
  winning and a spoof clone keeps pointing at the club it was copied from.
- **`Competition/CompetitionResponseBuilder`** — builds the body of
  `GET /api/competitions/{id}`. Lifted out of `CompetitionController` because
  the cron passes that change a bracket need to prebuild the document and
  cannot reach a controller action, and because `ClubHubController` was
  injecting `CompetitionController` purely to reuse
  `serializeInstanceSummary()`. `sharedDocument()` returns the
  viewer-independent part (carrying `viewer => null`, so the request path
  *overwrites* rather than appends and key order does not depend on a cache
  hit); `viewerBlock()` composes the one key that varies per caller;
  `stateFingerprint()` is the freshness key and the ETag body.
  **`DOCUMENT_SCHEMA_VERSION` is a component of that fingerprint, and must be bumped in the
  same commit as any change to the document's shape.** Adding a key is not a state change,
  so nothing else in the fingerprint moves: every stored `competition_response_cache` row and
  every client ETag would keep validating, and a COMPLETED competition's state never changes
  again, so its clients would be served the old shape indefinitely. (Currently `3` —
  `rounds[].fixtures[].winnerSide` added and the `home`/`away` fallback below; `2` was
  `rounds[].roundId`, `null` on a `future` placeholder, see
  `docs/api/competition-round-id.md`.)
  **`serializeFixtureSide()` is why a finished bracket still names both clubs.** A fixture's
  side comes from the entrant row when it is there and from `competition_result`'s frozen
  `homeClubJson`/`awayClubJson` when it is not — the same block, since
  `CompetitionResultsService::clubJsonOf()` writes it straight from
  `getClubDisplayJson()`. It exists because deleting a club used to blank it out of every
  bracket it had played in (see `03_data/output/migrations.md`'s 2026-11-02 entry for the
  full mechanism and the deploy-time purge that triggered it); the entrant row now survives a
  club deletion, and this repairs the brackets damaged before it did. Such a side carries
  `entrantId: null` and `seed: null` — genuinely gone — so **a client must display a side
  from `home`/`away`, never by resolving `homeEntrantId` against `entrants[]`**.
  `winnerSide` exists for the same reason: `winnerEntrantId` is unrecoverable on a repaired
  fixture, so `winnerSideOf()` derives the winner from the stored score, penalties first.
  Pinned by `tests/Service/Competition/BracketSurvivesClubDeletionTest.php`.
  The ETag formats the fingerprint with `%s`: it was
  `%d`, which parsed only the hex hash's leading decimal run, so 42% of fingerprints
  collapsed to `0` and about one real state change in five did not move the ETag at all —
  a polling client got a 304 with the previous bracket behind it.
- **`Competition/CompetitionResponseCacheService`** — `getOrBuild()` /
  `rebuild()` / `invalidate()` over `competition_response_cache`, with a
  Postgres advisory lock so a cold competition under load builds once. Shaped
  after `WorldPackCacheService`, and database-backed for the same reason: see
  that entity in `03_data/output/entities.md`. Prewarmed by
  `WarmCompetitionResponseMessage`, dispatched by the draw and resolve message handlers
  once their work has committed — **never inline in a cron tick**. That distinction is
  load-bearing: a tick holds the round's entrants in its identity map and Doctrine will
  not re-hydrate them, so building the document there while fingerprinting fresh SQL
  stored a stale bracket under a fresh key. The worker clears the EntityManager between
  messages, which is what makes the warm handler read clean. Warm failures are swallowed:
  the cache self-validates, so a miss means the next reader rebuilds.
  **Builds are logged; hits are not.** `buildAndStore()` is the single place a document is
  written and emits `competition.cache.build` at info with `elapsedMs` and `bytes` — the
  expensive, rare event. Payload size in prod is the one signal that would catch per-fixture
  match detail being re-embedded in a release. Hit *rate* is deliberately not counted here: it
  is a ratio over requests, so it is `1 - (builds / GET /api/competitions/{id} requests)` with
  requests from the access log, rather than a log line on the hottest read path in the domain.
- **`Competition/CompetitionHealthService`** — one read-only snapshot of whether round
  processing is keeping up: `competition` queue depth and consumer lag from the oldest
  undrained message, round claims held vs past the 300s lease, rounds due and unclaimed past a
  180s grace (three cron ticks), and response-cache coverage. All DBAL, read-only, no locks —
  safe to run against production while rounds resolve, and it can never be the reason one
  fails. Exposed as `app:competition:health` (`--json`, `--strict`) and scheduled every 5
  minutes by `docker/competition-health.sh`.
  It reports **state**, never counters, so there is no metrics store to drift. Two details
  worth keeping: an absent `messenger_messages` is reported rather than read as an empty queue
  (the Doctrine transport creates it lazily, so on a fresh database it does not exist — and a
  health check must not be the thing that fails); and a *claimed* round is never counted
  overdue however late, since it is being worked on and double-reporting it would send an
  operator chasing a backlog that is one round in progress.
- **`Competition/MatchEngineSideFactory`** — builds `MatchEngineSide` inputs
  from whatever a domain stores. It lives in `Service/Competition`, not beside
  the value object, precisely so the engines import no entities.
- **Round processing is queued.** `CompetitionDrawService::dispatchDueDraws()` and
  `CompetitionResultsService::dispatchDueResults()` are what the cron calls: one
  `DrawCompetitionRoundMessage`/`ResolveCompetitionRoundMessage` per due round onto the
  **`competition`** transport (its own, because a round is latency-sensitive against
  wall-clock time and must not queue behind a pool top-up or a world-pack regenerate),
  drained by `docker/competition-consume.sh`. The handlers take the claim themselves, so a
  duplicate dispatch is a no-op and the dispatcher needs no dedup guard — a deliberate
  divergence from `StarterPoolAuditService`, whose queue depth genuinely stacks.
  `drawRoundIfClaimable()`/`publishResultsIfClaimable()` are the shared per-round
  implementation; `drawDueRounds()`/`publishDueResults()` remain as synchronous drivers over
  them for tests and as a fallback.
- **Round claims are leases** (both `CompetitionDrawService` and
  `CompetitionResultsService`). `drawLockedAt`/`resolveLockedAt` are reclaimable after
  `CompetitionRound::CLAIM_LEASE_SECONDS` and released on success in the same flush as the
  terminal status, so `*_locked_at IS NOT NULL AND status = <pre-work status>` means "in
  progress, or a tick died mid-round". They were one-way flags, which made any mid-round
  exception strand the round permanently. Relatedly, `claimDraw()` no longer sets
  `status = DRAWN` — that used to commit before `drawRound()` created any fixture, and a
  failed flush then orphaned the round from both due-round queries at once.
- **`Competition/CompetitionResultsService`** — owns the resolve +
  finalization phase (`DRAWN` → `RESULTS_PUBLISHED`) behind
  `app:competition:resolve-rounds` (every 1 min). Atomically claims (via
  `resolveLockedAt`, which deliberately does **not** flip `status` away
  from `DRAWN` — a round can sit "claimed, partially resolved" across
  multiple `forceResolveFixture()` admin calls) + resolves every due
  round's fixtures, sending a personalized `MATCH_RESULT` push per side
  (winner "Victory!" / loser "Eliminated", same `data` payload either
  way) for every fixture; for a non-final round, writes the **next**
  round's `scheduledAt` (`completedAt + intermissionSeconds`) without
  drawing it — that's a later `CompetitionDrawService` tick. **The final
  is the exception: its `scheduledAt` is the publishing instant, not
  `+ intermissionSeconds`**, so the next draw tick (≤60s) picks it up.
  Once the semi-final resolves there are exactly two entrants and one
  possible fixture, so that draw can reveal nothing and an intermission
  before it is dead time for the two finalists. It is still the draw
  service that draws it — `scheduleNextRoundDraw()` only moves the clock,
  so the draw stays behind its own atomic claim-lock, there is no
  results↔draw service cycle, and the final keeps the normal fixture
  seeding/inbox/push path (its existing "FINAL draw: X vs Y" message to
  both finalists is unchanged). For the
  final round, crowns the winner(s), applies the prize via
  `RewardApplierService`, completes the `ActiveCompetition`, and sends a
  `COMPETITION_COMPLETED` push to the champion(s) (`result: "WON"`) and
  the final's loser(s) (`result: "RUNNER_UP"`) — see `finalizeRound()`.
  `forceResolveFixture()` is an admin-only bypass of a fixture's round's
  `matchesResolveAt` wait, sharing the same claim/resolve/finalize
  machinery as the scheduled path. (Replaces the old fused
  `CompetitionRoundProcessorService`, which drew a round's next fixtures
  and resolved its own results in the same pass — see
  `03_data/output/migrations.md`'s most recent entry.)
- **`Competition/CompetitionRoundReminderService`** — sends a
  `ROUND_RESOLVING_SOON` push to a `DRAWN` round's actual participants 15
  minutes before its `matchesResolveAt` (a `DRAW_PENDING` round has no
  fixtures yet to remind anyone about), via the
  `app:competition:send-round-reminders` command (every 5 min). Same
  atomic-UPDATE claim-lock idiom as `CompetitionDrawService::claimDraw()`/
  `CompetitionResultsService::claimResults()` (a `reminderSentAt` column
  on `CompetitionRound`), kept as a fully separate service so a reminder
  bug can't threaten bracket-processing correctness.
- **`Competition/CompetitionAutoFillService`** — dev/testing convenience:
  once an instance has at least one entrant and its template opted in
  (`CompetitionTemplate::$autoFillSpoofEntrants`), fills every remaining
  slot with spoof entrants a configurable delay (5/10/20/30/60 min,
  `$autoFillDelayMinutes`) after that first entrant's `registeredAt`, via
  the `app:competition:auto-fill-spoof-entrants` command (every 1 min —
  the finest delay is 5 min). Delegates the actual fill to
  `CompetitionSpoofEntrantService::spoofAllEntrants()`, so a filled
  instance auto-locks exactly like a genuinely full house (round 1 then
  draws on `CompetitionDrawService`'s own schedule, same as any other
  round — no longer synchronous with locking).
  No separate "already filled" flag — an instance that reaches capacity
  stops being `REGISTERING` and so naturally drops out of eligibility.
- **`Competition/CompetitionSpoofEntrantService`** — admin-only override
  that calls `CompetitionRegistrationService::register()` directly,
  bypassing HTTP/JWT/eligibility checks. `spoofAllEntrants()` is also the
  engine behind `CompetitionAutoFillService` above.
- **`Competition/EligibilityEvaluator`** — evaluates every competition
  eligibility rule with no short-circuit, so all blocking reasons are
  reported at once. Also drives `NEW_COMPETITION_OPEN`'s audience filter
  (`ResolveNewCompetitionAudienceForPushMessageHandler`) — only clubs that
  would actually be allowed to register for a newly-opened instance are
  notified.
- **`Competition/EligibilityResult`** — value object carrying every
  blocking reason for register/available endpoints.
- **`Competition/RewardApplierService`** — applies competition rewards to
  entrants/clubs.
- **`Competition/SnapshotValidator`** — validates match-result snapshot
  payload shapes.
- **`ConfigImportExportService`** — imports/exports admin game-config
  JSON (contract enforced by `ConfigImportExportCoverageTest`).
- **`EconomicService`** — club/investor/sponsor economic logic (tiers,
  statuses), using `GameConfigRepository`, `InvestorRepository`,
  `SponsorRepository`.
- **`EmailVerificationService`** — issues/validates email verification
  codes; sends verification/reset emails via `MailerInterface`.
- **`FacilityImageResolver`** — resolves facility image assets for
  `GameConfigController`.
- **`FixtureGenerationService`** — generates competition/league
  fixtures.
- **`HallOfFameScoreService`** — computes hall-of-fame scores; a
  previously-fixed bug here involved an unsent high-water-mark value
  pinning leaderboard reads at 0 — worth checking if hall-of-fame numbers
  ever look stuck again.
- **`InboxService`** — builds/manages a club's inbox messages
  (investor/sponsor status-driven).
- **`LeaderboardCalculationService`** — computes and caches (via
  `TagAwareCacheInterface`, `app.leaderboard_cache` pool) leaderboard
  entries from career stats/transfers.
  **A CLOSED period is read-only**: `getLeaderboard()`'s cold callback checks
  `LeaderboardPeriodArchiveRepository::findClosed()` first and projects the frozen archive
  entries, and `recalculate()` returns 0 early. Not an optimisation — the close job prunes
  a closed period's live rows while this method's cold path *writes*
  (`computeAggregateScores()` will upsert rows for any period string), so without the guard
  one public GET would resurrect a whole pruned board as junk rows. A `pending` archive
  deliberately does **not** make a period read-only: the close is in flight or failed
  part-way, the live rows are unpruned, and the live board is still the truthful answer.
- **`App\Service\Leaderboard\LeaderboardPeriod`** — the one place a period key is
  produced, parsed, labelled or walked. All-static and dependency-free (the
  `TrophyConfigFactory`/`CountryContentRegistry` precedent), because entities, commands and
  services all need it and an entity cannot be injected. Weekly `2026-W44`, monthly
  `2026-M10`, quarterly `2026-Q4`; the weekly key is **byte-identical** to the ISO-week key
  the game has always written, pinned by `LeaderboardPeriodTest` against the raw
  `format('o-\WW')` it replaced at four call sites. Zero-padding is load-bearing — the close
  job's monotonic anchor compares keys as strings. `cadenceOf()` round-trips through
  `boundsOf()` rather than only pattern-matching, which is what rejects a well-formed key
  naming a period that does not exist (`2025-W53` in a 52-week ISO year; `setISODate()`
  would silently roll it into 2026-W01).
  Deliberately **not** `App\Enum\StatsPeriod`/`PeriodResolver` — that is a *rolling-window*
  vocabulary for `/api/stats/*` where `month` means "-30 days".
- **`App\Service\Leaderboard\ActivePeriodService`** — which periods get
  `leaderboard_entry` rows written right now: `'all-time'` and the current ISO week always,
  plus the current key of every **enabled** `LeaderboardAwardDefinition`. Asked by
  `SyncService` and `app:leaderboards:generate` instead of each hardcoding a list. The
  gating is not thrift: while a definition is disabled its key is not emitted, so no rows
  exist for it, so a later re-enable measures growth from the re-enable and **cannot
  retro-award the all-time leader**. Memoised per instance.
- **`App\Service\Leaderboard\LeaderboardPeriodCloseService`** — closes an ended period:
  claim, final score and rank, freeze the board, award each place, one flush, then prune.
  Driven by `app:leaderboards:close-periods` (cron, every 10 min at :04) and by the admin's
  **Close now** panel. Runs **inline, with no Messenger transport** — per definition the work
  is one indexed read, ≤100 inserts and ≤N messages, and the due count is bounded by the
  enabled definitions, nothing like the 32-fixture round that justified the `competition`
  transport. Three things are load-bearing and easy to undo by accident:
  the claim is **raw DBAL** `ON CONFLICT DO NOTHING`, auto-committed on its own outside any
  wrapping transaction (a unique violation out of `flush()` closes the shared EntityManager
  and would strand every remaining definition in the tick; and the claim must survive a
  later failure rather than silently re-opening the period); the archive's terminal status
  and the definition's anchor are set **on the entity, in the same flush as the work they
  describe**, per "never commit a status ahead of the work"; and the prune runs **only after
  that flush has committed** (the `*_squad` precedent — the other way round, a failed flush
  clears the board with nothing archived). Due-ness is two parts, both required: catch-up
  from the anchor **oldest first, one period per pass** so a cron outage settles missed
  periods in order, *and* the chosen period must actually have ended, so clock skew or a
  stray `--force` cannot close an open one.
- **`App\Service\Leaderboard\LeaderboardAwardDeliveryService`** — turns a frozen archive
  row into a claimable prize. **No new claim mechanism, no new apply path, no new client
  endpoint**: an award becomes an ordinary `InboxMessage` whose top-level
  `offerData.effects` the existing accept path applies, so `GET /api/inbox` and
  `POST /api/inbox/{id}/accept` are untouched. `senderType` is **`COMPETITION`, and must
  stay so** — `InboxService::acceptMessage()` routes only `COMPETITION`/`FRIENDLY` to the
  applier, so a `SYSTEM` message carrying effects renders `requiresAccept: true` and then
  applies nothing, silently. (And no new `MessageSenderType` case: the cost is contract, not
  schema. The discriminator is `offerData.type = 'LEADERBOARD_AWARD'`.) Never mutates
  `Club` — `SyncService` does an absolute `setBalance()` from the client, so a server-side
  credit on the cron's schedule would just be overwritten. **Writes no `UserLedger` row**:
  that ledger's before/after chain is a club→owner dividend record, and inserting a club
  prize would corrupt `getCurrentBalance()` and the Rich List. Pushes go out after the
  commit, `type = 'LEADERBOARD_AWARD'` (uppercase, matching `ROUND_DRAWN`/`MATCH_RESULT`).
- **`App\Service\Leaderboard\PeriodAwardsBoardService`** — the landing page's
  `#period-awards` rows, ready to render. **No snapshot entity and no cache**, deliberately:
  `ClubSpotlight` is a snapshot row because its source is an aggregate over sync payloads,
  and `OwnerSpotlightService` is live-behind-a-short-cache because a snapshot would mean a
  migration and a cron entry to forget — but here the **archive already IS** the
  cron-written denormalised row, carrying frozen club name, kit, badge and country, and it
  never changes once written. Two indexed reads, with the entry fetch **batched**
  (`findTopEntriesForArchives()`) for the same reason `findByEntrants()`/`findBothSides()`
  exist: don't trade a snapshot for an N+1 of the same size.
- **`App\Service\Competition\HallOfFameService`** — sole owner of the two "who won"
  keys on `GET /api/competitions/champions` AND `GET /api/club/hub`, which each used to
  build their own. `currentHolders()` is one row per **active template** (its current
  holder, via `findLatestCompletedForTemplate()`); `history()` is one row per **completed
  instance**, newest first, offset-paginated (`findCompletedHistory()`, `DEFAULT_HISTORY_LIMIT`
  = 20, `MAX_HISTORY_LIMIT` = 50 clamped **in the service** because the route is public);
  `hubHistory()` is the first `HUB_HISTORY_LIMIT` = 5 of that, matching what the landing
  page's board shows. Both public readers end in one private `row()` — the anti-drift
  guarantee, and it closed drift that had already happened: the two controllers' copies read
  the trophy through different paths (`normalizeTrophy()` vs a `serializeInstanceSummary()`
  result). **Why `history()` exists at all:** `champions[]` was being read as the historical
  winners list and cannot be one — its length is the number of active templates, so one
  template with five finals settled returns one row permanently, which is exactly what the
  app was reporting. `history()` asks the landing board's question instead (recent finals,
  whatever template) and, unlike `findFiltered()`, ignores `template.isActive` so a retired
  cup keeps its champions. Query budget: `history()` is **2 queries regardless of page
  size** — the page, then `CompetitionFixtureRepository::findFinalFixturesForCompetitions()`
  for every final at once — feeding `CompetitionResponseBuilder::championPair()`, which runs
  none. Reusing `serializeInstanceSummary()` per row would have been roughly six queries per
  row for the two keys a row keeps. Contract: `docs/api/competition-champions-history.md`.
- **`App\Service\Competition\CupResultsBoardService`** — the landing page's
  `#cup-results` board: the latest completed knockout cup in full (frozen winner and
  runner-up, road to the final, player of the final) plus up to `EARLIER_LIMIT` = 4
  earlier finals. Club identity is read **only** from `CompetitionResult::$homeClubJson`
  / `$awayClubJson`, copied at the final whistle — never off the live `Club` — so a
  purged or rebranded club still renders as it was on the day, the same rule
  `PeriodAwardsBoardService` follows. No cache and no snapshot row, for that service's
  reasons. Returns `null` until a cup has a resolved final, which hides both the section
  and its nav link. Each finalist carries `scorers` (from the final's
  `CompetitionResult` report; `[]` when there is none), and the winner's stadium config
  is overridden with the final's score so its scoreboard shows the real result. Reads through
  `ActiveCompetitionRepository::findRecentlyCompletedWithKnownCompletion()` rather than
  `findRecentlyCompleted()`: Postgres orders `completed_at DESC` **NULLS FIRST**, and
  `status`/`completedAt` are independent fields on the admin form, so the looser query
  would present an undated instance as the latest cup final.
  `resolveOwner()`/`resolveManager()` are **stubs returning `null`** — owner and manager
  are not in the frozen display block, so both figures render empty; filling them means
  either wiring the Owner Identity source `OwnerSpotlightService` uses plus the manager
  `Staff` row, or adding those keys to
  `CompetitionRegistrationService::clubDisplayBlock()` so they freeze like everything else.
- **`LeagueImportExportService`** — imports/exports league/NPC-club
  config (formations, reputation tiers, the league `trophy` sprite config,
  city sizes, kit+badge `identity`). On import, a row carrying the retired
  `trophyImage`/`trophyColour` pair instead of `trophy` is converted through
  `TrophyConfigFactory::fromLegacy()`, so a world backup committed before the
  trophy component changed still restores its trophies.

  ⚠️ **THE PAYOUT KEYS ARE SPLIT, AND THE EXPORT'S `prizeMoney` IS NOT THE COLUMN (2026-11-19).**
  `export()` emits `prizeMoney` and `leaguePositionPot` **resolved** through
  `LeaguePayoutResolver` (one `GameConfig` for the whole export), the same chain
  `SyncService::buildLeagueSnapshot()` and `/api/initialize/leagues` use. It has to be those key
  names because they are what the app's economy gate reads
  (`scripts/economy/variantGate.ts`, `dispersionGate.ts`: `league?.prizeMoney ?? 0`) — since
  `Version20261118120000` NULLed the columns to inherit from the ppm ladder, the raw-column export
  read **£0** and every gate run needed a hand-patch.

  ⚠️ **AND ALL THREE RESOLVED KEYS ARE COUNTRY-SCALED SINCE `c11c7f2d` (2026-11-20)**, including
  the case where the league holds a non-null prize/pot override — an explicit figure is now a
  baseline-country figure. The **raw** columns (`prizeMoneyOverride`, `leaguePositionPotOverride`,
  `tvDealOverride`, `tvPoolPence`, `parachute`) are still exported unscaled, which is what keeps
  the round-trip exact; `import()` reads only those. See the `LeaguePayoutResolver` and
  `LeagueSizeResolver` entries below.

  ⚠️ **AND SO IS `tvDeal`, AS OF THE SAME DAY — THREE KEYS, NOT TWO (2026-11-19).** `export()`
  emits `tvDeal` through `LeagueSizeResolver` — `derivedTvDealPence($l) ?? $l->getTvDeal()` when
  this was written, `tvDealFor($l)` since `c11c7f2d` — with the raw
  column under **`tvDealOverride`**. The cause is NOT the payouts' cause and is worth stating
  separately: a NULL `prizeMoney` *means* inherit, whereas a NULL `tvDeal` means **nobody ever
  wrote it**. `syncTvDeal()` is called only from `LeagueAdminController:95`/`:201` — an admin
  save — and `LeagueService:82` deliberately skips it at generation because no NPC club exists
  yet to derive a size from. Nothing calls it afterwards, so a generated pooled league keeps a
  NULL column for ever. That is the live state of **Scottish tiers 5–8**, the only pooled
  leagues in the world.

  **This was a live gameplay defect, not merely a gate one.** The same raw column was published
  by `/api/initialize/leagues`, `SyncService::buildLeagueSnapshot()` **and**
  `LeagueService`'s own league snapshot — four surfaces in total — and the app reads
  `Math.max(0, league.tvDealPence)` (`seasonFinances.ts:80`), so those four tiers earned
  **£0 of TV for a whole season**. All four now resolve. `derivedTvDealPence()` returns null
  without a pool, so all 8 EN tiers and the other 184 leagues publish exactly what they did
  before. Pinned by
  `LeagueImportExportRoundTripTest::testAPooledLeagueExportsTheDerivedShareNotItsNullColumn()`,
  `...testARoundTripLeavesAPooledLeaguesTvDealColumnNull()`,
  `...testAnUnpooledLeagueExportsItsAuthoredDealUnchanged()` and
  `SyncServiceLeagueTest::testAPooledLeagueWithNoAuthoredDealPublishesTheDerivedShare()`.

  ⚠️ **`app:economy:wage-table` CANNOT SEE THIS FIX, and that is a finding in itself.** The
  gate reads `$league->getTvDeal()` off the entity (`EconomyWageTableCommand:459`), not a
  published surface, so its output is **byte-identical before and after** — verified by stash.
  The command is therefore blind to the exact defect that zeroed a division's TV income. Do not
  take an unchanged gate as evidence that nothing moved here.

  ✅ **RESOLVED 2026-11-19 (A7). The paragraph above is kept because its reasoning was right and
  its consequence arrived.** That blindness is exactly what went wrong next:
  `Version20261119120000` corrected `slots` and nothing resynced `tv_deal`, so the gate paired a
  pool-over-18 cache with a corrected size of 16 and read England's TV income **12.5% low**,
  printing a row where `perClub x size != pool`. **Both of the gate's raw reads now resolve** —
  check 3 and check 8's `$tvPerClub`, each `derivedTvDealPence($league) ?? getTvDeal()` — which
  takes the command out of this class of defect rather than fixing one instance of it. ⚠️ **The
  paragraph above counted ONE raw read; there were two.** `Version20261119150000` additionally
  resyncs the column itself, only where `tv_pool_pence IS NOT NULL`.

  The RAW columns are exported as **`prizeMoneyOverride`** and
  **`leaguePositionPotOverride`**, and ⚠️ **those two are the only ones `import()` reads.**
  Writing a resolved figure back into the columns would convert every inherit (NULL) into a
  per-league override on the first round trip — freezing the ladder into 196 rows and defeating
  `5dc3f51b`'s NULL-means-inherit design, silently and with no error.
  `LeagueImportExportRoundTripTest::testARoundTripLeavesAnInheritedLeaguesPayoutColumnsNull()`
  pins it.

  Import falls back to the bare `prizeMoney` key **only when the override key is absent** — keyed
  on presence, not value, so since every new export carries it (often as null) only a pre-change
  file can reach the fallback. That is what keeps an old backup's genuine overrides restorable
  while making it impossible for a resolved figure to reach a column. `EXPORT_VERSION` stays **1**
  deliberately, so existing backups still import.

  **`sponsorCount` was already exported and is what the gate uses**; no `sponsorPot` was added —
  the device rolls the pot itself (`rollLeagueSponsorPot`), and a resolved pot would be asymmetric
  since `LeagueSponsor` rows are not in the export at all (a clear-then-import restores no
  sponsors).
- **`LeagueService`** — league lifecycle logic (season conclusion,
  leaderboard categories), using `LeagueRepository`,
  `GameConfigRepository`. `generateLeaguesForCountry()` reads its per-tier
  financial/trophy/sponsor defaults from `GameConfig::getLeagueTierDefaultsForTier()`
  (DB-backed, shared across every country) rather than a hardcoded const —
  editable via the admin "League Tier Defaults" bulk-edit screen
  (`admin_leagues_overview` → `LeagueAdminController::bulkEditTierDefaults()`,
  route `admin_league_tier_defaults_bulk_edit`), which can also cascade the
  submitted values onto selected already-existing `League` rows.
  **`concludeSeason()` is idempotent per club + season for a RETRY, and
  overwrites for a CORRECTION** — the client queues
  and retries that POST, and a cancelled request can never be proven not to
  have reached the server. Three guards: `UNIQUE(club, season)` on both
  archive tables; the first call's response body stored on
  `SeasonSnapshot::$responseJson` and replayed verbatim (*not* recomputed —
  concluding re-rolls sponsors and regenerates fixtures, so a recomputed reply
  would describe a different world, and would re-roll for every other player
  in that country); and `currentSeason` advancing only when the season being
  concluded *is* the current one, so a late retry cannot skip a season
  forward. The season comes from the new optional `ConcludeSeasonRequest::$season`,
  falling back to `Club::$currentSeason` for older clients — keying on
  "current season" alone is what made a *late* retry unsafe.
  `currentSeason` moves to `max(current, season + 1)`, so a payload for a season
  *ahead* of the server's count is archived and pulls the count up rather than
  being rejected. That is deliberate: the client's outbox **drops** a 4xx instead
  of retrying, so a 422 there would silently lose that season and cascade into
  every later one queued behind it. The only 422 left is a season above 1000
  (`SMALLINT` guard — an out-of-range value would be a 500, which the outbox
  retries forever).
  **A resubmission carrying different figures is a correction, not a retry.**
  `SeasonRecord::matchesResult()` compares the ten result fields
  (`finalPosition, gamesPlayed, wins, draws, losses, goalsFor, goalsAgainst,
  points, promoted, relegated`) and nothing else — the archival blobs are
  excluded because the retry queue resends a 52KB `seasonFixtures` array and a
  reordering of it is a retry, so comparing them would log a correction on every
  flaky connection. Identical figures still write nothing. Differing ones go to
  `overwriteConcludedSeason()`, which rewrites the `SeasonRecord`'s result (via
  `SeasonRecord::overwriteWith()`, which bumps `overwriteCount` and files the
  superseded position and W/D/L on `overwriteAudit` in the same call, since
  either alone is a lie about the other) and re-archives
  `season_snapshot.snapshot_data` from the new payload — the latter through the
  shared `buildSnapshotData()`, passed `SeasonRecord::getLeague()` rather than
  the club's current league, because the club has already moved on.

  **That overwrite is deliberately narrow, and the narrowness is the design.**
  It touches those two rows and nothing else: not the club's league, not
  `currentSeason`, not league sponsors, not fixtures, not
  `Club::$hallOfFamePoints`. The client owns the league-standing transition now
  and this payload is purely backend data, so re-running `resolveNewLeague()`
  here would read the club's *already moved* league and promote it a second
  tier. The derived Hall of Fame score is the accepted cost: correcting a season
  into or out of first place leaves the stored mirror stale until the club's
  next conclude or the next `app:leaderboards:generate`, and a dispute is
  settled by hand from `overwriteAudit` — which is what it is for. Both writes
  are raw SQL in one transaction and there is **no `flush()` on that path at
  all**, which is also why the unpersisted-`LeagueSponsor` hazard below cannot
  arise there; `replayConcludedSeason()` may roll sponsors, so it runs after the
  overwrite returns.

  `storeConcludeResponse()` writes with raw SQL rather than a flush on purpose:
  `rollLeagueSponsors()` has just mutated managed `LeagueSponsor` rows and
  those re-rolls are deliberately never persisted (they only appear in the
  reply), so a flush there would start committing them as a side effect.
  Measured cost: ~65 ms for a full eight-tier pyramid, ~5 ms for a replay.
- **`TrophyConfigFactory`** — the one place a trophy config is defaulted,
  validated and migrated. All-static and dependency-free (following
  `CountryContentRegistry`), because `GameConfig` normalises its own
  league-tier-defaults rows through it and an entity cannot be handed an
  injected service. `validate()`/`validateNullable()` keep known keys, check
  the `TrophyStyle`/`TrophyFinish` enums, accept only `#rrggbb` colours, fall
  back per key and never throw — they sit in front of admin form posts
  (`TrophyConfigType`, `LeagueAdminController`), the world import, and the
  schema migration's backfill. `fromLegacy()` holds the `trophy-N` →
  style + `gold_silver` → `twotone` mapping. Deliberately has **no**
  `random()`: league and competition trophies are admin-chosen or come from
  the tier-defaults table, so nothing server-side rolls one — the admin
  widget's Randomise is `window.randomTrophyConfig()` from the generated
  compositor bundle. See CLAUDE.md's "Trophy Identity" section.
- **`App\Service\CountryContent\CountryContentRegistry`** — single canonical
  per-country content store (place/population/region/capital data, club-name
  suffixes, stadium formats, `WorldRegion`, `MarketPoolService` business
  cluster), keyed by `App\Enum\Country`. Replaced four previously-scattered,
  independently-drifting consts. See
  `docs/world-generation/adding-a-country.md`.
  Its `WORLD_REGIONS` table is the **only** demonym→skin-tone route: every
  nationality resolves `Country::fromNationality()` → `worldRegion()` →
  `WorldRegion::skinWeights()`, and anything unresolved falls back to a
  *uniform* roll across all six `SkinId`s rather than a default region. A
  `Country` with no entry here therefore silently loses its skin weighting, and
  a `WorldRegion` with no country pointing at it can never be selected at all —
  `EASTERN_EUROPE` sat orphaned in exactly that state until `PL` was added.
  `WorldRegionTest` now asserts both directions.
- **`OwnerSpotlightService`** — the landing page's "Owner Spotlight" (richest
  owners + their clubs and divisions, under Chapter 01 of the Journey section).
  Deliberately **not** modelled like `ClubSpotlight`/`LiveTelemetrySnapshot`: it
  is two indexed queries over club/user, so it is computed live behind the same
  short-lived cache `WorldOverviewService` uses — no entity, migration or cron
  entry. Ranks on **`UserLedgerRepository::findTopOwnersByBalance()`** — each owner's
  latest `balanceAfterPence`, i.e. money actually drawn — not on summed club
  balance and not on the deprecated `Club::$totalCareerEarnings`. Owners with no
  ledger entries are absent rather than listed at zero, so the panel is sparse
  (production held **one** ledger entry across 162 owners at the time of the
  switch) and fills in as clients report `dividend_draw`. See
  `docs/api/user-ledger.md`. `OWNER_LIMIT` is 6 because the page lays the board out as
  1 full width, 2 at half and 3 at a third; change the two together.
- **`ReputationDecayService`** — pure arithmetic for dormancy-based reputation
  decay (5 points per whole day a club doesn't sync); `app:reputation:decay`
  owns iteration and persistence. Decay is **transient by design** — reputation
  is client-authoritative and the next sync restores it. Full rationale,
  including why there is no separate backfill command and why the command
  writes through to the non-aggregate `club_reputation` leaderboard entries
  itself, is in `docs/reputation-decay.md`.
- **`LiveTelemetryService`** — feeds the landing page's live activity feed
  (server-rendered Twig via `LandingController`) and, since 2026-10-21, the public
  `GET /api/telemetry` endpoint the React Native app reads (`Api\TelemetryController`,
  contract in `docs/api/live-telemetry.md`). **Two consumers now** — a change to the
  snapshot or feed-item shape affects both, and the API projection strips three stored
  keys (`at`, `time`, `dossier`) that must never reach a client. **Every counter and every feed line is backed by real data.** The
  earlier six static sackings/boardroom-clash/contract-dispute/youth-intake lines
  were illustrative filler with no backing data and were **removed by product
  decision**; "no illustrative filler" is now a binding constraint on every
  category added (see the service's class docblock and
  `templates/landing/sections/_chairmans_terminal.html.twig`). Do not describe
  this feed as containing placeholder entries. One genuine caveat remains:
  `weeksPlayed` is an approximation (sync count x `WEEKS_PER_SYNC` = 4), not a
  true weeks-elapsed count. `tableTurnover` also reads the 7-day feed window, not
  the 24h stats window the HUD header advertises — deliberate, since
  promotions/relegations are far rarer than syncs. Since 2026-11-02 the HUD renders
  that figure as TWO, `promotions` (▲) and `relegations` (▼), counted by
  `SeasonRecordRepository::countTurnoverByDirectionSince()` over the SAME 7-day
  window; `tableTurnover` is still written because `GET /api/telemetry` publishes it.
  The window did NOT move to 24h with the split — measured on the SeasonRecord
  history to hand, movement lands on 33 of 55 days, so 24h would read ▲0 ▼0 about
  two days in five, which is twice as visible as one 0 was.
- **`App\Service\Competition\CupTelemetryService`** — the CUPS band inside the same
  terminal (`cups`, passed by `LandingController`), plus the rows behind the feed's
  `CUP // WINNER` lines. **Read LIVE, not from the snapshot**, unlike everything else
  in that section: the band's countdowns are only honest if the round times are
  current, and a 15-minute-old "RESULTS IN" is 15 minutes wrong. Bounded by
  `LIVE_LIMIT`/`OPEN_LIMIT`/`WINNER_LIMIT`; a short cache would still be safe, since
  the JS counts down client-side. Winners come from the frozen
  `CompetitionResult::$homeClubJson`/`$awayClubJson`, never the live `Club` — same
  rule as `CupResultsBoardService`, which is why a cup won by a purged club still
  renders. Returns `null` when nothing is live, open or ever won, which drops the band
  entirely. Timer semantics: a `DRAWN` round counts down to `matchesResolveAt`
  ("RESULTS IN"), a `DRAW_PENDING` one to `scheduledAt` ("DRAW IN"); `matchesResolveAt`
  is nullable, and both the band's sort and its `nextResultAt` exclude a null rather
  than let it compare below every real date and read as the most imminent of all.
  `aggregate()` also produces `totalGoals`/`totalMatches` for the HUD's
  "Goals Logged" box, summed from `fixtures[]` and **deduplicated by
  `fixtureId`** — that array carries the syncing club's WHOLE division's
  round (see `attachClubDossiers()`), so every player-owned club in a
  division reports the same fixtures and a club syncing twice resends them.
  Measured on real data: 860 raw fixture rows reduce to 627 distinct ones,
  so skipping dedup would have reported 2,586 goals instead of 1,868. The
  `wins/draws/losses` tally above still knowingly double-counts because
  `form[]` carries no fixture identity to dedupe on.
  **`refresh()` raises `memory_limit` to its own `REFRESH_MEMORY_LIMIT_BYTES`
  (512M) for the rest of the process/request, one-way, no restore.** The whole
  24h window is fetched up front and held for the entire pipeline (a dozen
  `build*` passes re-read the same decoded arrays), and real payloads decode to
  **~4.8x** their stored JSON (measured: 200 rows, 28.5 MB of JSON -> 138 MB of
  PHP arrays). php-fpm's 128M default was not enough — the admin rebuild button
  died with `Allowed memory size of 134217728 bytes exhausted` inside DBAL's
  `JsonTypeConvert.php:54`, still decoding, before aggregation began. The raise
  lives in the service rather than in `docker/telemetry-generate.sh` so that the
  cron command and `POST /admin/telemetry-config/rebuild` get the same headroom;
  that script's `-d memory_limit=256M` is now only a floor.
  **The window is also PROJECTED, not fetched whole.**
  `LiveTelemetryService::PAYLOAD_KEYS` is the authoritative list of the nine
  top-level `payload` keys any `build*` method reads (`attendance`,
  `excursions`, `fixtures`, `form`, `ledger`, `playerStats`, `promises`,
  `seasonRecord`, `transfers`), and it is passed to
  `SyncRecordRepository::findValidPayloadsSince()`, which narrows each payload to
  those keys **in SQL** (`jsonb_object_agg` over `jsonb_each`) so nothing else
  crosses the wire or gets decoded. `relationships[]` alone was ~60% of all
  payload bytes (up to 162 kB in one row) and is read by nothing here;
  `facilityLevels[]`, `signings[]` and the scalar club aggregates are likewise
  unread (`SyncService` folds those into the `Club` row at sync time). Measured
  end-to-end over 1794 real payloads: **peak 377 MB -> 231 MB**, with 41.7% of
  payload bytes kept. The service owns *what* it reads, the repository owns *how*
  to narrow it — hence the keys being an argument, not a repository constant.
  **A `build*` method that starts reading a new key must add it to
  `PAYLOAD_KEYS`**, or the key arrives absent and that feed category silently
  produces nothing instead of erroring (the Import/Export failure shape CLAUDE.md
  warns about). `LiveTelemetryPayloadProjectionTest` guards both directions by
  scanning the service's own source with comments stripped.
  Any figure derived from `payload.ledger[].amount` (`capitalDeployedPence`,
  `buildLedgerEvents()`'s spend lines) goes through the class's
  `ledgerAmountToPence()` helper to correct for that field's 100x-true-pence
  convention — see `03_data/output/schema.md`'s "`sync_record.payload` field
  conventions" section. `promises[].offer.amountPence` needs no such
  correction.
  Each selected feed item also carries a `clubId` and a per-club `dossier`
  (latest `MatchResult`s + best-rated player from `playerStats[]`), attached by
  `attachClubDossiers()` after selection — the only non-static step in the feed
  pipeline, since it needs MatchResult rows no payload carries. Keyed on clubId,
  never clubName (names are not unique). The dossier feeds the boardroom overlay
  (`_incident_modal.html.twig`). `findBestRatedPlayer()` recovers `position` from
  `fixtures[].{home,away}PlayerRatings[]` (playerStats carries none) and merges the
  club's home kit into the client-reported personal-traits `appearanceConfig`; when
  no appearanceConfig was reported it returns null rather than inventing a likeness.
- **`MarketDataService`** — assembles market listing data (agents/
  investors/scouts/sponsors/staff) into `MarketDataResponse`.
- **`MarketPoolService`** — manages the shared unassigned-entity pool
  (players/staff/scouts/sponsors) and top-up/consume operations.
- **`MatchEngine/AiEngineStub`** — stub match engine standing in for real
  LLM-based match resolution (explicitly out of Phase 1 scope per its own
  code); delegates to `DeterministicEngine` and annotates
  `MatchEngineResult::$computationAudit['engine']` with `requestedEngine`,
  `resolvedBy: 'deterministic'`, `delegatedFrom`, and `fallbackReason`.
- **`MatchEngine/DeterministicEngine`** — full port of `wunderkind-app`'s
  `ResultsEngine.ts`: dominance score (ability/morale/condition, tactics,
  manager, personality, cohesion) drives Poisson-distributed goals,
  then position-weighted goals/assists/cards/ratings across the XI (preserving
  each player's `appearance` object onto `homeLineup`/`awayLineup`). Also
  records a complete step-by-step computation audit in
  `MatchEngineResult::$computationAudit` (`dominance`, `regulation`,
  `extraTime`, `penaltyShootout`, `goalDistribution`, `cardDistribution`,
  `playerRatings`, `outcome`) without altering the RNG sequence. A
  Competition fixture can never end level — a 90' draw triggers a real
  extra-time simulation, and only falls to a coin-flip penalty shootout
  (fabricated but plausible scoreline) if still level after that. Also
  Hands off to `MatchNarrativeGeneratorService` for `narrativePayload`.
  **The engines take no entities.** `resolve()` is
  `(MatchEngineSide, MatchEngineSide, MatchEngineContext)`: the sides carry the
  XI, staff, engine club keys and display name; the context carries the id the
  RNG is seeded from, which engine was requested, and `allowDraws`. `resolveFriendly()`
  is gone — a friendly is simply `allowDraws: true` on the context, so it goes
  through `MatchEngineInterface` and the registry like anything else instead of
  reaching past both. That boundary exists because the real input surface was
  only five entrant getters and one fixture getter, while resolving one friendly
  previously fabricated a `CompetitionTemplate`, `ActiveCompetition`,
  `CompetitionRound`, two `CompetitionEntrant`s and a `CompetitionFixture` and
  then used reflection to overwrite the fixture's private id — all to supply one
  UUID as a seed. Seeds are unchanged by the move, so results are bit-identical.
- **`MatchEngine/MatchNarrativeGeneratorService`** — walks the
  `EventCategory::MATCH_NARRATIVE` chain-graph (ported from
  `wunderkind-app`'s `narrativeEngine.ts`/`matchTimelineGenerator.ts`)
  to produce the full ordered commentary timeline server-side, including
  extra-time/penalty-shootout markers when applicable.
- **`MatchEngine/MatchEngineInterface`** — contract for match engines
  (input: `CompetitionEntrant`/`CompetitionFixture`).
- **`MatchEngine/MatchEngineRegistry`** — tagged-iterator dispatcher
  selecting a `MatchEngineInterface` by `MatchEngineIdentifier` (see
  `config/services.yaml`'s `_instanceof` binding).
- **`MatchEngine/MatchEngineResult`** — plain value object for a match
  result (score, eventLog, lineups, narrativePayload,
  wentToExtraTime/wentToPenalties/penalty scores, and `computationAudit`),
  persisted by `CompetitionResultsService` into `CompetitionResult` (with
  a guaranteed engine-agnostic `computationAuditJson` envelope even if a
  custom engine omits `computationAudit`).
- **`NameGeneratorService`** — generates names (players/staff/clubs). **214 lines, from
  2,706**: the 2,500-line pool constant moved verbatim to
  `CountryContent\NamePoolRegistry`, and the service now takes a `NamePoolProvider` so a
  country's pool can come from the database. `nationalities()` and `formatFullName()` stay
  **static** (pure enum data and a pure string rule, called without a container);
  `hasNamePool()` became an instance method. The five copies of the English-fallback rule
  collapsed into one `resolveNationality()` — which is how `generateName()` had been left
  **throwing** `Unknown nationality` where the other four fell back silently, turning a full
  `app:pool:warm` red on the 39 poolless countries. It now falls back too, and
  `WarmPoolCommand` warns once per country instead.
- **`NarrativeImportExportService`** — imports/exports narrative content
  (events, playing styles, facility/tactical/archetype templates,
  excursions), plus a `translations` section (non-default-language values
  only, for GameEventTemplate/FacilityTemplate/Excursion/PlayerArchetype
  text fields) — see `NarrativeTranslationService` below and CLAUDE.md's
  "Languages & Translations". `EXPORT_VERSION` bumped to `3` when
  `translations` was added, then `4` when `excursions` (base content, not
  just its translations) joined. `GameEventTemplate`/`PlayerArchetype`
  still export via hand-written field lists (verified complete, but
  guarded against future drift only by `NarrativeFieldCoverageTest`, not
  a `toArray()` method); `Excursion` now exports via `toArray()`, same
  self-verifying convention as `FacilityTemplate`.
- **`NarrativeTranslationService`** — find-or-create for `TranslationKey`s
  linked to one narrative entity field (`ensureKeyFor()`); builds the
  per-(type, language) localization map the `?lang=`-aware endpoints
  (`EventController`, `ExcursionController`, `GameConfigController`,
  `ArchetypeController`) read (`buildLocalizationMap()`); saves the admin
  "Translations" quick-edit screen's submission (`saveTranslations()`).
  The default (EN) value for a narrative field is never stored — always
  read live off the entity via `getFieldValue()`. Deliberately has no
  instance-level cache in `ensureKeyFor()` (see its docblock) —
  `saveTranslations()` dedupes locally instead, since it's the one caller
  that can legitimately ask for the same not-yet-existing key twice (two
  languages, one call). Covers `GameEventTemplate`/`FacilityTemplate`/
  `Excursion`/`PlayerArchetype`.
- **`TranslationCatalogueService`** — builds the generic UI-copy
  `{_meta, entries}` catalogue (`GET /api/translations/{code}` and the
  admin bulk-export), reading `TranslationRepository::
  getGenericCatalogueForLanguage()` in one query rather than per-key.
- **`TranslationCatalogueImportExportService`** — bulk import/export of
  the generic UI-copy catalogue, one language at a time
  (`/admin/translations/content|export|import`). A separate domain from
  `NarrativeImportExportService`'s own `translations` section. Rejects an
  `entries` key that belongs to a narrative-linked `TranslationKey` rather
  than silently overwriting it. `import()`'s optional `$clearFirst` flag
  is scoped to **one language's generic values only** (never a full wipe,
  unlike the narrative import's own "clear existing" checkbox) — a bulk
  import always carries just one language's file, so clearing every
  language would destroy unrelated languages' work as collateral damage.
  `TranslationRepository::deleteGenericForLanguage()` deletes that
  language's rows first; `TranslationKeyRepository::findGenericOrphaned()`
  then prunes any key left with zero translations in *any* language (a
  key still holding a value elsewhere is never touched).
- **`Notification/PushNotificationService`** — the only thing a call site
  should touch to send a push notification:
  `notifyUsers(userIds, title, body, data)` dispatches
  `SendPushNotificationMessage` via Symfony Messenger (async, first use
  of Messenger in this codebase — see `02_architecture/output/
  structure.md`). No call site talks to Messenger or Firebase directly.
- **`Notification/FirebaseMessagingFactory`** — builds the Kreait
  `Messaging` service directly from `FIREBASE_SERVICE_ACCOUNT_JSON`
  (`json_decode` + `Factory::withServiceAccount()`), bypassing
  `kreait/firebase-bundle`'s own YAML credential binding, which has been
  unreliable for a multi-line JSON string with an embedded PEM private
  key (same class of trap as `JWT_SECRET_KEY`, see
  `docs/deploy/hetzner.md`). Wired as a DI factory in
  `config/services.yaml`, not autowired via the bundle's own config.
- **`MessageHandler/SendPushNotificationMessageHandler`** — the actual
  FCM send: resolves `UserDevice` rows fresh at handle time (not
  pre-resolved at dispatch), multicasts in chunks of ≤500 tokens (FCM's
  own limit), and deletes any `UserDevice` FCM reports as
  unknown/invalid.
- **`EventSubscriber/NotificationLoggingSubscriber`** — listens to
  Messenger's `WorkerMessageHandledEvent`/`WorkerMessageFailedEvent`
  (filtered to `SendPushNotificationMessage` and any
  `App\Message\AudienceResolutionMessage` — currently
  `ResolveAdminMessageAudienceForPushMessage` and
  `ResolveNewCompetitionAudienceForPushMessage`), persisting one
  `NotificationLog` row per message actually processed. Deliberately the
  *only* place this is logged — not the handlers — since this event pair
  is the one place that uniformly catches both a handler's own thrown
  exception and a handler-*construction* failure (e.g.
  `FirebaseMessagingFactory::create()` throwing because
  `FIREBASE_SERVICE_ACCOUNT_JSON` is missing/malformed — a real incident
  this subscriber exists to make visible; previously such a failure
  discarded the message with zero trace, since
  `config/packages/messenger.yaml` had no `failure_transport`). For an
  `AudienceResolutionMessage`, the handler's return value (the resolved
  recipient count) is read back via Messenger's `HandledStamp` and folded
  into the log summary — another real incident (an admin broadcast logged
  "success" with 0 actual recipients, indistinguishable from a genuine
  send, because 0 registered devices existed) this exists to make visible.
- **`Notification/FirebaseConnectionValidator`** — "is Firebase actually
  configured correctly right now," for the admin debug page
  (`NotificationDebugController`). Two tiers: (1) structural — does
  `FirebaseMessagingFactory::create()` succeed, no network call; (2)
  live — a `validateOnly: true` send to a dummy token, triaging kreait's
  `Messaging` exception classes to tell "credentials are bad" apart from
  "credentials are fine, the dummy token was correctly rejected."
- **`MessageHandler/ResolveAdminMessageAudienceForPushMessageHandler`**
  — eager, one-time audience resolution for an `AdminMessage`'s push
  channel (`AdminMessage::$sendAsPush`) — reuses
  `AdminMessageService::isEligible()` across every club with a
  registered device, then dispatches chunked
  `SendPushNotificationMessage`s. Only fires once per message
  (`AdminMessage::$pushSentAt` guards re-sends), dispatched from
  `AdminMessageCrudController::persistEntity()`/`updateEntity()`.
  Implements `App\Message\AudienceResolutionMessage` (shared with
  `ResolveNewCompetitionAudienceForPushMessage` below) so
  `NotificationLoggingSubscriber` can log both uniformly.
- **`MessageHandler/ResolveNewCompetitionAudienceForPushMessageHandler`**
  — the `NEW_COMPETITION_OPEN` counterpart, dispatched from
  `app:competition:provision-instances` only when it actually creates a
  new instance (not on every tick that finds one still open). Same
  broadcast-to-every-device-holding-club shape as the AdminMessage
  handler, but filtered by `EligibilityEvaluator::evaluate()` (the
  template's own fixed entry constraints) instead of an arbitrary
  `AudienceGroup` criteria bag.
- **`NpcClubGenerationService`** — generates NPC clubs using
  `FacilityTemplateRepository`, `GameConfigRepository`, `LeagueService`;
  each club also gets a `generateIdentity()`-produced home+away kit+badge
  config (`randomKitVariant()` run twice). The home kit's colors become the
  club's `primaryColor`/`secondaryColor` via `NpcClub::setIdentity()`'s
  auto-sync — there's no separate color-pair generator any more (see
  CLAUDE.md's "Kit & Badge Identity"). Its place-name/suffix/stadium-format
  content now comes from `CountryContentRegistry` (keyed by `Country`), not
  its own consts — see that service above and
  `docs/world-generation/adding-a-country.md`.
- **`PeriodResolver`** — resolves stats time-period filters
  (`StatsPeriod`) into query constraints against `SeasonRecord`.
- **`Personality/PersonalityContext`** — builds role-specific
  personality-generation context (independent of skill level).
- **`Personality/PersonalityGeneratorService`** — generates a
  Staff/Scout personality matrix (Gaussian-based, `gaussianInt()`).
- **`PlayerGenerationService`** — generates a `Player` blueprint
  (position, recruitment source, personality matrix feeding into
  attribute derivation). `generate()` takes two optional overrides of
  `PoolConfig`'s defaults, same shape: `$potentialRange` (world-pack tier
  bands) and `$ageRange` (first-team squads, so an NPC side is never built
  out of the pool's youth age band — see `PoolConfig::firstTeamAgeRange()`).
  Both null by default, so existing callers are unaffected; an inverted range
  clamps to its floor rather than reaching `random_int()` as min > max.
- **`PlayerSnapshotSerializer`** — **THE canonical player shape for every
  device-facing response.** See "One player shape" below; start here before
  adding any endpoint that returns a player.
- **`PlayerBrowseSerializer`** — now a thin `withGuardians: true` preset over
  `PlayerSnapshotSerializer`, kept as its own class because "browsing includes
  guardians, world packs deliberately don't" is a real decision and both
  controllers type-hint it. It no longer owns a shape of its own; the two
  formerly-divergent shapes were consolidated.
- **`YouthPoolService`** — the stratified youth draw behind
  `GET /api/players/youth`. **Draws from the existing pool, never generates**,
  so the tier/nationality spreads are properties of what has been seeded, not
  knobs it can turn: it asks for a target per (tier × nationality) cell, backfills
  the shortfall from the rest of the age window, and returns the *realised*
  distribution so an under-seeded pool reads as an empty shelf rather than a bug.
  Bands on `potential`, not `currentAbility` — a 12–14 year old's ability is
  `abilityTarget × potential` with `abilityTarget` only 0.30–0.60 under 21, so
  ability banding collapses a youth pool into one tier (measured: `currentAbility`
  never exceeded 69 across a real 5,412-player pool, so nothing was ever `elite`).
  Age is a `date_of_birth` window (`dobWindow()`), never a second age formula, and
  is served by `idx_player_youth_draw`. Non-consuming by design. The per-tier
  home-nationality mix is read from `PoolConfig` rather than a const, so it is
  admin-tunable; `TIER_WEIGHTS` stays a const deliberately.
- **`Economy\TierBandScaleResolver`** (added 2026-11-17) — how far below the top of the
  pyramid a tier sits, as a fraction: `midpoint(tier) / midpoint(tier 1)` over
  `starter_config.league_ability_ranges`. **It exists because `EconomyScaleResolver` cannot be
  used under `legacy`** — that one resolves from authored TURNOVER and returns
  `isResolvable === false` on every deployed box, so everything depending on it is inert under
  the model every box is actually running. The ability ladder is authored everywhere, because
  it is what generates players, and it is **the same axis a legacy player's wage scales on** —
  so scaling staff by it makes staff and players move together by construction rather than via
  a second table someone has to keep in step. Returns 1.0 (no scaling) for tier 1, an unknown
  tier, or an unresolvable anchor; never above 1.0, because the anchor is the top tier and a
  mistake should read as "no discount", not "a premium". Its midpoint follows
  `WorldInitializationService::resolveAbilityRange()`'s precedence (`min > 0`, not `isset`) —
  `StarterPackService`'s copy disagrees on a zeroed row, a pre-existing divergence noted in the
  class.
- **`Economy\ServeTimePlayerPricer`** (added 2026-11-17) — the one place a SHARED-POOL player
  is priced, from the browsing club's country and tier. Pool rows are stored at the legacy
  figure because one row is served to every country at every tier, so there is nothing to price
  them against at generation; generated per-country populations (world-pack NPC clubs, and since
  2026-11-17 the founder's starter squad) are priced once at generation instead. Used by
  `PlayerBrowseSerializer` (`/api/scout/search`, `/api/players/foreign`) and directly by
  `/api/players/youth`. **It exists as its own class because the rule previously lived inside
  `PlayerBrowseSerializer` and therefore reached only the endpoints using that serializer** —
  `/api/players/youth` serializes through `PlayerSnapshotSerializer` and so served the stored
  legacy figure, the last surface where a pool player escaped the economy. Returns the row
  untouched in `legacy` mode, with no country/tier, and for an unauthored tier, which is what
  lets it ship inert. **Never call it from inside `PlayerSnapshotSerializer`**:
  `WorldPackSnapshotBuilder` delegates to that class and the pack is a frozen cached surface
  gated by `WORLD_PACK_VERSION`. Owner ruling behind all of this:
  `01_overview/output/tribal-knowledge.md`.
- **`SocialPostRenderer`** — renders `SocialPostTemplate` content with
  stat-category/period substitutions.
- **`SocialPostingService`** — publishes to connected social platforms
  via `HttpClientInterface`, raising `SocialPostingException` on failure.
- **`ScoutGenerationService`** — generates one scout. **A CLUB scout's judgements are banded
  (A32b, 2026-11-21):** drawn from `StaffAbilityRangeService::resolve($country, $tier)` stretched
  by `PoolConfig::$scoutJudgementBandBp` (default 10000 = the tier's own staff band, a starting
  point the owner deferred), clamped 1-100. A shared-pool scout keeps the flat
  `$scoutJudgementMin/Max`. `WORLD_PACK_VERSION` 14 → 15. **`build()` takes `$country` and `$tier`
  and resolves the authored STAFF table for the banded input, which lands on EXPERIENCE — the
  `$abilityRange` parameter is GONE as of A25, 2026-11-20.** A club's scouts and its coaches are
  now banded off ONE authored source. ⚠️ **`PoolConfig::$scoutExperienceMin/Max` (4-34 live) is
  UNTOUCHED, by ruling** — it is the untiered window for the shared pool and a scouting-gameplay
  input rather than only a wage input. ⚠️ **And a scale conflation remains, pre-existing and NOT
  A25's to fix:** the banded figure lands on `experience`, a years-of-experience axis, while the
  staff table is defined against player `current_ability`. The tiered input was already a
  different quantity from `experience` before A25 (it was player potential), so this change makes
  the staff comparison agree without claiming to have settled what the experience axis means.
  Recorded as an open item in `a25-ability-bands-report.md`.
  Without it experience comes from one global range (`PoolConfig::$scoutExperienceMin/Max`,
  4-34 on dev) whatever the club. Scouts were missed when staff were banded on 2026-11-17 —
  a `Scout` is its own entity and never passes through `staffWeeklyPence()` — and were fixed
  the next day after a tier-8 club showed a scout rated 33 beside coaches rated 2-7. Every
  per-club caller passes the SAME band as its players and staff
  (`WorldPackClubGenerationService::generateScouts()`, and through it
  `WorldInitializationService`, `WarmWorldPackClubMessageHandler` and `StarterPackService`);
  the pool generators (`MarketPoolService::generateScouts()`) deliberately do not, because a
  market scout has no tier. The wage needs no ladder of its own: `ScoutWageCalculator`
  interpolates on `ability` — **`experience` until A24, 2026-11-20 (owner ruling)** — which is
  70% banded experience, so banding the experience still moves the wage, one step removed. Measured on EN after the
  fix: scout experience 44-88 at tier 1, 15-35 at tier 4, 2-7 at tier 8. **"Staff" includes
  scouts** — see the owner ruling in `01_overview/output/tribal-knowledge.md`, which also
  records why a wrong ability becomes a wrong wage in the app.

  ⚠️ **It writes SEVEN judgement keys as of 2026-11-20 (A27) — it wrote FIVE before that, and the
  two added keys turned on a feature that had never run.** `build()` rolls
  `potential`/`technical`/`physical`/`mental`/`personality` plus the age-band pair
  `youth`/`senior`, all from the same `PoolConfig::$scoutJudgementMin/Max`, and it is the **only**
  path that has ever written a persisted `Scout`. The app's `ageGateFor()` reads `judgements.youth`
  for under-18s and `judgements.senior` otherwise; with only five keys written it returned 0 for
  all 5,278 dev scouts and every scout in every save, making each one's displayed accuracy 70% of
  its designed value and leaving the noise band permanently untightened. Owner ruling behind the
  fix: scouting accuracy *"should"* vary by the player's age. `Version20261120120000` added the
  keys to existing rows and re-derived `ability` behind them; `WORLD_PACK_VERSION` went 12 → 13.

  ⚠️ **The age-band pair deliberately does NOT get its own bounds.** They are judgements on the
  same 0–100 scale, so a separate `scoutAgeGateMin/Max` would be a second config surface for one
  quantity — and `ScoutAbilityCalculator`'s 70/30 weighting was measured against judgements drawn
  from this one flat range, so banding two of seven differently would move the approved tier
  spread silently. They are rolled independently of each other and of `potential`, because
  deriving `youth` from `potential` collapses the app's accuracy blend to `potential` and changes
  nothing for the under-18s the gate exists for. Pinned by
  `ScoutGenerationServiceTest::testTheAgeBandJudgementsAreIndependentRollsWithinTheConfiguredBounds()`.

  ⚠️ **ADDING OR REMOVING A KEY HERE MOVES EVERY SCOUT'S `ability` AND (from A24) EVERY SCOUT'S
  WAGE**, because `ScoutAbilityCalculator` averages over the keys PRESENT. So it needs
  `app:backfill-scout-abilities --force` behind it and a pack bump — A27 measured the dev
  distribution either side: 11–48 (mean 29.13, sd 6.90) → 12–47 (mean 29.11, sd 6.76).
  `ScoutGenerationServiceTest::testJudgementsAreTheSevenAuthoritativeKeys()` is the pin that makes
  such a change impossible to land quietly; it held five keys until A27 and was changed on the
  ruling, not removed. `GenerateMarketDataCommand::buildScoutJudgements()` writes its own seven
  for a population that is not in this table. **Anything averaging judgements must still average
  over the keys present** — a fixed divisor misrates a pre-v13 pack's five stored values.

  ⚠️ **AND NOTE WHAT IS NOT BANDED: judgements are rolled from the FLAT GLOBAL range whatever
  the club's tier.** Only `$experience` takes `$abilityRange`. That asymmetry is load-bearing —
  it is the reason `ScoutAbilityCalculator` weights experience at 70%, since every point given
  to judgements is a point taken away from the tier separation this banding exists to create.

- **`ScoutAbilityCalculator`** (2026-11-20) — a scout's single **1–100** `ability`, derived from
  the `experience` and `judgements` already on the row:
  `clamp(1, 100, round(0.7 × experience + 0.3 × mean(judgements)))`. Owner ruling — *"experience
  doesn't match 1 to one"* — and the figure three app sites were already assuming existed (one
  fed `scout.experience` into the staff wage band; two type comments called it "raw 0-100 ability
  from backend"). A26 phase 1: the field only, **no wage wired** (that is A24).

  **Deterministic, monotonic in both inputs, clamped 1–100, never 0.** Generation
  (`ScoutGenerationService`, `GenerateMarketDataCommand`), the `Version20261120100000` backfill
  and `app:backfill-scout-abilities` all call this one method, so a backfilled scout and an
  identical freshly generated one never disagree — the same contract `ScoutWageCalculator`
  records for `weeklySalary`.

  **The 70/30 split is an owner decision (2026-11-20), not a tuning default** — see the banding
  note above. Measured on EN club scouts, tier 1 vs tier 8: 0.3/0.7 gives a 18-point spread,
  0.5/0.5 gives 30, **0.7/0.3 gives 42**, which tracks the tier ladder the rest of the economy
  is built on. Consequence accepted for this phase: the shared pool's experience window (4–34 on
  dev) caps a **pool** scout at ~48, so the top of the scale belongs to tier-1 club scouts.
  Widening it is a `PoolConfig` change, not a formula one.

  ⚠️ **It uses exact integer arithmetic, deliberately.** See
  `03_data/output/migrations.md` — a float blend disagreed with the migration's `NUMERIC` SQL on
  6 of 5,278 dev scouts, all exact-.5 cases.

- **`ScoutAbilityLifecycleSubscriber`** (2026-11-20) — derives `ability` on `prePersist` for any
  `Scout`, so no creation path can land the column's floor of 1. Same role and reasoning as
  `PersonalityLifecycleSubscriber` ("centralises generation across every creation path ... so no
  construction site can forget it"); the path it actually catches is the **admin create form**,
  which cannot set `ability` by design. **Unconditional, which is safe because the formula is
  deterministic** — re-deriving a scout `ScoutGenerationService` just derived gives the identical
  figure, so unlike the personality subscriber there is no authored value to protect.
  **On prePersist AND preUpdate** — corrected 2026-11-20, hours after this class first shipped
  prePersist-only. The original design left an admin edit to be followed up with
  `app:backfill-scout-abilities --force`, and that was wrong: `ScoutCrudController` exposes
  `experience` and `judgementsJson` as EDITABLE while `ability` is read-only, so an operator
  could move an input and leave the derived figure stale with nothing saying the two disagree —
  and **A24 prices a scout's wage off `ability`**, which turns that into a wrong wage found far
  from its cause. Relying on a remembered command is not a mechanism.

  ⚠️ **`weeklySalary` IS TREATED THE SAME WAY SINCE A24, 2026-11-20 — the test is unchanged and
  the answer flipped.** This paragraph previously read, correctly for the world it was written in:
  *"`weeklySalary` is deliberately NOT treated this way, and the asymmetry is principled. Its
  admin help says it is 'set by hand here only to override one scout' — an intentional override,
  which auto-recomputation would destroy."* **The test is still whether the field is an override
  or a derivation** — but once A24 priced a scout's wage from a rule, the wage stopped being a
  figure an operator authors. Owner ruling: it is a DERIVATION. So the subscriber derives it from
  the DERIVED ability (ability first, then the wage — the order is load-bearing), the admin field
  is read-only, and the help text no longer promises an override. An operator wanting to pin one
  scout's wage now has no route, which is the ruling rather than an oversight; the honest shape
  for that would be an explicit `weeklySalaryOverride` column.

  A `preUpdate` change does not stick on its own (the changeset is already computed), so the hook
  calls `recomputeSingleEntityChangeSet()`; it early-returns when the derived figure already
  matches, which is the common case and skips the recompute entirely. Side effect worth having:
  an `ability` written by any route is now **corrected** rather than merely ignored.

  Pinned by `tests/EventSubscriber/ScoutAbilityLifecycleSubscriberTest.php` — a FUNCTIONAL test
  through a real flush, because the registration being tagged and the formula being right do not
  together prove the wire between them, and a subscriber that silently never fires looks
  identical to one that does (both generation paths set `ability` explicitly, so no other test
  needs it). Verified non-vacuous: disabling the two listener attributes fails all 7 cases.
- **`StaffAbilityRangeService`** (added 2026-11-20, A25) — **the authored per-country/per-tier
  ability band a CLUB's staff and scouts are generated from, and the one place it is resolved.**
  Reads `PoolConfig::$staffAbilityRanges` (03_data/output/entities.md). Owner ruling, three
  limbs, all settled — do not re-litigate them.

  `resolve($country, $tier)` returns `{min, max, source}` and reports its source for the same
  reason `StarterPackService::resolveAbilityRange()` does: an operator-facing diagnostic that
  re-derived the band would be free to drift from the code it is checking. Precedence is
  authored row → `DEFAULT_TIER_BANDS` → the untiered pair. `$tier` 0 or an empty `$country` is
  **not an error** — it is the shared pool saying it has no tier, which is every
  `MarketPoolService` caller.

  🔴 **WHAT A NUMBER HERE MEANS: the player `current_ability` scale.** Not potential, and not a
  scale of its own. A staff member has no development curve, so the figure is what they deliver
  now and is directly comparable to the `currentAbility` of the players at that tier. Settling
  that **first** is why the seed below is derivable rather than invented: authoring a table
  while "staff 50" and "player 50" denote different quantities would mean authoring against an
  undefined unit.

  **The seed is MEASURED, not chosen.** `bandFromPlayerBand()` maps a tier's authored PLAYER
  band to `[0.45 × midpoint, 0.85 × midpoint]`. Under the live dev configuration 1,200 generated
  first-team players per tier land at a current ability of almost exactly `0.6 ×` their
  potential band's midpoint, p25–p95 spanning `0.45×`–`0.85×`, holding to within a point or two
  at every live tier (live EN tier 1: potential 40–90 → CA p25/p50/p95 = 29/37/54, against a
  seed of 29–55). ⚠️ **A fit, not a law** — against the COMMITTED default band it runs ~10%
  high at tiers 1–3, because current ability compresses against high potential. So it is a
  **seed an operator edits**, and choosing different numbers is calibration, deliberately
  outside A25: what A25 delivered is the authoring surface, the scale definition, and a default
  coherent with the players beside it. `DEFAULT_TIER_BANDS` is exactly this transform applied to
  `StarterConfig::defaultTierRanges()`, pinned tier-for-tier by
  `StaffAbilityRangeServiceTest::testTheCommittedDefaultBandsAreTheTransformOfTheCommittedPlayerDefaults()`
  so retuning the player defaults cannot leave the staff defaults describing a scale that no
  longer exists.

  ⚠️ **`PoolConfig::$coachAbilityMin/Max` SURVIVES AS THE UNTIERED BAND AND IS NOT DEAD
  CONFIG.** It bands the shared hire-market pool — one row served to every country at every
  tier, with no tier to be banded against — precisely the reason `scoutWageMin/Max` survived
  A24's prediction that it would become dead. Narrowed and relabelled on the admin screen, not
  retired; retiring it would only have forced an untiered band to be invented elsewhere. Pinned
  from both sides by that test class.

  **Depth: SC has four tiers and must not carry eight rows.** `seedDefaults()` (merge-if-absent,
  never overwrite) and `syncToPyramid()` (gap-fill upwards, trim downwards) mirror
  `StarterAbilityRangeService` bullet for bullet. Depth is taken from the country's own authored
  PLAYER band rather than a club or league count, because that table is already kept in step
  with the pyramid and is already what the app's country picker counts. Wired at the same three
  places the player twin is: `BootstrapCountryCommand` step 3b, the locations dashboard's "Seed
  defaults" button, and `LeagueService::createLeaguesForCountry()` — in each case **after** the
  player band, because the staff seed is derived from it. `LeagueService` now also returns
  `staffBandsAdded`/`staffBandsRemoved`.
- **`StaffGenerationService`** — generates one staff member. **`build()` takes `$country` and
  `$tier` and resolves `StaffAbilityRangeService` for the band; the `$abilityRange` parameter is
  GONE as of A25, 2026-11-20.** It had two predecessors and both were wrong in the same
  direction: a single global range (`PoolConfig::$coachAbilityMin/Max`, **4-75 on dev against a
  docblock that said 40-75**) whatever the tier, so the bottom of the pyramid drew managers from
  the same distribution as the top — and since ability drives `staffMultiplier` (2.0 up to 12.0
  on dev) that was also a 6x swing in pay; and then a `$abilityRange` parameter every per-club
  caller filled with **the squad's PLAYER band**, which is POTENTIAL. A staff member has no
  current/potential split, so a coach handed a potential band sits AT that figure while the
  players beside him sit well below it — the two sides of every staff-vs-player comparison were
  different quantities. The parameter is **removed rather than defaulted**, so no caller can
  reinstate the borrow without changing the signature. With no country or tier the resolver
  returns the untiered pair, which is still right for the shared pool: a market coach has no
  tier to be banded against. Measured effect on EN tier 8 when banding first arrived: average
  staff ability fell from a 4-75 draw to 4.
- **`StarterPackService`** — builds a new club's starter pack. **`generatePack(country, tier)`
  GENERATES the squad through `WorldPackClubGenerationService` and touches no pool table**, so
  a founder's club is built by the same generator as every NPC club around it. It was a DRAW
  until 2026-11-17: it queried `player`/`staff` by ability band, position, age floor and
  nationality and `em->remove()`d what it took. Three consequences of the change, each of which
  removed a whole class of failure:
    1. **Nothing can be short.** `InsufficientStarterPoolException` is no longer thrown from
       here and `InitializeController::MIN_POOL_SIZE` is gone, so game init can no longer be
       refused at its first step for a thin pool — the one failure in that flow with no
       client-side escape. `WorldPackSet::$starterShortfall` was dropped for the same reason: a
       column that can never be non-zero is a trap.
    2. **Nothing is consumed or persisted**, so there is no longer anything to flush atomically
       with the pack, and the method is safe to call speculatively. Verified on dev: generating
       two full EN sets left `player` and `staff` counts unchanged at 6,482 / 9,784.
    3. **A founder's squad is now on the SAME BASIS as its division.** The band
       (`resolveAbilityRange()`) is applied to POTENTIAL by
       `PlayerGenerationService::generate()` — its parameter is `$potentialRange`, and
       `currentAbility` is the mean of attributes drawn under `abilityTarget x potential`, so it
       lands below the band. The old draw filtered on `currentAbility BETWEEN band`, so a drawn
       starter had its ABILITY in the band while its opponents had their POTENTIAL in it, which
       made founders systematically stronger than the tier they were placed in. Measured on EN
       tier 8 after the change: starter ability 1-3-5 / potential 2-7 against NPC ability 1-3-6
       / potential 2-7. **This is a deliberate balance change and it is NOT gated on the wage
       model** — see `shared/api-backwards-compatibility.md`.
  ⚠️ **AND `resolveAbilityRange()`'s BAND NO LONGER REACHES STAFF (A25, 2026-11-20).** Lines
  151-152 used to read *"Same `$abilityRange` as the squad above — a founder's staff are at the
  founder's level"* and hand the squad's PLAYER band to `generateStaff()`/`generateScouts()`.
  A founder's staff are still at the founder's level, but off the authored per-country/per-tier
  STAFF table resolved inside the generators from `$country` and `$tier`. Lending the player band
  was a workaround for there being no staff table at all, and it could not be tuned out: the band
  is applied to POTENTIAL, so the squad lands below it while a coach handed the same band is at
  that figure from day one. See `StaffAbilityRangeService`.
  Priced with the club's country and tier like an NPC club, where a pool-drawn starter player
  was priced with neither and never re-priced on the way out (the starter pack goes through
  `PlayerSnapshotSerializer`, which deliberately does not re-price). That closed the last
  per-club gap in the economy. `generatePack()` stayed on this class rather than moving to a
  service of its own because `StarterPackDiagnosticService` borrows `resolveAbilityRange()` from
  it so the checker cannot drift from the code it checks.
  Its only use of `ClubInitializationService` is the static
  `countryToNationality()` — it does not assemble the club; `POST /api/club/initialize` does
  that. The pack is still stored on `Club::$starterPackJson`, and those snapshots remain the
  only copy of the squad (a generated player exists nowhere else), so a response lost in
  transit would otherwise leave the club initialized with nothing and a permanent 409 on every
  retry;
  `POST /api/initialize/starter` replays the stored pack with `replayed: true`.
  `resolveAbilityRange(country, tier)` is public so the diagnostic below reports the exact band
  the real generation will use.
- **`StarterPackDiagnosticService`** — read-only "can a starter pack be built
  for country X right now?" check, behind both `app:starter-pack:check <CODE>`
  and the admin screen `admin_starter_pack_check`. Counts only; creates and
  consumes nothing. It reports the draw as a **funnel** (position → + ability
  band → + age floor → + nationality) because the two filters above can each
  be well-stocked while their *intersection* is empty: a tier band that sits
  inside the youth ability ceiling (`PoolConfig::abilityCeilingFractionForAge()`)
  can only ever be matched by players too young to clear
  `playerFirstTeamAgeMin`, so a 20k-row pool reports zero and the pool totals on
  the admin screens look fine. It borrows `resolveAbilityRange()`,
  `distributeByPosition()` and the age floor from the real draw rather than
  re-deriving them, and suggests a workable band from the abilities
  age-eligible players actually carry. Also returns `bandHoldsOnlyKids`,
  which exists for `StarterPoolAuditService` below — telling a band that is
  merely under-stocked from one whose every member is too young is the
  difference between "queue a top-up" and "an operator has to widen the band".
> ⚠️ **`StarterPackDiagnosticService`, `StarterPoolAuditService`, `app:starter-pack:check` and
> `app:starter-pool:audit` NO LONGER GOVERN STARTER PACKS (2026-11-17).** A starter squad is
> generated, so "can a starter pack be built for this country?" is now always yes and the
> verdict these four turn on means nothing for that question. **They were deliberately NOT
> deleted**, because they are the only SCHEDULED thing that tops the shared pool up at all
> (`app:pool:warm` remains the general warmer and is still unscheduled), and the pool still
> feeds `GET /api/players/youth`, `GET /api/players/foreign`, `GET /api/scout/search` and market
> data. Deleting them would have quietly starved those four surfaces. What is now wrong is their
> AIM: the floors and the trigger are derived from a starter-pack draw that no longer happens,
> so they should be re-derived from what actually consumes the pool. Until then they over-report
> and over-queue rather than under-, which is the safe direction.
>
> The entries below describe them as they still behave; read the starter-pack framing in them as
> historical.

- **`StarterPoolAuditService`** — the unattended counterpart to an admin
  reading the check screen above and pressing **Warm**. Sweeps every country in
  `StarterConfig::enabledCountries`, runs the same diagnostic, and for any whose
  verdict is **not** `ok` queues bounded `TopUpStarterPoolMessage` chunks onto
  the `pool` Messenger transport (`docker/pool-consume.sh` drains it; the
  handler generates, this service only decides). Behind
  `app:starter-pool:audit`, run hourly by `docker/starter-pool-audit.sh`.
  Three things make it safe to leave running, and all three are the point of
  the class:
    1. **It only acts on a country that cannot currently serve.** The trigger is
       the verdict, not raw pool counts — a healthy country queues nothing
       however far its pool has drifted from the warm floors. It is a
       starter-pack remedy, not a general pool warmer; `app:pool:warm` remains
       that, and is still unscheduled (see `01_overview/output/deployment.md`).
    2. **It never queues work generation cannot finish.** Under the default
       `PoolConfig` (players generated at 12–13, draw floored at 19) no newly
       generated player is ever eligible, so a player shortfall becomes a
       reported *blocker* rather than hundreds of rows an hour that never move
       the verdict. Same for `bandHoldsOnlyKids`. This is the single most
       important behaviour here — the obvious implementation loops forever.
    3. **It will not stack.** `queueIsBusy()` counts undrained `pool` rows in
       `messenger_messages` directly (no transport-agnostic depth API exists,
       and a tracking table of our own would be a second source of truth) and
       skips the sweep while the previous one is still draining.
  The decision itself is `planFor()`, a pure static taking the diagnosis plus
  current native stock — so the precedence that matters (short-but-unfixable
  becomes a blocker, never a chunk) is asserted directly in
  `tests/Service/StarterPoolAuditPlanTest.php` rather than inferred from mocks.
  Targets are per **nationality** (the unit generation actually addresses —
  auditing against the shared pool-wide count would have all enabled countries
  read the same zero and each queue a full deficit for it) and default to the
  same floors `app:pool:warm` uses. It covers all five starter staff roles,
  where `app:pool:warm` only warms `MANAGER`/`COACH`/`CHAIRMAN` — so a country
  short on `DIRECTOR_OF_FOOTBALL`/`FACILITY_MANAGER` is fixed here and never by
  a hand-run warm.
- **`SessionRevocationService`** — signs a `User` out everywhere. Owns **both**
  halves, because either alone leaves them partially logged in: it bumps
  `User::$tokenVersion` (retiring every already-issued stateless access token —
  see `03_data/output/entities.md`) *and* deletes the account's rows from
  `refresh_tokens`, which are real stored credentials (30d TTL,
  `single_use: false`) that would otherwise mint a fresh access token seconds
  later. Rows are matched on `username`, i.e. `getUserIdentifier()`/email, not
  the id. Also exposes `countActiveSessions()` (unexpired refresh tokens only —
  access tokens are stateless and uncountable, so it is a floor, not a total).
- **`SyncService`** — processes client sync payloads
  (`SyncService::process()`); applies an **absolute** `Club::setBalance()`
  call, not an accumulate — a client resync overwrites, doesn't add.
- **`TokenEncryptionService`** — encrypts/decrypts OAuth tokens using
  libsodium secretbox (key generated via
  `sodium_crypto_secretbox_keygen()`).
- **`TransferLeaderboardService`** — computes top-sellers/most-valuable
  transfer leaderboards from `TransferRepository`.
- **`UserLedgerService`** — single writer of `UserLedger` rows (currently just
  dividend draws). `recordDividendDraws()` scans a sync payload's free-form
  `ledger[]` array for `category === 'dividend_draw'` entries and persists one
  `UserLedger` row per match, chaining the user's overall centralized
  balance (`balanceBeforePence`/`balanceAfterPence` on each row) across
  entries. Called from `SyncService::process()` on every live sync, and from
  the one-time `app:backfill-user-ledger` command replaying every historical
  `SyncRecord` — both share this one implementation so the before/after
  chaining logic exists in exactly one place. Idempotent per
  `(sourceSyncRecord, sourceLedgerIndex)` via
  `UserLedgerRepository::existsForSource()`. `dividend_draw`'s `amount` is
  taken as real pence, unlike every other `ledger[].category` (which is
  100x-inflated) — a deliberate choice for this brand-new category, not an
  oversight; see `schema.md`'s `sync_record.payload` field conventions and
  `docs/api/user-ledger.md`. See "Centralized User Ledger" in CLAUDE.md.
- **`WorldInitializationService`** — initializes a country's world data
  (players/staff/scouts pools, starter configs) on first access.
  **`WORLD_PACK_VERSION` is 14 (2026-11-20) and must be bumped for *any* payload shape
  change, not just the three snapshot builders.** (It read 9 here while the constant was
  already 10 — the R2 authoring bump — and 11 while the constant was already 14, so treat the
  constant as the source of truth and this line as a mirror. ⚠️ **This line has now been stale
  twice**, which is the argument for reading `WorldInitializationService:277` rather than this
  file.) **Three bumps have landed since v11, all of them ABILITY-shaped census content and
  none of them money** — v12 (scouts gain a derived `ability`), v13 (`3e1555c5`, two age-gated
  judgement keys join the five), v14 (`a818a60b`, staff ability comes off the new authored
  per-country/per-tier table). ⚠️ **v14 is the one that qualifies "money is the only thing a
  bump is for"**: a club's staff exist nowhere but in cached world packs and starter packs, and
  nothing re-derives a staff member the way `app:backfill-scout-abilities` re-derives a scout,
  so **re-authoring `pool_config.staff_ability_ranges` reaches an existing cached country only
  through a rebuild.** It is still not money, so v11's docblock claim stands as written. ⚠️ **v11 took ALL money out of the pack and is recorded in the
  constant's own docblock as the last bump money will ever cause**: re-authoring a wage,
  balance, payout, land price or sponsor band now reaches a new save with no bump and no
  regeneration, because the device resolves every monetary figure from live config.
  `WorldPackCarriesNoMoneyTest` fails if a money key returns. It was missed when the trophy-sprite
  work (`Version20261018202041`, 2026-10-18) replaced the league block's
  `trophyImage`/`trophyColour` with a single `trophy` TrophyConfig, so 84 of 85
  cached packs went on serving the retired asset-slug shape — the cache has no
  TTL and this constant is the only thing that invalidates it. Second time that
  has happened (version 1's note records the all-10s personality matrices).
  **A bump now makes every existing SET unclaimable at once** (the claim filters on the
  version), not merely a miss, so every live country needs rebuilding before it can serve a
  pre-built world again — until then each falls back to the live draw. `app:worldpack:warm
  <CODE>` is the rebuild, and `app:worldpack:maintain` restocks every live country
  unattended, which is the one thing that makes a bump self-healing without an operator.
  `--force` and `--tier` no longer exist: clearing the unclaimed stock is what warm always
  does now (claimed sets are spared, so the old "country has no packs mid-run" hazard is
  gone), and half a set is not servable. The admin dashboard's `stalePacks` figure
  (`DashboardStatsService`, counting `payload_version <> WORLD_PACK_VERSION`) still counts
  rows; the figure to watch is COUNTRIES BELOW TARGET on the Worldpack cache screen.
  Nothing breaks if it is never run — a stale pack is a miss, so it self-heals on
  the next request, and that one client pays the rebuild (measured: ~8s for all 8
  tiers of an 8-club country, ~18s for an 18-club one).
  `buildLeaguesPack()`/`buildTierPack()` draw each NPC club's full staff —
  Manager/Coach/Chairman (unfiltered draw) plus Director of Football/Facility
  Manager/Scouts (nationality-filtered with backfill, via `fillStaffRole()`/
  `fillScouts()`) — sized per league tier by
  `StarterConfig::$npcSquadConfig`. **NPC players, staff AND scouts are all generated FRESH IN
  MEMORY and never drawn from or deleted out of the shared pool** — this entry used to say
  they were pool-deleted on consumption, which has not been true since
  `WorldPackClubGenerationService` took the work over. **Since 2026-11-17 nothing in world
  generation touches the pool at all**: the starter squad was the last thing that did, and it
  is generated now too.

  **`Agent` is the one shared population a pack still READS.** `agentRepository->findAll()`
  feeds `selectBoundedAgentPool()`, and the chosen subset is referenced by the generated
  players (`assignAgents()`) — referenced, never consumed or deleted, so one agent legitimately
  represents players across many clubs and many packs. `worldPackPlayersPerAgent` is what stops
  the DISTINCT agents in a pack scaling with the whole agent table.

  Scouts are surfaced in a `scouts[]` array on each NPC club snapshot (`buildClubSnapshot()`).
  See `docs/api/npc-club-staff-scouts.md`.
- **`WorldOverviewService`** — builds world overview figures, consumed
  both by `GET /api/world/overview` and directly by `LandingController`
  for server-rendering. **Takes `LeagueSizeResolver` since `c11c7f2d` (2026-11-20)** so its
  `tvDeal` and `tvPoolPence` are the country-scaled figures rather than the raw columns.
  ⚠️ **It caches for an hour**, so a factor or pool change shows here only once that cache
  expires — do not read a stale overview as evidence that scaling did not apply.
- **`WorldPackSetService`** — the reader's half of the world-pack buffer: claims a
  `WorldPackSet` for a club, reads a tier out of one, counts a country's stock.
  **`claimForClub()` returns null as a NORMAL answer**, meaning "this country has no stock",
  and the caller falls back to the old live draw — that fallback is what keeps the whole
  change backwards compatible, because a new refusal at the first step of game init is
  unrecognisable to a shipped build and the init flow has no client-side escape. It does a
  **reconcile read first**, not for tidiness: the claim is a raw UPDATE that commits on its
  own and the club-side write is a separate flush, so a failure between the two would
  otherwise have the retry claim a SECOND set and leak the first. `deficit()` counts
  ready-and-claimable plus recently-BUILDING, the second half **time-bounded**
  (`BUILD_STALE_AFTER`) because one worker killed mid-build would otherwise leave a row that
  suppresses every future top-up for its country permanently. 🔴 **The time bound narrows that
  window; it does not close it, and inside the window the gate lies.** A set is persisted
  BUILDING before its first tier is built, so a stranded row makes a country with ZERO
  claimable sets report a deficit of zero for thirty minutes — and every top-up path reads that
  gate. Demonstrated on the dev stack 2026-11-21: EN at 0 claimable of 2 with two BUILDING
  rows, `app:worldpack:maintain` printing "EN at target". So `deficit()` now delegates to
  **`stock()`**, which returns `target`/`claimable`/`building`/`deficit` plus a **`starved`**
  flag (`claimable < target` with `deficit === 0`) that callers must report differently from
  being stocked, and **`reapStaleBuilding()`** marks a BUILDING set older than
  `BUILD_STALE_AFTER` as FAILED with a reason — at ERROR level, which matters because prod's
  monolog is fingers_crossed and the INFO "at target" no-op wrote nothing at all.
  `deleteUnclaimed()` spares CLAIMED sets (the regenerate path still uses it), and
  **`countClaimed()` (2026-11-22) exists so a rebuild can SAY it spared them.** The admin
  delete-country button instead calls **`deleteAllForCountry()`** (2026-11-22): unclaimed sets
  deleted, claimed sets emptied of their payload rows but kept — **except a world a device is
  still loading, whose rows are spared** (`rowsSpared`, 2026-11-23) — and a count of rows before /
  deleted / remaining so a concurrent top-up shows as a warning rather than a silent survivor. A
  spared set keeps its tier payload rows at the version it was built at, so after a
  `WORLD_PACK_VERSION` bump a FINISHED regenerate still leaves rows at the old version in
  `country_world_pack_cache`. On 2026-11-22 that was reported as the rebuild having left v14
  elements behind. ⚠️ **It had not**: a stale set is unclaimable (the claim and
  `countReadyUnclaimed()` filter on the current version) and a stale ROW is unservable
  (`WorldPackCacheService::readTier` filters again, per row). The thing missing was the
  rebuild saying so — `WorldPackGenerationOrchestrator::startRun()` now returns `clearedSets`
  / `keptClaimedSets` and the admin response carries both plus a prose note. The `MIXED: 14,
  15` CHECKS row that prompted it is app-side: `worldPackVersion.ts`'s module cache survives
  `Start New Game`. Full account: `wunderkind-docs/economy-loose-ends/mixed-pack-version-report.md`.
- **`WorldPackSetTopUpService`** — adds ONE set, clears nothing; the unattended counterpart
  of the admin regenerate. Dispatched on every game initialisation and by
  `app:worldpack:maintain`. **Deliberately does not go through `WorldPackGenerationRun`**:
  that table is single-flight per country, and a top-up fires on every init, so the collision
  would be the common case rather than a race — and it would queue ~160 club messages of
  routine restocking in front of an admin who just pressed Regenerate. It builds one whole set
  inline on its own `worldpackset` transport instead, the same work `app:worldpack:warm` did in
  one process, with `em->clear()` between tiers. Three guards, all needed: a cheap gate at the
  dispatcher, a deficit **re-read on drain** (the clamp that makes the pipeline safe to re-run,
  same reasoning as `TopUpStarterPoolMessageHandler`'s), and a per-country
  `pg_try_advisory_lock` so a burst of 50 inits costs 49 instant no-ops. `rebuild()` is the
  `app:worldpack:warm` path: clear unclaimed, then build N unconditionally. `stock()` and
  `reapStaleBuilding()` pass through to `WorldPackSetService`, and `topUp()` logs a starved
  country at **WARNING** rather than folding it into the INFO `at_target` no-op.
- **`WorldPackCacheService`** — **now entirely set-scoped**, and that is a correctness
  requirement rather than a rename. It used to resolve rows through
  `findOneBy(['country','tier'])`, correct for exactly as long as a country had one world; a
  country now holds a buffer of sets, so that lookup would return an arbitrary one of them and
  the damage would be silent — a client served tier 1 of one world and tier 2 of another, every
  response a 200. `getOrBuild()`, `isCached()`, `forceRebuild()`, `allTiersCached()` and the
  `pg_advisory_lock` that serialised cold builds are all **gone, not patched**: the lock existed
  only so two cold callers could not both insert and collide on `uq_country_tier`, and the
  no-set path now builds inline and writes nothing, so there is no insert left to race on.
  What remains is `readTier()`, `hasTier()`, `allTiersPresent()`, `replaceWithPayload()`,
  `deleteBySet()`, `prunePayloadsClaimedBefore()`, and (2026-11-23) **`readClaimedTier()`** (a
  claimed set's row at any version), **`markServed()`** / **`allServed()`** (the row's
  `served_at`; served rows are KEPT so a retry replays), **`pruneWorldsInitialisedBefore()`** (the
  hourly clear of finished worlds) and the country-wide count/delete used by
  `deleteAllForCountry()`, which spares loading worlds.
  **RETIRED, 2026-11-17 — do not reintroduce.** Until sets, a cache miss was serialized
  behind a session-level `pg_advisory_lock` on (country, tier) and re-checked under it,
  because two concurrent `POST /api/initialize/league/{tier}` calls for one tier both missed,
  both ran the generator, and both inserted — one dying on `uq_country_tier` with a 500 after
  doing all the work. That is gone because **the race is gone, not because it stopped
  mattering**: payload rows are now written only inside a generation run (single-flight per
  country) or a top-up (single-flight per country via its own advisory lock), and the no-set
  request path builds its tier inline and writes nothing, so there is no insert left to
  collide. A lock whose reason has evaporated is how the next reader concludes it must still
  be load-bearing.
- **`YouTubeFeedService`** — fetches/filters the YouTube channel feed
  (drops entries with an empty `<media:title>`).

## Event subscribers (`src/EventSubscriber/`)

Not a service-layer concern per se, but worth noting alongside services
since they run implicitly on every entity write:

- **`AppearanceLifecycleSubscriber`** (`prePersist`) — auto-fills a
  generated appearance on any `Player`/`Staff`/`Scout`/`Agent` persisted
  without one, via `AppearanceGeneratorService` — covers every creation
  path (services, commands, admin).
- **`PersonalityLifecycleSubscriber`** (`prePersist`) — auto-fills the
  Personality Matrix on any `Staff`/`Scout` persisted without one, via
  `PersonalityGeneratorService`. `Player` is deliberately excluded —
  `PlayerGenerationService` rolls its own matrix.
- **`ApiExceptionSubscriber`** (`kernel.exception`, priority **-48**) — turns
  any uncaught exception on an `/api` path into RFC 9457
  `application/problem+json` carrying `error` (a stable machine slug),
  `detail` and `violations[]` (one entry per failed field). Without it a
  `#[MapRequestPayload]` validation failure rendered Symfony's **HTML** error
  page whenever the request had no `Accept: application/json` — which is what
  the app sends — so the client got a 422 with nothing machine-readable in it
  (Sentry `155644075`, `POST /api/owner-avatar` mid-onboarding). The priority
  is load-bearing: it sits between the security firewall's own exception
  listener (1), so lexik's JSON 401 is left alone, and
  `ErrorListener::onKernelException` (-128), so the HTML renderer never sees
  an `/api` path. `/admin` is untouched — it is a browser UI. A 5xx `detail`
  is always a fixed string; the real message is logged, not returned.
  Contract: **Error responses** in `docs/frontend-integration.md`.
- **`IdempotencySubscriber`** (`kernel.request`/`kernel.response`) — replays a
  cached response for a repeated `Idempotency-Key` on POSTs under
  `/api/competitions/`, `/api/friendlies/`, `/api/inbox/` and the exact path
  `/api/club/initialize`. It only replays a request the server actually
  *finished*. **`/api/league/conclude-season` is deliberately excluded** despite
  being what the client's retry queue was built for: it has a domain-level
  guarantee (club+season, which also survives a request killed mid-flight), so
  the body-hash check could only ever fire as a false positive — and the client
  drops a 4xx, which would turn that into permanent loss of a season. The
  principle: the header covers paths with no domain-level guarantee, and a path
  that has one should not take on the header's failure mode. A key sent to a
  non-allowlisted path is ignored, not rejected.

## One player shape

**The world-pack player snapshot is the universally expected structure whenever
the API returns a player object to the frontend device.** Any new endpoint that
returns a player emits this shape — do not invent a per-endpoint variant, and do
not reach for a different serializer.

It is produced by `PlayerSnapshotSerializer`. `WorldPackSnapshotBuilder::
buildPlayerSnapshot()` and `PlayerBrowseSerializer` both delegate to it, so the
world pack, starter pack, `/api/scout/search`, `/api/players/foreign` and
`/api/players/youth` all serve byte-identical keys and the client needs exactly
one upsert path.

There used to be two shapes that overlapped on ~20 keys and disagreed on five.
Consolidation was a strict **superset** — no key either shape emitted was removed
or redefined:

- browse endpoints **gained** `morale`, `isActive`, `potentialTier`
- the world-pack snapshot **gained** `tier`, `overall`, `potentialTier`

Two deliberate exceptions to "one shape", both opt-in flags on the serializer:

- **`guardians`** — on for browse and youth, **off for world packs**.
  `Player::$guardians` is a lazy collection, so including it in a country-sized
  pack would fire a query per player across thousands of players.
- **`isYouth`** — set only by `/api/players/youth`, and *omitted* rather than
  emitted as `false` elsewhere, so no pre-existing response gained a key.

`tier` vs `potentialTier`: `tier` keeps its original `currentAbility` meaning so
already-shipped clients are unaffected; `potentialTier` bands `potential` and is
the one to classify youth on. `PlayerSnapshotShapeConsolidationTest` pins both
legacy key sets literally — those arrays are a historical record of what shipped,
not a description of current output, and must never be edited to match new output.

No `src/EventListener/` directory exists.

## Economy scaling (`App\Service\Economy`, added 2026-11-12)

**`EconomyScaleResolver` — THE only place country and tier compose into a money
figure.** Read it before adding any per-country or per-tier money calculation;
the point of the class is that there is nowhere else to put one.

Why one class rather than a helper per caller: the chain is short, but its
inputs live in three tables (`country_profile`, `game_config`,
`starter_config`) and its output gets *baked into generated rows that outlive
the request*. Two call sites composing the same factors in a different order,
or rounding at a different step, produce clubs in the same division that
disagree about what a player costs — and nothing surfaces that except a player
noticing. This codebase has already made that mistake once, with the three
copy-pasted wage-multiplier tier-walks in `WorldPackClubGenerationService`,
`MarketPoolService` and `StaffGenerationService`.

**Integer basis points, one division at the end.** Every factor is an integer
in basis points and the chain divides exactly once, with `intdiv`, where it
becomes pence. No float enters it. The single exception is the ability curve,
which needs `pow()` with a fractional exponent: it is computed in ONE method
and rounded ONCE, and the result is carried as **pence × 10⁶**
(`WAGE_SCALE_UNIT`) so the per-player multiply downstream stays integer too.
That unit is not fussiness — `S_tier` for a bottom division is a fraction of a
penny per unit of ability^k, so rounding it to pence would quantise every wage
in the division to a handful of values, and at a small country factor would
round it to zero and make every player free.

**The reference squad is read from the same config the world generator uses** —
`starterConfig.npcSquadConfig` for size, `starterConfig.leagueAbilityRanges`
for the POTENTIAL band, `PoolConfig::firstTeamAgeRange()` for ages and
PoolConfig's position weights for the position mix — so the figure the wage
scale is calibrated against is the figure that actually gets paid.
⚠️ **Since 2026-11-19 the band is not priced directly.** It is a *potential*
range, and a wage is paid on *current* ability, so each member is a potential
rung mapped through `PlayerGenerationService::expectedCurrentAbility()` before
being raised to `k`. Pricing the band itself left real squads paying 21–35% of
the budget they were nominally calibrated against; see
`referenceSquadAbilitySum()`'s docblock and
`docs/economy-loose-ends/a10-wage-scale-report.md`. There used to be a third ability table —
`gameConfig.leaguePlayerAbilityRanges`, a stored column published to the app
that no server code read and that disagreed at every England tier. It was
**dropped** on 2026-11-13 (`Version20261113160000`); the published key of that
name is now built from `starterConfig.leagueAbilityRanges` by
`EconomyConfigPublisher`, so one table feeds both pricing and publishing.

**`tierCountFor()` moved here from `NpcClubGenerationService`**, which was the
only place in the codebase that read `leagueTierCount`. It belongs with the
other per-country economy inputs, and the resolver needs it anyway to clamp a
requested tier to a pyramid that does not have it. `NpcClubGenerationService`
delegates; `reputationForTier()` still reads it on a hot loop, which is why the
resolver memoises per request (a world-pack build resolves the same country and
tier once per club, and without the cache the baseline lookup is one query per
club).

**Raw row indexing, reversing an earlier convention.** Tier t reads row t; a
4-tier country uses rows 1-4 and is not stretched across the eight-rung tables.
`GameConfig::scaleTierToEight()` is gone and
`getNpcClubBalanceRangeForTier()`'s `$tierCount` parameter with it. The
reasoning is in that method's docblock: one link of a money chain stretching
while the others do not is worse than a bottom division that is merely
generous. **Still asymmetric with two interpolations, deliberately** —
`NpcClubGenerationService::reputationForTier()` and
`GameConfig::getNpcClubSizeWeightsForTier()` span the country's own depth,
because they have no rows to index and a fixed divisor of 7 would strand a
3-tier country 28% along its own scale. `GameConfigTierScalingTest` pins both
halves of that line.

`inflationIndexBp()` is computed here and applied **almost nowhere** — never to
a generated row, a published value, or a world pack. Compounded in integers one
season at a time rather than with `pow()`, because an operator may have to
reproduce a ceiling by hand from the audit record and `(1+r)^n` in floating
point does not reproduce by hand. The season arrives from a device-mirrored
column so it is bounded (200) rather than trusted.

`EconomyScale` is the returned value object, and **the breakdown is the
product, not a debugging extra**: the admin preview screen renders exactly its
fields, and a resolver returning a single integer would be impossible to
sanity-check before turning scaling on for a country. `isResolvable` is false
when the turnover row is unauthored — the shipped state.

**`SponsorBandResolver` — what a league sponsor pays, scaled by country.** Replaced
**byte-identical** copies of the roll loop in `LeagueService::rollLeagueSponsors()` and
`WorldInitializationService::rollLeagueSponsors()`; both are still public (one is called by
`WorldPackTierAssemblyService`) and both now delegate.

That is the **fifth** duplication this overhaul collapsed, after three copies of the wage
tier-walk and three of the ability-band lookup. The pattern is consistent enough to name: money
arithmetic here gets copied to the second caller rather than extracted, and every copy is a
place the two can disagree about a figure that then gets stored in a cached pack.

**COUNTRY FACTOR ONLY, NOT COUNTRY x TIER**, and that is the decision most likely to be
"corrected" later. A league's tier variation is already expressed by `League::$sponsorCount`
(authored per tier) and the size mix its sponsors draw from, so applying the tier factor too
would double-count it and quietly make a tier-1 pot enormous. `SponsorBandResolverTest` asserts
two tiers of one country agree even with a 5x tier-1 factor set.

**Not gated on `economyWageModel`** — a sponsor band has nothing to do with how a player is
priced — so it applies the moment a country factor is set. That used to mean the runbook
required a `WORLD_PACK_VERSION` bump on a factor change and not only on a model flip, because
`sponsorPot` was part of the cached league block.

⚠️ **NO LONGER, SINCE v11 (2026-11-18): `sponsorPot` is NOT in the pack, so a sponsor-band or
country-factor change needs no bump and no regeneration.** The device rolls the pot itself from
the division's published bands, through `rollLeagueSponsorPot` — which is what every season
boundary after the first has always done; season 1 was the only one taking a server figure. The
inputs it needs are the sponsor CENSUS, and `GET /api/initialize/leagues` now publishes them
(`sponsorCount`, plus `sponsorSizes` counted off the league's `LeagueSponsor` rows). That
endpoint is uncached, so adding them cost no bump either.

**THREE SOURCES SINCE 2026-11-15, resolved in this order** (`bandFor()`): the explicit per-tier
row (`economySponsorBandsPerTierPence`, used **verbatim** — an override), else the flat column x
that tier's ratio (`economySponsorTierRatioBp`), else the flat column alone. The country factor
applies **once, last**, to whichever won, in a single `intdiv` per figure — truncating after the
ratio and again after the factor loses a penny twice, and the published band then disagrees with
the rolled one.

The ratio table exists because the explicit table is 48 figures per country to author and
re-derive by hand; this is the same ladder as a tier-1 base plus eight ratios. The override is
**not** scaled by the ratio: a hand-authored division must not move when a ratio is retuned,
and no reading of the two tables would tell you which figure won. **Tier 0 means "no tier"** and
reads neither table, which is what keeps the published country-level `sponsorBandsPence` (what
an older build reads) unscaled. Ships at parity, so every tier resolves exactly as before.

`economySponsorTierRatioBp` is deliberately **a different table from `economyTierFactorsBp`** —
the two look identical in shape and price different things, and sharing them would mean a wage
retune silently re-pricing every sponsor in the world.
`SponsorBandResolverTest::testTheTierFactorStaysOutEvenWhenASponsorRatioTableIsAuthored()` pins
that with both authored. Ladder behaviour: `SponsorTierRatioTest`.

**`TicketPriceResolver` — the gate price per division, same shape, added 2026-11-15.** The
backend has never held a ticket price; the app shipped a flat 2500p compiled into the release,
which under elasticity starts a bottom-tier club ~39% under its own attendance. `priceFor()`
resolves the explicit per-tier price (`economyTicketPricePerTierPence`) as an override, else
`economyTicketPriceTier1Pence` x `economyTicketPriceTierRatioBp`, else 0 — country factor once,
last, one `intdiv`.

**0 means "unauthored, use your own figure"**, not "free", because there is no flat predecessor
to fall back to, and it propagates: a 0 base resolves every tier to 0 whatever the ratios say,
which is what makes the ladder safe to author before the base figure is agreed. A real price is
**floored at 1p** so a very cheap division cannot truncate into reading as an unauthored one; a
country whose factor truncates to 0 against the baseline resolves to 0, matching `scalePence()`.
**Published above 0, it is the ADVISED price** the app's elasticity measures a club against —
see `docs/api/economy-config.md`. `TicketPriceResolverTest`.

**`LeaguePayoutResolver` — the champion's prize and the position pot, added 2026-11-16.** The
third resolver in this family and the first for figures that were already published as stored
absolutes. `prizeFor(League, ?GameConfig)` and `positionPotFor(...)` resolve **the league's own
column when it is NOT NULL (an override — no ratio, but SINCE 2026-11-20 with the country factor,
via `scaleExplicit()`), else the tier-1 base × this tier's ratio × the country factor, else
null**. `null` means unauthored and is not `0`; the publish sites render it `—`.

⚠️ **THIS PARAGRAPH SAID "VERBATIM — NO RATIO, NO COUNTRY FACTOR" UNTIL `c11c7f2d`
(2026-11-20), AND THAT IS RETIRED** by the owner's ruling *"everything should scale. TV, prize,
position and parachute."* An explicit per-league figure is now a **baseline-country** figure.
The old wording was not protecting anything: measured on the live export, **all 196 leagues hold
a non-null override and every one is a cascaded copy of the country-blind tier default**, so
"verbatim" was defeating the factor for the whole world rather than preserving one hand-authored
division. The cost, stated because it is a real one: the admin's per-league override field now
means *"in England's terms"*, so a future genuinely hand-authored Scottish override must be typed
at the baseline scale. England's factor is exactly 10000, so every England figure is unchanged.
`parachuteFor(League, ?GameConfig)` joined the class in the same commit — see the parachute entry
in `03_data/output/entities.md`.

**NULL NOW MEANS INHERIT**, which is the change that makes the ladder reachable.
`Version20261116181000` cleared the column on every league precisely because every one held a
cascaded tier default — measured on the live export, all 24 eight-tier countries byte-identical
and SC holding rows 1-4 of the same ladder, so there was not one genuine override in the world.
Had the column kept winning, the ratio tables would have been authored, correct and ignored.
NULL = inherit is already the convention for the two sibling fields `League::$tvPoolPence` and
`League::$leaguePositionDecreasePercent`.

**READ WHAT THE TWO FIGURES ARE**, because the names suggest pools and they are not: `prizeMoney`
goes **whole to the champion**, and `leaguePositionPot` is the **first-place** amount, each lower
placing tapered by `leaguePositionDecreasePercent`. So a division's whole position bill is the pot
times the sum of the multipliers — **5.5× at the authored 10% taper for any league of 10+ clubs**,
but 3.85× at 15% and 2.70× in a 3-club league, which is why `taperSumPpm(clubs, decreasePercent)`
computes it rather than anyone assuming it.

⚠️ **ITS ARITHMETIC IS NOT THE SIBLINGS' ARITHMETIC, AND MUST NOT BE "TIDIED" INTO IT.** Both
other resolvers end in one `intdiv` over `BP * BP`. At parts per million and a £100,000,000 base
that numerator is `1e10 × 1e6 × 1e4 = 1e20` against an int64 ceiling of 9.223e18 — PHP does not
raise, it silently becomes a float and loses pence. Pre-combining the two dimensionless factors
avoids the overflow but is **wrong**, and was written that way first: at tier 8 against a 20%
country a 424 ppm ratio truncates to 84 ppm instead of 84.8, a 0.94% error that grows as the
ladder steepens. The shipped form splits the money instead — `n = base × ratio`, then
`n = a·D + b`, then `a × factor + intdiv(b × factor, D)` — which is ONE truncation on the exact
quantity with no intermediate above 1e16. `LeaguePayoutResolverTest` pins the overflow case and
the exact-20% case; both were caught by tests, not by reading.

The tier factor is deliberately absent, as with sponsors. Gate check 8 bounds the result:
non-increasing ladders, TV + position + prize per average club inside **10-55%** of turnover with
the pyramid's two ends within **5×** either way, a champion's own take under 100% of its turnover,
and the prize-plus-position contribution flat across tiers — that last being the invariant the
ladder creates and the only one TV cannot mask.

⚠️ **The 55% ceiling and the 5× spread were 50% and 4× until 2026-11-18**, when authoring R2
showed both mis-calibrated: EN tier 1 landed at 50.38% and 4.34×. The cause is not the ladder —
prize and pot are a flat 9.29% of turnover at BOTH ends — but TV's SHARE of a turnover figure that
moved beneath it: `league.tv_deal` is an authored absolute, R2 cuts tier-1 turnover 15% and
deliberately does not re-derive TV, so TV goes 35.0% → 41.1% with no TV figure changing. The
spread cap was also measuring the pyramid rather than a mis-authoring, since EN tier 8's TV deal
is £4,950 a year. The owner re-set both; every costed alternative was worse (see the constants'
docblocks in `EconomyWageTableCommand`). `CHAMPION_SHARE_MAX_PCT` and the flatness tolerance were
NOT touched, and the flatness check — the one that actually catches a ladder drifting off its
turnover table — passes with 0.0065pp against its 0.5pp tolerance. `LeaguePayoutResolverTest`, and
`docs/deploy/economy-rollout.md` §4c for the authored figures.

**`NpcClubGenerationService::balanceForTier()` is country-scaled since 2026-11-12**, and that
was a GAP rather than a choice: decision 4 of the economy brief lists NPC balances among the
things the backend bakes the country factor into, and the step-5 wage unification threaded
country and tier through players and staff while leaving the balance table on raw figures. A
club in a country scaled to 20% was paying **20% wages out of 100% money** — not a cheaper
country, a different game. The band is scaled BEFORE the city-size skew, so a big-city club
stays the same multiple of its division's average whatever the country is worth. Found during
the step-8 threshold survey; see `docs/economy-threshold-review.md`.

**`SeasonInvestmentService` — the owner gifting their own money into a club, once a season.**
Modelled on `ClubFundingService`: same natural-key idempotency, same "the server debits the
account and the DEVICE credits the club" split, same exception type.

**THE SEASON COMES FROM `SeasonRecord` ROWS, NOT `club.currentSeason`**, and that is the decision
worth knowing. That column is device-mirrored — `SyncService::process()` overwrites it from the
payload — so a client could report season 50 and both raise its own ceiling (the ceiling grows
with the inflation index) and claim for seasons it never played. `SeasonRecordRepository::countByClub()
+ 1` is backend-owned: those rows are written only by `concludeSeason()`, one per `(club, season)`
behind `uq_season_record_club_season`, so a device claiming season 50 writes ONE record and moves
the count from n to n+1. Chosen over a new counter column because it needs no migration, no
second write path, and reuses a constraint that is already load-bearing.

Residual exposure, stated rather than hidden: a late retro-conclude for a genuinely missed season
also adds a row, so it opens one extra window — bounded at one per conclude that actually
archives a season.

**The replay check runs BEFORE the amount and ceiling checks**, deliberately: a retry after a
dropped response must succeed even if an operator has since lowered the ceiling, or re-tuning the
economy would turn a harmless retry into a permanent failure for a debit that already happened.

`creditClubPence` is an INSTRUCTION, not a report — the service never writes `club.balance`,
because the device overwrites it absolutely on every sync.

**`WageModelResolver` — what a generated player or staff member costs, and the only place that
answers it.** Replaced FOUR copies of the same arithmetic:
`WorldPackClubGenerationService::playerWageMultiplier()`,
`MarketPoolService::getWageMultiplier()`, `StaffGenerationService::getWageMultiplier()` and —
worst — `GenerateMarketDataCommand`, which had neither and used its own `random_int(10, 40)`,
ignoring both `contractValueRandMin/Max` (live: 2000/2800) and the tier multipliers entirely. A
player it created was priced roughly two orders of magnitude below an identical pool player. It
also left every scout it made on wage 0, which `BackfillScoutWagesCommand`'s zero-sentinel reads
as "never priced".

**`legacy` is a supported mode, not dead code**, and it must stay byte-identical. The old sites
did `(int) ($ability * $roll * $multiplier)` — a TRUNCATING cast on a float product — and that
is reproduced verbatim. The ROLL IS A PARAMETER because `random_int()` is a CSPRNG and cannot be
seeded: byte-identity can only mean "the same formula on the same draw", which is exactly what
`WageModelLegacyParityTest` asserts across every ability 0-100 against the pre-unification
expressions held independently in the test. **Those copies must never be refactored to call the
resolver** — the whole point is that they hold the old behaviour from outside.

Two oddities survived on purpose: the tier-walk's `<` is STRICT, so ability exactly 15 takes the
x6 band not x4; and an ability at or above the last `maxAbility` falls out of the loop onto the
last row via `end()`, because the live table has no null catch-all. Both priced every row in the
world.

**⚠️ What `wageScaleMicroPence` is calibrated AGAINST, and why a client can read it wrongly.**
`EconomyScaleResolver::wageScaleMicroPence()` solves
`round(playerBudget × WAGE_SCALE_UNIT / (weeks × sigma))`, where sigma is
`referenceSquadAbilitySum()` — the sum of `ability^k` over a reference squad whose members are
drawn evenly across **that tier's authored POTENTIAL band**
(`starter_config.league_ability_ranges`) and then mapped to the CURRENT ability the generator
would actually give them (`PlayerGenerationService::expectedCurrentAbility()`, 2026-11-19).
⚠️ **So the band is the squad's potentials, and the squad's abilities sit well below it** —
England tier 1's 40–90 band becomes members of 25.4 to 47.5, and tier 8's 2–7 becomes 1.0 to
4.2. The published scale is meaningful for abilities in the latter range, not the former: the
band is where these players will eventually be, which is why the app's own ladder is labelled
"eventual".

With `k = 2.5`, extrapolating outside the band is violent — `20^2.5 / 3^2.5` is about **115×**.
The app's debug wage table samples a fixed global ladder `[10, 20, 40, 60, 80, 95]` at every
tier, so every row it shows for tier 8 is off the end of the band and an "ability 20" player
reads £3,199.88/wk against a tier mean near £29.30. **The arithmetic is right on both sides and
`WAGE_SCALE_UNIT` is 1,000,000 in both** — it is the sample points that are wrong, which is an
app-side display fix. Worth knowing here because the figure looks like a backend authoring error
and is not: re-authoring `wageScaleMicroPence` to make that table look sane would break every
real squad the band actually produces.

**TWO POPULATIONS, TWO TREATMENTS** — ⚠️ **ONE POPULATION, ONE TREATMENT SINCE v11
(2026-11-18).** Nothing is priced at generation any more. Per-country rows — world-pack NPC
clubs and the founder's starter squad — are generated UNPRICED and the DEVICE prices them from
the published tier wage scale at init, so flipping the wage model, or re-authoring any figure
it reads, no longer needs a `WORLD_PACK_VERSION` bump at all. See `tribal-knowledge.md`'s
superseded-ruling block for the full account.

⚠️ **READ "ANY FIGURE IT READS" AS "ANY MONEY FIGURE IT READS" (noted 2026-11-20).** The claim
is about PRICE and it is still exactly true. It is not a general licence to re-author without a
bump: a pack is still a census, and a pack's census content is still frozen at build time. The
live case is **`pool_config.staff_ability_ranges`** (`a818a60b`) — authored config, read at
generation, baked into the pack, and `WORLD_PACK_VERSION` 13 → 14 is what delivered it to a
device at all. Ability is an input to a wage, so an authoring change there DOES need a rebuild
even though no amount is in the pack.

The ORIGINAL text, kept because the shared-pool half below is still live and still correct:
per-country rows are generated for a known country and tier, so they are priced at generation
and stored, which is why flipping the model needs a `WORLD_PACK_VERSION` bump. That population
is world-pack NPC clubs **and, since 2026-11-17, the founder's own starter squad**, which used
to be drawn from the pool and priced by neither mechanism — the last per-club gap.
Shared-pool rows are ONE row served to every country at every tier, so they are stored legacy
and priced at serve time, which is now **`Economy\ServeTimePlayerPricer`**: used by
`PlayerBrowseSerializer` (`/api/scout/search`, `/api/players/foreign`) and by
`/api/players/youth`, plus `MarketDataService` for staff and scouts (country factor only, since
a scout's pay comes from bands the model has no opinion about). **The rule was extracted into
its own class because living inside `PlayerBrowseSerializer` meant it reached only the endpoints
that happened to use that serializer** — `/api/players/youth` serializes through
`PlayerSnapshotSerializer` and so served the stored legacy figure, outside the economy and
named by nothing. **The pricing is deliberately NOT in `PlayerSnapshotSerializer`**, which
`WorldPackSnapshotBuilder` also delegates to: re-pricing there would change cached pack content
on every read with no version bump.

**Under `legacy`, staff pay gained a tier ladder on 2026-11-17, and the reason is the defect
it fixes.** The role bands are single absolutes, so they can only be right at ONE tier — while
a legacy PLAYER's wage scales with ability and ability is per-tier. A tier-8 club was therefore
paying ~£1,000/wk in staff against ~£165/wk for its entire squad. `staffWeeklyPence()` now
scales the band by `TierBandScaleResolver` before drawing from it, with a floor
(`economyStaffTierFloorPence`, £5/wk) so the bottom of the coach band does not land near
£1.38/wk and read as broken. Measured on EN after the change: staff average £1,116/wk at tier 1,
£240 at tier 4, £18.88 at tier 8 — and a founder's starter staff now total £233/wk against
£4,852/wk of players, where they were six times the squad.

**The scaling is applied to the BAND, deliberately, not inside `legacyStaffPence()`.** That
method is pinned byte-for-byte by `WageModelLegacyParityTest`, which passes a base straight in;
scaling beforehand leaves the pinned arithmetic untouched and that test passes unmodified.
Moving it inside is the refactor that file's docblock forbids. `economyStaffTierScalingEnabled`
is the kill switch and ships **ON** — unusually for this repo, because the unscaled behaviour is
agreed to be wrong rather than merely untuned, and because the figure is baked into cached packs
so it has to be reversible.

Staff pay under `turnover` reuses `GameConfig::$economyStaffRoleBandsPence` for BOTH jobs — the
midpoint is the role's weight, the spread is how ability moves pay within the role — scaled so
the tier's reference complement (the counts in `npcSquadConfig`) costs the configured staff
share. Reusing the band is what avoids asking an operator to re-tune five hand-tuned roles
against a knob that did not exist.

**`averageFirstTeamWagePence()` is the single definition three things must agree on**: the youth
scholarship ladder, the scholarship cap, and the gate command's inversion check. They disagreed
once — the gate priced its table through `turnover` but asked for the scholarship under the LIVE
model, so with the model on `legacy` it compared a flat £250 against turnover wages and raised
two problems **no authoring action could clear** (16 under `legacy`, 14 under `turnover`, the diff
being exactly those two lines). A gate that cannot reach zero blocks the flip forever.
`youthScholarshipPenceUnder()` takes the model as an argument for that reason, with
`youthScholarshipPence()` delegating so the cap keeps one implementation. Found by RUNNING the
gate against real data, not by reading it.

**The scholarship itself is an anchored ladder, not a flat figure.** `clamp(anchor x
averageWage(tier) / averageWage(1), floor, capBp x averageWage(tier))`, where only tier 1 is
authored and both new columns default to 0 (= off, the old flat-plus-cap behaviour). Scaling by
`S_tier` instead was modelled and rejected: it carries 1.72x of spread against the wage ladder's
1,047x, so a £1,500 anchor would put a tier-8 scholar on £873 against an average professional's
£127. Floor before cap, because the floor is a preference and the cap is the invariant.

⚠️ **THE ANCHOR AND THE FLOOR ARE COUNTRY-SCALED SINCE `c11c7f2d` (2026-11-20), AND BEFORE THAT
THE LADDER WAS COUNTRY-BLIND BY CONSTRUCTION — not by omission.** Both columns are absolute
pence, and the tier's share is `anchor × avg(tier) / avg(tier 1)`, so a country factor applied to
the wages **cancels in that ratio**: Scotland paid England's scholarship at every tier, measured
live at 150000 on both. `youthScholarshipPenceUnder()` now multiplies both the anchor and the
floor by `countryFactorBp($country)` before the clamp. An authored anchor is floored at 1p so it
can never scale into reading as unauthored (0 means *no anchor*, which takes the flat branch).
England's factor is 10000: a no-op there.

**`app:economy:wage-table` is the gate, not a debugging aid.** It reads the live config rows and
exits non-zero on NINE checks. (⚠️ This sentence read SIX while the command already had eight;
corrected to nine when check 9 was added, 2026-11-19.) Check 6 was the only guard on **`league.tv_deal`,
the one money figure the country factor never reaches** — it was a stored absolute an operator
types in, so a factored country would pay a fifth of the wages and bank full baseline TV. Check 3
cannot see it (TV at 5x its intended share still passes a 100%-of-turnover bound), so check 6
compared against the BASELINE country's own figure times the factor and reported what to author.
Needed `EconomyScaleResolver::baselineCountryCode()`, since comparing against the base year needs
the code rather than just the factor.

🔴 **CHECK 6 NOW MEANS THE OPPOSITE OF WHAT IT MEANT, AS OF `c11c7f2d` (2026-11-20), AND THE
PARAGRAPH ABOVE IS KEPT ONLY AS THE HISTORY THAT EXPLAINS ITS NAME.** TV scales at resolution
now (`LeagueSizeResolver::tvPoolPenceFor()`), so a hand-authored pre-scaled per-country table —
exactly what the old check told an operator to go and write — **would be scaled a second time.**
The check is reversed: it reports a FACTORED country whose authored pool differs from the
baseline's, which is the mis-authoring rather than the fix. `EconomyTvCountryScalingGuardTest`
went 8 tests to 7 on that reversal. ⚠️ **Nothing here says "the one money figure the country
factor never reaches" any more** — after `c11c7f2d` there is no such figure among TV, prize,
position pot, parachute or the youth scholarship; what is left unscaled is facilities, upkeep and
ground cost, deliberately and by the owner's ruling (*"leave facilities for now"*), with the known
consequence that Scottish clubs read insolvent.

**Check 9 (added 2026-11-19) is the only thing that compares the AUTHORED division size against
the clubs that actually exist**, and it exists because that is the one weak point of authoring
the size: regenerate a tier at 20 clubs against `slots = 16` and the world pays 16-club money to
a 20-club division with no error, no warning and no log line. ⚠️ **REWRITTEN 2026-11-19 (A23),
because the owner retired `league.slots` and that comparison lost its content** — count 1 IS
count 2 now, by construction. The method's docblock quotes the overruled prohibition verbatim
rather than deleting it (*"it must never be 'fixed' by making `sizeOf()` prefer the row count"*),
so a reader who arrives at a disagreement can see which argument the code is making. What it
compares instead: a **stale world pack** against the NPC rows (FAILS — now the only way left to
show a player a wrong divisor, and MORE likely than before, because the divisor follows the rows
instantly while the pack does not); a **stale `league.tv_deal` column** against the share every
serve path derives (WARNS — no player reads the column, four admin surfaces do, so the back
office and a device would disagree); a **pooled tier with no NPC rows at all** (WARNS — the size
resolves to 0 and every serve path falls back to the stored column); and an **unreserved deepest
tier** (WARNS — the one size the rows alone cannot corroborate, see below). The table prints
either way, because on an agreeing box an empty finding list is indistinguishable from a check
that never ran, and it carries a `slots (unread)` column so an older export can be reconciled
against a running box. ⚠️ **It still never writes — not `slots`, not `tv_deal`** — which is the
half of the old prohibition that survives the ruling, and both halves are pinned by
`EconomyDerivedSizeDriftTest` (renamed from `EconomyAuthoredSizeDriftTest` in the same change).

The other five are (S_tier monotonic; no cross-tier ability inversion; TV a sane
fraction of turnover; the squad bill matching its own definition). Check 4 earned its place
immediately by catching the reference squad being summed over continuous abilities when
`Player::$currentAbility` is an int — 2.5% out on England's narrow tier-8 band, invisible on a
wide one. ⚠️ **It no longer builds the squad itself** (2026-11-19): it was a second statement of
what a reference squad is, which stopped being survivable once the squad became the band mapped
through the generator's maturation curve, so it reads
`EconomyScaleResolver::referenceSquadAbilities()`. Checks 1 and 2 (S_tier monotonic, no
cross-tier inversion) now FAIL at England tiers 4, 7 and 8 — a real consequence of the
recalibration, not a regression; see
`docs/economy-loose-ends/a10-wage-scale-report.md`.

**`LeagueSizeResolver` — the TV pool's divisor, and the one place a league's size is
answered.** Read its docblock before writing anything that asks "how many clubs are in this
league", because the obvious query is wrong: **a `League` row is a template shared by every
save** in its country and tier, and England tier 8 had 147 real player clubs pointing at one row
on 2026-11-12. The table a player sees is assembled on their device.

⚠️ **THE SIZE IS DERIVED, AND `league.slots` IS NO LONGER READ — owner ruling, 2026-11-19
(A23): *"retire slots"*,** following *"there should be no wiring around the amount of clubs, the
finances should be dynamic."* `sizeOf()` is NPC rows, plus one at the country's deepest division,
and **0 for a tier with no rows at all** so `derivedTvDealPence()` can refuse rather than publish
a whole pool as one club's share.

This section used to say the opposite, and the overruled argument is worth keeping because its
cost was accepted rather than refuted: a derived divisor moves whenever an operator clicks
Generate, silently re-pricing a tier's TV money for every shipped build. **What makes that cost
smaller than it reads:** every path that serves a device already computes the share at read time
through `derivedTvDealPence()` and never touches the stored column — `SyncService:834`,
`InitializeController:251`, `LeagueService:306`, `LeagueImportExportService:66` — so the divisor
was already dynamic on the wire and only the number it divided BY was authored. The `tv_deal`
column survives as a cache that four admin surfaces read, and check 9 now watches it for exactly
that staleness. **And the drift it was protecting against was live anyway:** Scotland authored 14
at every tier against 12 NPC rows, so the shares a Scottish division credited itself fell
£86,600,000.36 a season short of the pools authored for it, against £0.00 in England.

**Measured blast radius** (world export 2026-11-19, 200 leagues / 3,175 clubs / 25 countries):
**24 of 25 countries are byte-identical** — every one reserves a place at its deepest tier, so the
derivation reproduces the authored figure exactly. Only **SC** moves, 14 → 12 at all eight tiers.

⚠️ **The `+1` at the deepest tier is UNCONDITIONAL, and that is now deliberate rather than a
latent defect.** The player's own club is in that division whether or not the generator left a
gap, so the table it fields is `rows + 1` either way — which is also what the device assembles
(the pack's clubs plus its own). The migration's detection rule (`rows + 1` only when the deepest
tier holds one fewer row than the tier above) was right for deciding what to AUTHOR and is the
wrong rule for a participant count, so check 9 keeps the detection and reports it as a SHAPE note
instead of correcting anything. ⚠️ No country in the 2026-11-19 export is in the unreserved
shape; the earlier claim that CA, JP, NG, PL, US and SC held a uniform count was measured on
2026-11-12 and the caches have since been rebuilt.

⚠️ **`league.slots` is NOT dropped.** The column stays in place, unread and unwritten — the
admin form shows the derived size read-only and the world import no longer restores it (nor does
the export emit it; it is on `worldEntityProvider()`'s exclusion list). It holds whatever it last
held, which check 9 prints beside the live figure.

⚠️ **AND THE POOL IT DIVIDES IS THE SCALED POOL, NOT THE AUTHORED ONE, SINCE `c11c7f2d`
(2026-11-20).** Two methods joined the class on the owner's *"everything should scale"* ruling:

- **`tvPoolPenceFor(League)`** — the authored `tvPoolPence` times `countryFactorBp(country)`, one
  `intdiv` on the exact product. ⚠️ **Publish THIS, never `getTvPoolPence()`**, wherever a device
  or a preview reads the pool: the invariant `pool ÷ clubs == tvDeal` holds only while both sides
  are the same figure, and `derivedTvDealPence()` now divides this.
- **`tvDealFor(League)`** — the derived share when a pool is authored, else the legacy
  directly-authored per-club `tvDeal` scaled, else null. No live league takes the legacy branch
  (all 196 carry a pool); it is scaled so that no path leaves a TV figure country-blind. When a
  pool IS authored but the table is empty (mid-bootstrap, `sizeOf` = 0) the stored column is the
  cache `syncTvDeal()` wrote from the already-scaled derivation, so it is returned as it stands
  rather than scaled twice.

**The admin league editor and the league export keep the RAW authored pool deliberately** — they
are the authoring surface and must round-trip — and the TIER DEFAULTS screen still authors one
country-blind figure per tier. ⚠️ **A `league.tv_deal` cache written BEFORE this change holds the
UNSCALED derivation for a factored country**, so the gate's cache check (check 9) will flag SC
rows until they are re-saved; no device reads that column while a pool exists.
`EconomyScaleResolver` is constructor-optional on this class ONLY so the many two-argument
fixtures keep compiling — the container always supplies it, and null means parity.

`derivedTvDealPence()` returns **null** for a league with no pool (every league, until somebody
authors one) and also for a pooled league with no resolvable size — rather than dividing by a
clamped 1 and publishing a whole pool as one club's share. `syncTvDeal()` is the only write path
onto `tvDeal` when a pool exists, so the two columns cannot disagree about arithmetic. Memoised
per country per request, with `forget()` for the bootstrap case that creates leagues, fills them,
and only then has a real size.

**`EconomyConfigPublisher` — the economy blocks the client reads, built once for three
surfaces.** The economy reaches the app through the sync `gameConfig` block, `GET
/api/game-config` and (for the country-agnostic half) the public `GET /api/starter-config`. The
sync block is a **ternary with two hand-written branches**, and the hard rule is that both carry
an identical key set.

Three hand-maintained copies of a six-key block is a drift machine, and the drift is silent in
the worst direction: a key on one branch and not the other only shows up in the no-config case,
which is unreachable in practice (`getConfig()` creates the row) and therefore never exercised.
So the block is built here and spread into all three with `...`.

**The fallback is `new GameConfig()`, not restated literals.** `clientBlock()` takes a nullable
config and falls back to a fresh entity, so the defaults ARE the column defaults by
construction. That is the `youthScholarshipWagePence` lesson commented in `SyncService`: the
client guards with `?? fallback` rather than falsiness, so a restated `0` sails past it and
silently becomes the live value.

**What the app gets.** `economyTierBaseline` carries resolved absolutes for one country — turnover
and wage scale per tier — and, since `eb31662` (2026-11-22), **`countryFactorBp`**: the country's
factor normalised against England (10000; 10000 on a no-country read). ⚠️ Every published figure
already carries it; the app applies it only to money it prices from its own flat ladders (NPC
starting balances and the like, `countryScale.ts`), never to a published row.
`resolvable: false` distinguishes "the operator has not authored this tier" from "this tier is
worth nothing", which a bare `0` cannot express, and the first is the shipped state.

**⚠️ `wageModel` is not one switch on the client — it is three (confirmed on device,
2026-11-16).** The app has no admin surface for a standalone boolean, so it DERIVES two further
flags from this one published value, each with `config.X ?? (baseline?.wageModel === 'turnover')`:

| app flag | where | what publishing `turnover` turns on |
|---|---|---|
| `incomeAnchoredWages` | `economyConfig.ts` | A club's wage scale follows its own income, not the tier's authored figure — a bounded 25-50% premium over the authored rate |
| `ticketPriceElasticity` | `matchdayIncome.ts` | Attendance responds to how far a club's ticket price sits from the advised one |

Both are **absent** from the live export and both therefore resolve **TRUE**, because
`economyTierBaseline.wageModel` is `turnover`. The app's own `game-mechanics.md` recorded the
opposite for a while ("an absent key resolves false") and read its release gate's two arms the
wrong way round as a result. **Publishing `wageModel` changes three behaviours, not one**; if a
standalone key is ever added for either flag, an explicit value wins over the derivation.

**⚠️ `tiers[].ticketPricePence` now sets shirt income as well as gate income (app change,
2026-11-16).** The app prices a shirt at `ticketPricePence × SHIRT_TO_TICKET_RATIO` (0.5625),
replacing a flat £45 compiled into the client for every division in the world. So **re-authoring
a division's ticket price now moves two revenue lines**, and the ratio is set so tier 1 is
unchanged at £45 (£80 × 0.5625). A published `0` still means "unauthored" and falls back to the
old flat figure, so an unauthored backend is byte-identical as before. Nothing is published for
shirts; the backend authors one ladder and the client derives the other.

`?country=` on `/api/game-config` is **optional and absent means parity** — that endpoint is
`PUBLIC_ACCESS`, so unlike sync there is no club to resolve a country from. An empty code
resolves at parity without a second code path, because `findByCode('')` finds nothing.

Guarded by `tests/Service/SyncServiceGameConfigParityTest.php`, which parses `SyncService`'s own
source to compare the two branches (asserting **order** as well as membership, since same-members
different-order is the signature of somebody patching one branch to match the other) and proves
neither restates a key the builder spreads in. Verified to fail on injected drift.
See `docs/api/economy-config.md`.

## Location & land economy (`App\Service\Location`, added 2026-11-03)

- **`Haversine`** — great-circle distance in PHP *and* as a SQL fragment, in one file so
  the two cannot drift. There is **no PostGIS** (`postgres:16-alpine` in both compose
  files), so rival ranking is a bounding-box prefilter against `idx_location_lat_lng`
  plus this expression in `ORDER BY`. The `acos()` argument is clamped in both forms:
  floating point can push the dot product outside [-1, 1] for identical points, which is
  a domain error in Postgres and `NAN` in PHP.
- **`LocationCatalogueService`** — the read side of the `location` table for world
  generation, returning **exactly** the array shape `NpcClubGenerationService` always
  consumed. Process-scoped memo (`private array $byCountry`), explicit column projection
  via `getArrayResult()`. **Deliberately not a cache pool**: the data is admin-mutable
  and a stale entry would generate clubs in retired towns. Holds the single
  `PLACEHOLDER_PLACES` const that used to be inlined twice in the generator.
- **`LocationClassificationService`** — the BIG/MEDIUM/SMALL banding (top 20% / bottom
  50%, capital forced BIG), moved verbatim out of
  `NpcClubGenerationService::classifyPlaces()`, which now delegates to it so its existing
  tests prove the move changed nothing. `reclassifyCountry()` persists the result.
  **Returns the distribution, not the number of rows changed** — those differ, and the
  difference is misleading because `city_size` defaults to SMALL on a new entity.
- **`CountryReadinessService`** — seven checks gating a country going Live: eight league
  tiers, `StarterConfig::$leagueAbilityRanges`, club-naming content, ≥1 location, ≥1
  plot, nothing outstanding in enrichment, and every active location actually priceable.
  Reuses the existing league/config machinery rather than inventing a parallel one, and
  keeps `isGenerationCapable()` / `enabledCountries` distinct as
  `docs/world-generation/adding-a-country.md` insists.
- **`LocationRivalService`** — directional nearest-four within 25 miles. **Re-runnable by
  design**: coordinates arrive one location at a time, and a newly placed town changes
  its NEIGHBOURS' nearest four too, so enrichment nulls `rivals_computed_at` across a
  radius and `--stale-only` picks those up. Until a country is fully enriched its rival
  sets are provisional, which is invisible because `CountryProfile.status` gates the
  country out of the API.
- **`StadiumEstimateService`** — build price from population → plausible capacity → cost,
  plus the site's land value. **Real-world construction rates (~£1,500/seat), so London
  is ~£135M**, and there is deliberately **no affordability ceiling**: the gap between
  price and balance is the progression, since funding a flagship city is meant to take
  ten to fifteen clubs. Deterministic, because a hold freezes a quote. Estimates are
  superseded, never deleted.
- **`PlotHoldService`** — acquire/release. Does **no check-then-insert**: both racing
  callers attempt the insert and the partial unique lets one through, then
  `explainConflict()` works out *why* the loser lost, because "someone else is holding
  this" and "you already hold a plot" mean different things to a player.
- **`PlotClaimService`** — the claim transaction, in this order: `SELECT ... FOR UPDATE`
  on the hold (the serialisation point for a double-tapped CLAIM), validate, check
  credit, insert the claim `ON CONFLICT DO NOTHING`, consume the hold, then charge.
  **Charged last, so losing the race costs the player nothing.** Pays from
  `UserLedgerService::append()`, never `club.balance`.
- **`Enrichment\*`** — `LocationEnricherInterface` (provider-agnostic; the choice is
  deliberately open), `UnconfiguredLocationEnricher` (the wired default, which **refuses
  loudly** — the missing-`FIREBASE_SERVICE_ACCOUNT_JSON` lesson),
  `EnrichmentValidator` (per-FIELD accept/reject against the country bbox and value
  bands; a partial answer keeps its good half and lands NEEDS_REVIEW),
  `LocationEnrichmentService` (the lease, the dispatch, the write-back),
  `LocationEnrichmentOrchestrator` (the three admin triggers, with a stacked-sweep guard
  copying `StarterPoolAuditService`'s undrained-queue count).
- **`Location\LocationDeletionService`** (2026-11-22) — deletes failed / needs-review towns from
  the review queue, but only those nothing real depends on: a plot claim, a user club's home town,
  a placed NPC club or a live plot hold keeps the town, and the flash says why. Unclaimed plots,
  spent holds, attempts, estimates and rival rows go with it; neighbours that named it as a rival
  are marked stale and the country is re-banded.
- **`Admin\NationalityPoolCounts`** also backs the pool generators' **ENABLED COUNTRIES** quick
  select (2026-11-22): every nationality whose country profile is LIVE, read from the same status
  `liveCountryCodes()` uses.
- **`CountryEnrichment\*`** — the same seven-file shape one level up, for the COUNTRY row:
  `CountryProfileEnricherInterface`, `ClaudeCountryProfileEnricher`, `Unconfigured…`, a
  factory on the same `LOCATION_ENRICHER_*` trio, `CountryProfileValidator`,
  `CountryProfileEnrichmentService`. **Synchronous, and that is the whole design decision** —
  one call for a dozen short scalars, so a queue would cost a transport, a handler, a consumer
  and a poll to make a two-second call feel slower.
  **The check worth knowing about is in the validator**: a proposed bounding box that excludes
  towns already placed in that country is refused outright and the rejection names the extent
  those towns span, because those coordinates have already been through `EnrichmentValidator`
  and a review pass. It gets stronger the more of a country is enriched.
  `EnrichmentValidator::isUsableBbox()` was made public static so both validators share one
  definition of a usable box.
- **`CountryContent\CountryNamingContentProvider`** — an operator's naming content if there is
  one, `CountryContentRegistry`'s const otherwise. **The registry is not replaced and nothing
  is removed from it**: its statics stay static (`worldRegion()` and `capitalAliases()` are
  called from enum methods with no container) and `CountryContentRegistry::missingCategories()`
  keeps its exact behaviour, `places` included — which is what leaves `CountryContentRegistryTest`
  and `PolandContentTest` untouched. The provider's own `missingCategories()` never reports
  `places` and is what `CountryReadinessService` now asks. No memoisation: `findByCode()` is a
  PK `find()`, so the identity map already serves it, and a second cache could only go stale
  against the admin's own save.
- **`CountryContent\NamingContentValidator`** / **`NamingContentService`** /
  **`CountryContent\Suggestion\*`** — the write half and the one-call-per-country AI
  suggester. The strictness is all in one place and for one reason: a stadium format is handed
  to `sprintf()`, which THROWS in PHP 8, so an operator-typed percent sign would otherwise be a
  fatal inside club generation a long way from the form. Four rules guard it, the last of which
  simply runs the template. `NpcClubGenerationService::generateStadiumName()` wraps its
  `sprintf` as a second line of defence.
- **`CountryContent\NamePoolRegistry`** / **`NamePoolProvider`** / **`NamePoolValidator`** /
  **`NamePoolService`** / **`CountryContent\Suggestion\*NamePool*`** — the same
  override-else-registry shape for the two **person**-name lists, with three differences that
  matter. **(1) It memoises, and the sibling provider's reasoning for not doing so is false
  here**: `MarketPoolService` calls `$em->clear()` every fifty players (ORM 3's `clear()` is
  `clear(): void`, so the `Player::class` argument is discarded — a full identity-map clear),
  so Doctrine serves nothing, and a 71-country warm reads these ~116,000 times. The memo is a
  **process-scoped instance field** (not `static`, which would leak between tests; not PSR-6,
  which buys nothing once 116,000 reads collapse to ≤71 and turns a one-second staleness
  window into an indefinite one). `forget()` exists for one caller: the admin handler that
  saves and re-renders in the same request. **(2) The validator is separate from
  `NamingContentValidator` and must stay so** — target 150, floor 10, ceiling 400, and the
  dedupe is `mb_strtolower(trim())` and **never** `ClubNameNormalizer::normalize()`, which
  strips diacritics and would collide `Güneş`/`Gunes` and `Łukasz`/`Lukasz`. Accent-insensitive
  collision is right for club names and silently destructive for people's. **(3) The AI asks
  one list per call and only for the shortfall**, names already held sent as exclusions, driven
  by `BMC.runJobs` rather than Messenger — a list of bare strings is an order of magnitude
  smaller than the town pull's 300 objects, which is the only reason that one needed a queue.
  Revisit if the target passes ~300 per list. CLI twin: `app:names:top-up`.
- **`StarterAbilityRangeService`** — `app:country:bootstrap` step 3, lifted out so the admin
  button and the command cannot drift. It also forced a fix on the Starter config screen: that
  form's grid is built from countries that already have `League` rows, and its save wrote the
  whole `league_ability_ranges` column, so **every unrendered country's band was being deleted
  on any save** — including the one this button exists to create. The save now merges.

**Sixth Messenger transport, `enrichment`.** Its own queue for the reason every transport
below `async` has its own: an "enrich all remaining" sweep queues one message per town —
865 on a full pass — each making an external API call of unpredictable latency, and it
must not get in front of `competition` (latency-sensitive against wall-clock time) or
push notifications. It is also the only queue whose work costs money per message.
Drained by `docker/enrichment-consume.sh`; `in-memory://` in tests.

**`UserLedgerService::append()`** is new and is the single writer for every
backend-originated ledger entry. It takes a **per-user advisory lock**
(`pg_advisory_xact_lock`), because `getCurrentBalance()` is an unlocked read and two
concurrent writers would fork the before/after chain — survivable while sync was the only
writer (the device serialises per club), not survivable once a player can tap "buy"
twice. Idempotent on `(sourceKind, sourceRef, type)`, and it refuses a positive debit.

## Club buyouts (`App\Service\Club`, added 2026-11-14)

An admin picks a user's club, is shown what it is worth, adjusts the figure, and authorises a
buyout. The owner is credited and the club is then **destroyed**. Built queue-first so the
go-live batch is the same code path, not a second implementation.

- **`ClubSaleValuationService`** (`clubsale-v1`) — what we OFFER for a club.
  `base = balance + facilities + land + stadium`, then
  `estimate = round(base x (1 + repFactor) x GENEROSITY_MULTIPLIER)`.

  **It is deliberately NOT `ClubValuationService` (`club-v1`), and must not be merged with
  it.** That one answers "what is this club worth" for a plot release and answers it
  conservatively; this answers "what do we pay to thank someone for the club they built" and
  the honest answer is an over-estimate. A sell-back paying this figure would make churning
  plots profitable. It reuses `club-v1`'s `breakdown()` for the balance and facility terms
  rather than re-deriving them, and nests that output whole under `club` so a reader can tell
  which model produced which term.

  **Reputation is an UPLIFT, not a price per point.** Nothing in this codebase prices a
  reputation point in money — `club-v1` excludes it explicitly — so a flat pence-per-point
  would be an invented constant applied to an unbounded `bigint`. As a share of what the club
  otherwise holds it scales with the club, and `REPUTATION_UPLIFT_CAP` (0.50) stops a
  device-reported outlier becoming a payout.

  **Land has four bases, in descending confidence**, recorded by name in the working:
  `active_claim` (the plot's own price) → `home_location` → `name_match` → `unmatched`.
  `Club::$homeLocation` is NULLABLE and expected to stay so, so "no link" is the COMMON case
  here, not an edge one: the clubs this feature rewards are mostly the ones founded before
  the land economy. `name_match` and `unmatched` are flagged in the UI, because the land term
  can be the largest one. Land is taken at **100%**, and stadium at 100% of what was paid —
  not `PlotSellBackService`'s 0.9/0.5, which exist to make churning cost something.

- **`TownNameMatcher`** — extracted from `NpcClubLocationLinker`'s private `matchTown()` for
  the basis above. The linker's own docblock refuses a SQL reimplementation of these rules; a
  second PHP copy would be the same mistake with a shorter fuse. A player club is a weaker
  case than an NPC one (a player typed the name), so a hit is evidence, not proof.
  `NpcClubLocationLinkerTest` is the parity guard and passes unchanged.

- **`ClubSaleService`** — `execute(ClubSale)`: credit, scrub, mark completed.
  **Credit first, scrub second, and NOT in one transaction together** — the same reasoning
  `PlotSellBackService::execute()` documents for the same pair. A crash after the credit
  leaves a paid player who still has their club: visible, and the retry pays nothing further
  because the credit is idempotent on `('club_sale', saleId, CLUB_SALE)`. A scrub that ran
  first and then crashed leaves nothing to recompute a payout from. So the recoverable failure
  is the one we choose to have. The credit is attributed to `club: null`, like the sell-back
  credit, so it outlives the club.

  Zero is allowed and writes no ledger row (an operator clearing a worthless club should not
  put a £0 entry in somebody's visible history). A negative figure is refused — `CLUB_SALE` is
  absent from `isDebit()`, so `append()` would otherwise happily write a debit dressed as a
  reward. **A buyout is not reversible**: correct a mistake with a `REVERSAL` entry, never by
  re-running the row.

- **`ClubScrubService`** — deletes one club and everything pointing at it, in one transaction,
  while the owner survives. **That survival is the whole difference from
  `AccountDeletionService`**, which can let `user_ledger.user_id`'s CASCADE take the money
  history with it.

  **Step 1 is `PlotClaimRepository::releaseActiveForClubs()` and is not optional.**
  `plot_claim.club_id` is SET NULL, so a club delete does not block on a claim — it leaves one
  active with a NULL club, and because `uq_plot_claim_active_plot` keys on `plot_id` alone that
  plot is then **permanently unbuyable**. That repository method existed with no production
  caller until this service; it is also why `DeleteAdminController`'s club delete could strand
  a plot, which is fixed by pointing that route at this service.

  It shares `AccountDeletionService::BLOCKING_CLUB_DEPENDENTS` (now public) rather than
  restating the table list — one record of which FKs block a club delete, for two paths.

  **`user_ledger` rows are DETACHED, never deleted** (the FK does it; no statement needed).
  Deleting a club's entries rolls the owner's balance backwards, because the balance is a
  chain of before/after snapshots — a defect this codebase has shipped once already.

  **One thing is deleted here that the account path retains, by explicit instruction**, with an
  accepted cost: `leaderboard_period_archive_entry` rows (settled boards get ranks that skip a
  number).

  **`competition_entrant` rows go only from REGISTERING and CANCELLED competitions.** Under way,
  the entry stays club-less and forfeits its next tie. COMPLETED, it stays because the final's
  `winner_entrant_id` is SET NULL: deleting the champion's entry left a finished cup with no
  champion, which dropped it from the Hall of Fame and the website (REACT-NATIVE-2D).

  `Player`, `Staff`, `Agent` and `Scout` carry **no `club_id`** — they are pool entities and
  nothing here touches them. `DeleteAdminController`'s old comment claiming otherwise was
  wrong.

- **`App\Service\Admin\MoneyInput::toPence()`** — extracted from
  `LeagueAdminController::parseMoneyToPence()`, which now delegates. Holds two shipped money
  defects' fixes: thousands separators survive (a bare `(int)` cast stopped at the comma and
  stored £10 for "1,000") and decimal pounds survive (`((int) $digits) * 100` truncated
  "1000.50" to £1,000). **Garbage returns null, not 0** — callers must say which they mean;
  the buyout refuses the submission, because a payout of nothing arrived at by mistyping is
  not one anyone authorised.

**Tenth Messenger transport, `clubsale`.** Separated from every other queue on **blast
radius**, not throughput — it is the only one whose messages credit real money and then
irreversibly delete player data. Two operational properties follow: a stuck buyout appears
alone in `messenger:failed:show`, and commenting out its crontab line pauses exactly the
destructive work and nothing else, which is the control an operator wants mid-batch at
go-live. `--limit` is low to bound damage, so a defect found on sale five is a five-club
problem. Drained by `docker/clubsale-consume.sh`; `in-memory://` in tests (NOT `sync://` —
running the real handler in-process would delete a club as a side effect of asserting that a
button posted). `SellClubMessage` carries only the `club_sale` id.

**Batch path:** `app:clubs:sell-batch` (`SellClubsBatchCommand`) — `--club`, `--user`,
`--all`, `--limit`, `--require-plot`, `--dry-run`. It QUEUES, like
`CompetitionResolveRoundsCommand`. It pays the estimate **unreviewed**, which is the real
difference from the overlay, so `--require-plot` exists for an operator who would rather
handle inferred-town clubs by hand. Spoof clubs are refused even when named explicitly.
