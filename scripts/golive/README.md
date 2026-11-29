# Go-live database migration

Moves production's players onto dev's world. Everything dev has built (config, economy,
countries, locations, plots, NPC clubs, enriched data, world pack buffers) is kept. From prod,
only accounts come over: users, owner ledgers, sign-in and device tokens, plus each club just
long enough for the existing buyout to value it, pay its owner and delete it. The buyout credit
is the player's reward for their old save; they start the new game and buy a plot with it.

Decisions behind this (Courtney, 2026-11-26): prod ledgers are kept as they are; the buyout
uses `clubsale-v1` as is; prod accounts win over dev test accounts; sync data and history are
not imported (the prod dump is the archive); the rehearsal runs on the dev server in a separate
database.

All scripts run **on the Hetzner box** from a checkout of this repo, as the deploy user. They
only write to two scratch databases inside `postgres-dev` (`wk_prod_stage`, `wk_golive`), and
refuse any other, except `promote.sh`, which is the cutover.

## Scripts, in order

| Step | Script | Writes to | What it does |
| --- | --- | --- | --- |
| 0 | `prod-counts.sh` | nothing (read-only transaction) | sizing counts and money totals, no personal data |
| 1 | `stage-prod.sh` | `wk_prod_stage` | dumps prod read-only, restores it, runs development's migrations on it |
| 2 | `make-golive.sh` | `wk_golive` | backs up dev, restores the backup as `wk_golive` |
| 3 | `import.sh` | `wk_golive` | `sql/purge-dev-users.sql`, `sql/export-accounts.sql`, `sql/import-accounts.sql`, `sql/verify-import.sql` |
| 4 | `sell.sh --dry-run`, then `sell.sh` | `wk_golive` | the buyout in batches of 25 (`app:clubs:sell-batch`), drains `clubsale`, then `sql/verify-sale.sql` |
| 5 | `promote.sh` | **production** | sets the client version gate to 2, backs up prod, replaces it with `wk_golive` (refuses while the prod app is running) |

`sell.sh` and `promote.sh` ask for a typed word (`SELL`, `PROMOTE`) before they act.

## Rehearsal

Steps 0 to 4, as often as needed. Prod and the live dev site are only read. Then point a
new-game-save build at a one-off container on `wk_golive` and sign in with a prod account
(password: prod's JWT and social keys are not on dev) to check the avatar, the credit and
buying a plot.

## Cutover

1. Tag `pre-golive` on backend `master` and app `master`.
2. Freeze prod: `(cd /mnt/volume-wkf/wunderkind/prod && docker compose -f docker-compose.prod.yml stop app)`.
3. Run steps 1 to 4 again (fresh prod dump).
4. `promote.sh`.
5. Merge `development` into backend `master` and push. The prod deploy migrates (a no-op),
   seeds and starts the app.
6. Smoke test prod, then publish the app (OTA + store builds).

Merge only after step 4: the deploy runs migrations against whatever database prod has.

## Client version gate

`game_config.min_client_api_version` (admin: Game config, "Minimum client API version").
App builds send `X-Client-Api-Version`; builds from before the header count as 1. Below the
minimum, every `/api/` call answers 426 `update_required`. `promote.sh` sets it to 2, so
master-era builds stop instead of syncing deleted clubs, and pick up the OTA.

## Rollback

- Before `promote.sh`: start the prod app again. Nothing on prod changed.
- After it: restore the backup it printed, redeploy the `pre-golive` tag.
- After the app ships: fix forward. Correct a payout with a ledger reversal entry; a sale
  cannot be undone because the club is gone.

## Tested

The SQL and the wrappers were run end to end against Postgres 16 with both schemas built from
this repo's migrations (master's for prod, development's for dev) and seeded test data:
spoof owners left behind, an email on both sides (prod wins), ledger chains and avatars
unchanged, dev's claimed world pack set removed and its unclaimed buffer kept, plot claims
freed, sponsors unassigned, the refresh-token sequence moved on. The buyout itself
(`sell.sh`) needs the app image and was not run here; `verify-sale.sql` was checked against
a simulated buyout.

## Running dev on wk_golive

The dev app's database name comes from the `DEV_DB_NAME` repository variable
(GitHub > Settings > Secrets and variables > Actions > Variables). Unset means
`wunderkind`.

- Switch to the rehearsal copy: set `DEV_DB_NAME=wk_golive`, then run the
  "Deploy Development" workflow (Actions > Run workflow on `dev`).
- Switch back: delete the variable (or set it to `wunderkind`) and run the
  workflow again. The `wunderkind` database is never touched by the switch.
- While dev points at wk_golive, every dev deploy migrates and seeds wk_golive,
  and its workers write to it. Do not re-run `make-golive.sh` (it drops and
  recreates wk_golive) until dev has been switched back.

## Go-live day (revised flow, 2026-11-29)

Dev already runs on `wk_golive` (see above), so the world, config and seed work done there
since 27 Nov is kept. The buyout and account clean-up are done by hand, not with `sell.sh`.

1. **Freeze prod (optional, traffic is low):** `(cd $PROD_DIR && docker compose -f docker-compose.prod.yml stop app)`.
2. **Re-sync accounts:** `bash resync.sh`. Fresh read-only prod dump (this is the pre-go-live
   backup; copy it off the box), then every account in `wk_golive` is replaced with prod's.
   Dev's own test accounts are deleted. Do NOT run `make-golive.sh`.
3. **Buyout and clean-up by hand** on dev admin (dev is serving `wk_golive`).
4. **Backend code:** merge `development` into `master` and push. The prod deploy runs
   migrations and seeds against the OLD prod database first; that is harmless, it is replaced next.
5. **Switch the database:** stop the prod app, then `GOLIVE_SKIP_SALE_CHECK=1 bash promote.sh`.
   It sets the client version gate to 2, backs prod up again, and replaces prod's `wunderkind`
   with `wk_golive`. Then start the prod app (`docker compose -f docker-compose.prod.yml start app`)
   or re-run the prod deploy. Smoke test the API and admin.
6. **App:** publish the OTA to the `production` channel, then build the store binaries.
7. **Afterwards:** switch dev back to its own database or keep it on `wk_golive` (clear or keep
   `DEV_DB_NAME`); rotate secrets.

Rollback before step 6: restore `prod-before-promote-*.dump` into prod and redeploy the
pre-go-live master tag. After step 6 devices have wiped their old saves, so fix forward.
