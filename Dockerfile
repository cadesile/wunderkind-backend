# PHP is pinned to an exact patch release, not the floating `8.5` tag, so a rebuild
# can never silently land on a different (or older, from a cached base) PHP than the
# one this image was verified against. 8.5.12 carries the 2026-10-21 security fixes
# for GHSA-w8hw-w9fx-j79w / GHSA-6wmf-4rv5-p3rp (Core: state corruption via bailout).
# Bump this deliberately when a new patch ships; `.lando.yml` tracks the same branch.
FROM php:8.5.12-fpm-alpine

# Install system dependencies. nodejs runs resources/share-image/render.mjs, which draws
# the club and owner pages' link-preview pictures; there is no npm step.
RUN apk add --no-cache \
    nginx \
    postgresql-dev \
    libpq \
    icu-dev \
    oniguruma-dev \
    supervisor \
    su-exec \
    nodejs \
    && docker-php-ext-install \
        pdo \
        pdo_pgsql \
        pgsql \
        intl

# opcache is NOT in the list above, and must not be added back. PHP 8.5 compiles Zend
# OPcache in statically — `php -m` already lists it on the bare base image — so
# `docker-php-ext-install opcache` builds zero modules and the whole RUN step dies with
# `cp: can't stat 'modules/*': No such file or directory`. That is what broke the first
# 8.5 build. It stays enabled regardless: `opcache.enable` defaults to On for FPM
# (`opcache.enable_cli` stays Off, as before).

# Install Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY . .

RUN composer install --no-dev --optimize-autoloader --no-interaction --no-scripts

COPY docker/nginx.conf /etc/nginx/nginx.conf
# zz- prefix so it sorts last in conf.d and wins over the base image's own ini files.
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-hardening.ini
# Pool sizing — overrides the image's pm.max_children = 5. See the file's own header.
COPY docker/www.conf /usr/local/etc/php-fpm.d/zz-pool.conf
COPY docker/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY docker/jwt-entrypoint.sh /usr/local/bin/jwt-entrypoint.sh
COPY docker/leaderboards-generate.sh /usr/local/bin/leaderboards-generate.sh
COPY docker/post-community-stat.sh /usr/local/bin/post-community-stat.sh
COPY docker/post-community-stat-tick.sh /usr/local/bin/post-community-stat-tick.sh
COPY docker/telemetry-generate.sh /usr/local/bin/telemetry-generate.sh
COPY docker/spotlight-generate.sh /usr/local/bin/spotlight-generate.sh
COPY docker/reputation-decay.sh /usr/local/bin/reputation-decay.sh
COPY docker/competition-provision-instances.sh /usr/local/bin/competition-provision-instances.sh
COPY docker/competition-draw-rounds.sh /usr/local/bin/competition-draw-rounds.sh
COPY docker/competition-resolve-rounds.sh /usr/local/bin/competition-resolve-rounds.sh
COPY docker/competition-send-round-reminders.sh /usr/local/bin/competition-send-round-reminders.sh
COPY docker/competition-auto-fill-spoof-entrants.sh /usr/local/bin/competition-auto-fill-spoof-entrants.sh
COPY docker/messenger-consume.sh /usr/local/bin/messenger-consume.sh
COPY docker/worldpack-consume.sh /usr/local/bin/worldpack-consume.sh
COPY docker/worldpackset-consume.sh /usr/local/bin/worldpackset-consume.sh
COPY docker/worldpack-maintain.sh /usr/local/bin/worldpack-maintain.sh
COPY docker/pool-consume.sh /usr/local/bin/pool-consume.sh
COPY docker/competition-consume.sh /usr/local/bin/competition-consume.sh
COPY docker/competition-health.sh /usr/local/bin/competition-health.sh
COPY docker/starter-pool-audit.sh /usr/local/bin/starter-pool-audit.sh
COPY docker/leaderboards-close-periods.sh /usr/local/bin/leaderboards-close-periods.sh
COPY docker/enrichment-consume.sh /usr/local/bin/enrichment-consume.sh
COPY docker/suggestion-consume.sh /usr/local/bin/suggestion-consume.sh
COPY docker/clubsale-consume.sh /usr/local/bin/clubsale-consume.sh
COPY docker/exchange-close.sh /usr/local/bin/exchange-close.sh
COPY docker/plots-dormancy-warn.sh /usr/local/bin/plots-dormancy-warn.sh
COPY docker/plots-dormancy-reclaim.sh /usr/local/bin/plots-dormancy-reclaim.sh
COPY docker/npc-seat-plots.sh /usr/local/bin/npc-seat-plots.sh
COPY docker/clubs-purge-liquidated.sh /usr/local/bin/clubs-purge-liquidated.sh
COPY docker/users-prune-inactive.sh /usr/local/bin/users-prune-inactive.sh
COPY docker/cloud-saves-sweep.sh /usr/local/bin/cloud-saves-sweep.sh
COPY docker/friendly-resolve-matches.sh /usr/local/bin/friendly-resolve-matches.sh
COPY docker/friendly-expire-challenges.sh /usr/local/bin/friendly-expire-challenges.sh
COPY docker/friendly-consume.sh /usr/local/bin/friendly-consume.sh

