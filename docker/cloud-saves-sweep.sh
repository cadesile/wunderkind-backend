#!/bin/sh
# Deletes stored cloud save files that no save points to any more (app:cloud-saves:sweep):
# uploads that never finished, and the files of deleted clubs and accounts.
#
# Daily at 05:00 UTC, after the passes that delete clubs and accounts. Safe to re-run. Does
# nothing until the storage bucket is configured.

CONSOLE=/var/www/html/bin/console
PHP="su-exec www-data php -d memory_limit=256M"

log() { echo "[$(date -u '+%Y-%m-%dT%H:%M:%SZ')] $*"; }

if ! $PHP "$CONSOLE" app:cloud-saves:sweep --no-interaction; then
    status=$?
    log "  cloud-saves-sweep FAILED (exit $status)"
    exit "$status"
fi
