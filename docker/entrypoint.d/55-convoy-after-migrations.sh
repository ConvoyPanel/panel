#!/bin/sh
# Runs in the web container, after the migrations.

[ "${AUTORUN_ENABLED:-false}" = "true" ] || exit 0

artisan="${APP_BASE_DIR:-/var/www/html}/artisan"

# Notes the APP_KEY of a database that was only just created, for
# 45-convoy-database.sh to compare with next time.
php "$artisan" maintenance:check-database --key-only >/dev/null 2>&1 || true

# A saved API reference (scramble:cache) is in the storage volume, so after an
# upgrade it would go on describing the release before.
php "$artisan" scramble:clear >/dev/null 2>&1 || true

exit 0