# Cron schedule (Alpine busybox crond, /var/spool/cron/crontabs/root):
#   every 5 min — leaderboards-generate: recompute scores/ranks + invalidate leaderboard cache
#   every 15 min — post-community-stat-tick: checks GameConfig's admin-editable
#     auto-post schedule (enabled + interval-hours) per period tier and runs
#     app:post-community-stat for whichever periods are due. Cadence itself is
#     configured at /admin?routeName=admin_social_connections, not here — this
#     entry's own schedule is just the tick granularity, not the posting cadence.
#   every 15 min — telemetry-generate: recompute the landing page's 24h pyramid
#     activity aggregate (fixtures simulated, capital deployed) from recent
#     SyncRecord payloads, into LiveTelemetrySnapshot.
#   every 3h — spotlight-generate: pick a new landing page "Club Spotlight"
#     from the 5 most active clubs in the trailing 12h window and notify its
#     owner (in-game inbox + push), into ClubSpotlight. The two windows differ
#     on purpose: 3h is how long a pick stays featured, 12h is the lookback
#     deciding who is eligible at all.
#     THIS CADENCE IS COUPLED TO ClubSpotlightService::SPOTLIGHT_DURATION_HOURS
#     and must match it. The section is gated on the stored window still being
#     open, so a cron slower than that constant hides the Club Spotlight for the
#     gap instead of rotating it. Was 12h/12h until 2026-10.
#   every 1 min — enrichment-consume: drains the `enrichment` transport, where each
#     message is ONE BILLED call to an external AI provider filling in a town's
#     coordinates, population and land value. --limit is low on purpose and is a cost
#     control as much as a memory one: a runaway sweep stays bounded by this cadence
#     rather than draining the budget in a single run.
#   every 1 min — suggestion-consume: drains the `suggestion` transport, where each
#     message is ONE BILLED call asking the model for ~50 town names for a country.
#     Separate from enrichment-consume despite the shared provider: that one's --limit
#     is a budget cap sized for an unattended sweep, and an operator watching a live
#     progress bar must not queue behind it. Its --time-limit is deliberately long
#     (280s, not 50s) so a whole run drains inside one process instead of stalling on
#     tick boundaries — see the script for why that is visible to the operator.
#   every 1 min — exchange-close: closes Transfer Exchange auctions whose clock ran out
#     (app:exchange:close-ended) and sends the won/sold/lost/unsold pushes.
#   every 1 min — clubsale-consume: drains the `clubsale` transport, where each message
#     credits real account money and then IRREVERSIBLY deletes a player's club and all of
#     its history. Separated from every other consumer on BLAST RADIUS rather than on
#     throughput: it is the only destructive-financial queue, so its failures stay in a
#     listing of their own and commenting out THIS line pauses exactly that work and
#     nothing else — the control an operator wants mid-batch at go-live. --limit is low
#     to bound damage, not spend: a defect found on sale five is a five-club problem.
#   daily 03:40 UTC — plots-dormancy-warn: warns owners at 23 and 29 days of inactivity
#     that their plot is about to be reclaimed. MUST precede the reclaim below, which is
#     why it is scheduled twenty minutes earlier; the reclaim also enforces the ordering
#     itself by refusing to take an unwarned plot. Clear of reputation-decay (03:20) and
#     of the on-the-hour spotlight runs.
#   daily 03:50 UTC — npc-seat-plots: seats unseated NPC clubs on free plots in priced towns
#     (app:npc-clubs:seat-plots). Idempotent; enrichment also seats as it prices a town.
#   daily 04:00 UTC — plots-dormancy-reclaim: releases plots from clubs inactive for 30
#     days and CREDITS THE OWNER the same figure a voluntary sell-back pays. It moves real
#     money, so (a) it refuses any plot with no DELIVERED warning for the current dormancy
#     cycle and reports the count, and (b) it is idempotent — the release is a conditional
#     UPDATE and the credit is keyed on the claim id. Dry-run it before the first run on an
#     environment that has never reclaimed.
#   daily 04:20 UTC — clubs-purge-liquidated: deletes clubs liquidated at game over once
#     game_config.liquidated_club_delete_after_days has passed. Owners keep their plots.
#   daily 04:40 UTC — users-prune-inactive: warns, then deletes, accounts that never played
#     (no club, plot, ledger or sale, ever) after 90 days unseen + a 14-day email warning.
#     Passes --live; Game Config "Inactive account cleanup" (default OFF) decides per DB.
#   daily 05:00 UTC — cloud-saves-sweep: deletes stored cloud save files no save points to.
#   daily 03:20 UTC — reputation-decay: charges every non-spoof club 5 reputation
#     per whole day since it last synced (app:reputation:decay). Idempotent and
#     catch-up-safe via a per-club anchor, so a missed night is settled on the next
#     run rather than lost. Scheduled at :20 so it never lands on a spotlight run,
#     which is now every third hour on the hour (00:00, 03:00, ... 21:00) rather
#     than only 00:00/12:00 — :20 clears the 03:00 one by twenty minutes.
#     NOTE: the first run on an
#     environment that has never decayed settles every dormant club at once and
#     touches far more rows than a nightly run — dry-run it first.
#   every 10 min — competition-provision-instances: ensures every active
#     CompetitionTemplate has an open (REGISTERING) instance. Not time-precision
#     sensitive — capacity-fill itself locks an instance synchronously, this just
#     replenishes the slot that leaves behind.
#   every 1 min — competition-draw-rounds: draws any CompetitionRound whose
#     scheduledAt (draw due-time) is due. Matches must fire close to their
#     scheduled timestamp, unlike most other entries here, hence the tighter
#     cadence.
#   every 1 min — competition-resolve-rounds: publishes results for any
#     CompetitionRound whose matchesResolveAt (resolve due-time) is due — the
#     decoupled second half of what competition-draw-rounds used to do in one
#     fused pass. Same tight cadence, same reasoning.
#   every 5 min — competition-send-round-reminders: pushes a "results incoming"
#     notice for any DRAWN CompetitionRound due within its 15-minute reminder
#     lead time (see CompetitionRoundReminderService). Slack in the lead time
#     means this doesn't need the draw/resolve entries' 1-minute cadence.
#   every 1 min — competition-auto-fill-spoof-entrants: dev/testing convenience —
#     fills any REGISTERING instance whose template opted in
#     (CompetitionTemplate::$autoFillSpoofEntrants) with spoof entrants once its
#     configured delay (minimum 5 min) has passed since the first real entrant
#     registered, so a solo tester isn't stuck waiting on a full bracket.
#   every 1 min — messenger-consume: drains the async Messenger transport (push
#     notifications + admin-broadcast push-audience resolution). Same tight
#     cadence as competition-draw-rounds/-resolve-rounds since a delayed push is
#     a stale one.
#   every 1 min — worldpack-consume: drains the separate `worldpack` Messenger
#     transport (World Pack Cache tier/club generation). Split from
#     messenger-consume.sh's `async` transport deliberately — a country
#     regenerate can queue 100+ DB-heavy club-generation messages, and sharing
#     one queue with push notifications meant each delayed the other. Own
#   every 1 min — worldpackset-consume: drains the `worldpackset` transport, which
#     carries the world pack SET top-ups dispatched on every game initialisation
#     and by worldpack-maintain. A third transport rather than a second use of
#     `worldpack`, because ONE of these messages builds a whole country (8 tiers
#     of NPC squads, 8-18s) and they arrive at signup rate — on the `worldpack`
#     queue a handful of new players would sit in front of an admin waiting on a
#     regenerate. --limit is 3, not 200: each message is tens of seconds, so a
#     high limit would hold the worker past its own --time-limit, and the handler
#     re-reads each country's deficit so anything left for the next tick is cheap.
#   hourly at :20 — worldpack-maintain: tops every LIVE country up to its set
#     target and prunes the payloads of long-claimed sets. A BACKSTOP: the per-init
#     dispatch above covers the normal case, but it is deliberately best-effort
#     (wrapped so a transport failure cannot fail an initialisation), so without
#     this a lost message is a country quietly one set short. It is also the only
#     thing that restocks after a deploy or a WORLD_PACK_VERSION bump, which makes
#     every existing set unclaimable at once. Queues rather than generates, so one
#     slow country cannot stall the sweep. :20 keeps it clear of the :00 cluster and
#     of starter-pool-audit at :35, which queues the POOL work it depends on.
#     lockfile/log, so a slow generation batch never blocks push delivery.
#   every 1 min — pool-consume: drains the separate `pool` Messenger transport
#     (starter-pool top-up chunks). Third transport rather than a third user of
#     `worldpack` for the same reason worldpack split from async: a sweep across
#     every enabled country queues hundreds of generation chunks, and an admin
#     waiting on a country regenerate should not sit behind a routine overnight
#     top-up. --limit is low (20) because each chunk is up to 100 players.
#   every 1 min — competition-consume: drains the separate `competition` Messenger
#     transport (per-round draw and resolve messages). Fourth transport, because
#     round processing is latency-sensitive in a way the others are not: a
#     tournament's next round is scheduled against wall-clock time, so a backlog
#     here reads to players as a late draw rather than a slow background job, and
#     must not queue behind an overnight pool top-up or a country regenerate.
#     Bounded by --time-limit=50 and --memory-limit=256M, not a message count:
#     app:competition:benchmark puts the slowest resolve at ~7.5s for a 32-fixture
#     round, so the --limit=10 this used to carry could never bind (ten worst-case
#     messages are ~75s, well past the time limit) — it documented a bound it did
#     not enforce. The two competition-*-rounds ticks above only *queue* now, so
#     they stay cheap however many tournaments are running concurrently; this is
#     where that work actually happens.
#   every 5 min — competition-health: runs app:competition:health --strict, a
#     read-only report of queue depth, consumer lag, stale round claims and
#     overdue rounds. Every bound in the competition pipeline came from a
#     benchmark on one box and nothing in production checked whether those
#     settings still held, so this is what notices a mis-tuning instead of a
#     player noticing a late draw. Writes nothing and takes no locks, so it
#     cannot itself break round processing. Logs only — see the script's own
#     header for why it deliberately does not page anyone yet.
#   hourly at :35 — starter-pool-audit: runs app:starter-pool:audit, which checks
#     every enabled country's starter-pack supply (the same verdict
#     app:starter-pack:check reports) and queues top-up chunks for any that fall
#     short. Queues only — the generating happens on pool-consume above, so this
#     tick is cheap however much it finds. Hourly because the command's own guard
#     skips a sweep while the previous one's chunks are still undrained, and
#     because pool stock moves at the rate clubs are created. Offset off :00 to
#     miss the spotlight-generate cluster.
#   every 10 min at :04 — leaderboards-close-periods: runs
#     app:leaderboards:close-periods, which closes any LeaderboardAwardDefinition
#     whose configured period has ended — freezing that period's board into an
#     immutable LeaderboardPeriodArchive, paying the configured places as inbox
#     prizes, and pruning the live leaderboard_entry rows for it. THIS ENTRY'S OWN
#     SCHEDULE IS JUST THE TICK GRANULARITY, NOT THE AWARD CADENCE, which is
#     per-definition (weekly/monthly/quarterly) and configured at
#     /admin -> Sync & Leaderboards -> Award Definitions — the same relationship
#     post-community-stat-tick has with its admin-editable posting schedule.
#     Ten minutes rather than one: a period boundary is a calendar instant and
#     nothing downstream is minute-sensitive (the prize is inbox mail the player
#     reads whenever), and staying off the 5-minute leaderboards-generate tick
#     means the two never contend on the same rows in the same minute. Offset to
#     :04 so it lands on no other job's minute. A period left at status `pending`
#     past its 300s claim lease means a close is failing part-way: its archive is
#     incomplete and its live rows are deliberately NOT pruned.
#   every 1 min — friendly-resolve-matches: QUEUES any ACCEPTED FriendlyChallenge whose
#     kickoffAt is due, one message each onto the `friendly` transport — it does not
#     resolve them. Milestone 6 shipped the command and this entry was missed, so until
#     2026-11 nothing resolved a friendly in either environment: accepted challenges sat
#     past kickoff forever with both stakes held. One minute because accept sets
#     kickoffAt = now + 15 min and a player is waiting on the result — the same
#     reasoning as competition-resolve-rounds above, and the tick is now equally cheap:
#     an indexed due-row scan plus one INSERT per due challenge.
#   every 1 min — friendly-consume: drains the `friendly` transport, where the resolving
#     actually happens (match engine + narrative for a full 90 minutes per message).
#     Own transport and own consumer rather than sharing `competition`: how many
#     friendlies come due together is decided by players rather than by a schedule, and
#     that burst must not get in front of tournament rounds, which are the more
#     time-critical of the two. Bounded by --time-limit=50/--memory-limit=256M, not a
#     message count. The resolve claim is a lease (FriendlyChallenge::CLAIM_LEASE_SECONDS)
#     taken in the handler, so a duplicate delivery and a mid-resolve death are both
#     recoverable, and the stake rides on an inbox ledger_delta committed in the same
#     flush as COMPLETE — so no retry can pay twice.
#   every 1 min — friendly-expire-challenges: expires OPEN challenges past expiresAt and
#     REFUNDS the challenger's escrowed stake. Same missing-entry history as above, so
#     stakes on unanswered challenges were never returned. The refund is guarded by the
#     conditional status flip (`WHERE status = 'open'`) and so cannot pay twice. A minute
#     is finer than this needs — expiresAt is in whole hours — but the scan is indexed
#     and normally empty, and the accept path rejects a stale challenge on time rather
#     than on status, so a late tick delays only the refund, never correctness.
RUN mkdir -p /var/spool/cron/crontabs \
 && printf '%s\n' \
    '*/5 * * * *  /usr/local/bin/leaderboards-generate.sh  >> /var/log/leaderboards-cron.log  2>&1' \
    '*/15 * * * * /usr/local/bin/post-community-stat-tick.sh >> /var/log/post-stat-cron.log 2>&1' \
    '*/15 * * * * /usr/local/bin/telemetry-generate.sh     >> /var/log/telemetry-cron.log     2>&1' \
    '0 */3 * * *  /usr/local/bin/spotlight-generate.sh     >> /var/log/spotlight-cron.log     2>&1' \
    '20 3 * * *   /usr/local/bin/reputation-decay.sh       >> /var/log/reputation-decay-cron.log 2>&1' \
    '*/10 * * * * /usr/local/bin/competition-provision-instances.sh >> /var/log/competition-provision-cron.log 2>&1' \
    '* * * * *    /usr/local/bin/competition-draw-rounds.sh         >> /var/log/competition-draw-cron.log      2>&1' \
    '* * * * *    /usr/local/bin/competition-resolve-rounds.sh      >> /var/log/competition-resolve-cron.log   2>&1' \
    '*/5 * * * *  /usr/local/bin/competition-send-round-reminders.sh >> /var/log/competition-reminders-cron.log 2>&1' \
    '* * * * *    /usr/local/bin/competition-auto-fill-spoof-entrants.sh >> /var/log/competition-auto-fill-cron.log 2>&1' \
    '* * * * *    /usr/local/bin/messenger-consume.sh               >> /var/log/messenger-consume-cron.log     2>&1' \
    '* * * * *    /usr/local/bin/worldpack-consume.sh                >> /var/log/worldpack-consume-cron.log    2>&1' \
    '* * * * *    /usr/local/bin/worldpackset-consume.sh             >> /var/log/worldpackset-consume-cron.log 2>&1' \
    '20 * * * *   /usr/local/bin/worldpack-maintain.sh               >> /var/log/worldpack-maintain-cron.log   2>&1' \
    '* * * * *    /usr/local/bin/pool-consume.sh                     >> /var/log/pool-consume-cron.log         2>&1' \
    '* * * * *    /usr/local/bin/competition-consume.sh              >> /var/log/competition-consume-cron.log  2>&1' \
    '*/5 * * * *  /usr/local/bin/competition-health.sh               >> /var/log/competition-health-cron.log   2>&1' \
    '35 * * * *   /usr/local/bin/starter-pool-audit.sh               >> /var/log/starter-pool-audit-cron.log   2>&1' \
    '4,14,24,34,44,54 * * * * /usr/local/bin/leaderboards-close-periods.sh >> /var/log/leaderboards-close-cron.log 2>&1' \
    '* * * * *    /usr/local/bin/enrichment-consume.sh             >> /var/log/enrichment-consume-cron.log   2>&1' \
    '* * * * *    /usr/local/bin/suggestion-consume.sh             >> /var/log/suggestion-consume-cron.log   2>&1' \
    '* * * * *    /usr/local/bin/clubsale-consume.sh               >> /var/log/clubsale-consume-cron.log     2>&1' \
    '* * * * *    /usr/local/bin/exchange-close.sh                 >> /var/log/exchange-close-cron.log       2>&1' \
    '40 3 * * *   /usr/local/bin/plots-dormancy-warn.sh           >> /var/log/plots-dormancy-cron.log       2>&1' \
    '50 3 * * *   /usr/local/bin/npc-seat-plots.sh                >> /var/log/npc-seat-plots-cron.log       2>&1' \
    '0 4 * * *    /usr/local/bin/plots-dormancy-reclaim.sh        >> /var/log/plots-dormancy-cron.log       2>&1' \
    '20 4 * * *   /usr/local/bin/clubs-purge-liquidated.sh        >> /var/log/clubs-purge-cron.log          2>&1' \
    '40 4 * * *   /usr/local/bin/users-prune-inactive.sh          >> /var/log/users-prune-inactive-cron.log 2>&1' \
    '0 5 * * *    /usr/local/bin/cloud-saves-sweep.sh             >> /var/log/cloud-saves-sweep-cron.log    2>&1' \
    '* * * * *    /usr/local/bin/friendly-resolve-matches.sh     >> /var/log/friendly-resolve-cron.log     2>&1' \
    '* * * * *    /usr/local/bin/friendly-expire-challenges.sh   >> /var/log/friendly-expire-cron.log      2>&1' \
    '* * * * *    /usr/local/bin/friendly-consume.sh            >> /var/log/friendly-consume-cron.log     2>&1' \
    > /var/spool/cron/crontabs/root \
 && chmod 0600 /var/spool/cron/crontabs/root

