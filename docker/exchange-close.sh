#!/bin/sh
# Closes Transfer Exchange auctions whose clock has run out (app:exchange:close-ended) and sends
# the won / sold / lost / unsold pushes. Every minute; flock stops a slow run overlapping the next.
# Reads close lazily too, so a missed tick only delays pushes, never a result.

CONSOLE=/var/www/html/bin/console
LOCKFILE=/tmp/exchange-close.lock
PHP="su-exec www-data php -d memory_limit=256M"

log() { echo "[$(date -u '+%Y-%m-%dT%H:%M:%SZ')] $*"; }

exec 9>"$LOCKFILE"
if ! flock -n 9; then
    log "=== exchange-close: previous run still in progress, skipping ==="
    exit 0
fi

if ! $PHP "$CONSOLE" app:exchange:close-ended --no-interaction; then
    status=$?
    log "  exchange-close FAILED (exit $status)"
    exit "$status"
fi
