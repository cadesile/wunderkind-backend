#!/usr/bin/env bash
# Go-live re-sync: refresh wk_golive's ACCOUNTS from a fresh prod dump, keeping its world.
#
#   bash scripts/golive/resync.sh
#
# For when dev already runs on wk_golive (DEV_DB_NAME=wk_golive) and has gathered world,
# config and seed work since the first import. It does NOT re-run make-golive.sh, which would
# throw that work away by restoring an old copy of dev's `wunderkind`.
#
# Steps: stop the dev app (its workers write to wk_golive) -> stage-prod.sh (fresh read-only
# prod dump, which is also the pre-go-live prod backup, restored into wk_prod_stage and
# migrated) -> import.sh (purge every account in wk_golive, then import prod's) -> start the
# dev app again. Accounts made on dev since the first import are deleted by the purge.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

DEV_APP="${DEV_APP:-wunderkind-dev}"

confirm_word RESYNC "This deletes every account, club and ledger row in $GOLIVE_DB and re-imports production's. Dev's world and config stay."

say "Stopping the dev app so its workers stop writing to $GOLIVE_DB"
(cd "$DEV_DIR" && docker compose -f docker-compose.dev.yml stop app)
trap 'say "Starting the dev app again"; (cd "$DEV_DIR" && docker compose -f docker-compose.dev.yml start app)' EXIT

bash "$SCRIPT_DIR/stage-prod.sh"
bash "$SCRIPT_DIR/import.sh"

say "Re-sync done. The prod dump stage-prod.sh just wrote is your pre-go-live backup: copy it off the box."