RUN chmod +x /usr/local/bin/friendly-consume.sh /usr/local/bin/friendly-resolve-matches.sh /usr/local/bin/friendly-expire-challenges.sh /usr/local/bin/enrichment-consume.sh /usr/local/bin/suggestion-consume.sh /usr/local/bin/clubsale-consume.sh /usr/local/bin/exchange-close.sh /usr/local/bin/plots-dormancy-warn.sh /usr/local/bin/plots-dormancy-reclaim.sh /usr/local/bin/npc-seat-plots.sh /usr/local/bin/clubs-purge-liquidated.sh /usr/local/bin/users-prune-inactive.sh /usr/local/bin/cloud-saves-sweep.sh /usr/local/bin/jwt-entrypoint.sh /usr/local/bin/leaderboards-generate.sh /usr/local/bin/post-community-stat.sh /usr/local/bin/post-community-stat-tick.sh /usr/local/bin/telemetry-generate.sh /usr/local/bin/spotlight-generate.sh /usr/local/bin/reputation-decay.sh /usr/local/bin/competition-provision-instances.sh /usr/local/bin/competition-draw-rounds.sh /usr/local/bin/competition-resolve-rounds.sh /usr/local/bin/competition-send-round-reminders.sh /usr/local/bin/competition-auto-fill-spoof-entrants.sh /usr/local/bin/messenger-consume.sh /usr/local/bin/worldpack-consume.sh /usr/local/bin/worldpackset-consume.sh /usr/local/bin/worldpack-maintain.sh /usr/local/bin/pool-consume.sh /usr/local/bin/competition-consume.sh /usr/local/bin/competition-health.sh /usr/local/bin/starter-pool-audit.sh /usr/local/bin/leaderboards-close-periods.sh
RUN mkdir -p var/cache var/log && chown -R www-data:www-data var/
RUN mkdir -p public/uploads/facilities && chown -R www-data:www-data public/uploads

EXPOSE 80

ENTRYPOINT ["/usr/local/bin/jwt-entrypoint.sh"]
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/supervisord.conf"]
