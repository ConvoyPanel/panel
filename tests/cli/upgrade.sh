#!/usr/bin/env bash
#
# Checks how `convoy upgrade` waits for the panel and what it says when the
# panel doesn't start (docker/convoy). Run from anywhere: tests/cli/upgrade.sh
#
# A failed migration leaves the web container restarting. The upgrade used to
# wait the full five minutes for it, then point at `convoy logs web`, where
# the reason was buried among stack traces.
#
# The functions are sourced, with docker and docker compose replaced by
# functions that answer from fixtures.

set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=docker/convoy
source "$here/../../docker/convoy"
set +e

failures=0
fail() { printf 'FAIL: %s\n' "$*" >&2; failures=$(( failures + 1 )); }
pass() { printf 'ok:   %s\n' "$*"; }

expect() {
    local name="$1" want="$2" got="$3"
    if [[ "$got" == "$want" ]]; then
        pass "$name"
    else
        fail "$name"
        printf '  want: %s\n  got:  %s\n' "$want" "$got" >&2
    fi
}

# What `docker inspect` reports for the web container: status, restart count
# and health.
STATE="running 0 starting"
LOG=""
docker() {
    case "$1" in
        inspect) printf '%s\n' "$STATE" ;;
        *) return 0 ;;
    esac
}
compose() {
    case "$1" in
        ps) echo web-id ;;
        logs) printf '%s\n' "$LOG" ;;
        *) return 0 ;;
    esac
}
SLEPT=0
sleep() { SLEPT=$(( SLEPT + 1 )); }

# Runs wait_healthy and prints its status and how many times it waited.
waits() {
    SLEPT=0
    wait_healthy "$@"
    printf '%s after %s waits\n' "$?" "$SLEPT"
}

STATE="running 0 healthy"
expect "a healthy panel is done waiting" "0 after 0 waits" "$(waits web 300)"

STATE="restarting 2 unhealthy"
expect "a panel that keeps restarting is given up on at once" "1 after 0 waits" "$(waits web 300)"

STATE="exited 0 unhealthy"
expect "a panel that exited is given up on at once" "1 after 0 waits" "$(waits web 300)"

STATE="running 1 starting"
expect "a panel that never gets healthy is given up on in time" "1 after 2 waits" "$(waits web 10)"

# An upgrade run again after fixing what stopped the last one: Compose keeps
# the container that was restarting, and its earlier restarts don't count.
STATE="running 6 starting"
expect "restarts from before the upgrade don't count" "1 after 2 waits" "$(waits web 10 "web-id 6")"
STATE="running 8 starting"
expect "two more do" "1 after 0 waits" "$(waits web 10 "web-id 6")"
STATE="running 2 starting"
expect "a new container starts from none" "1 after 0 waits" "$(waits web 10 "old-id 6")"

LOG='   INFO  Running migrations.
  2026_12_11_000002_store_emails_lowercase ................. 3.21ms FAIL
[2026-12-11 04:13:00] production.ERROR: These accounts have the same email address in different case: users 3 (Dup@example.com), 4 (dup@example.com). Change the email address of all but one of each, then run the migrations again. {"exception":"[object] (RuntimeException(code: 0): These accounts ... at /var/www/html/database/migrations/2026_12_11_000002_store_emails_lowercase.php:31)
[stacktrace]
#0 /var/www/html/vendor/laravel/framework/src/Illuminate/Database/Migrations/Migrator.php(514): ...
"}'
expect "the panel's last error is the migration's reason" \
    "These accounts have the same email address in different case: users 3 (Dup@example.com), 4 (dup@example.com). Change the email address of all but one of each, then run the migrations again." \
    "$(last_panel_error 2026-12-11T04:13:00Z)"

LOG='   INFO  Nothing to migrate.'
expect "a log with no error gives nothing" "" "$(last_panel_error 2026-12-11T04:13:00Z)"

# A 5.x .env names the cache CACHE_DRIVER, which Laravel 11 stopped reading.
env_dir="$(mktemp -d)"
pushd "$env_dir" >/dev/null || exit 1
printf 'APP_KEY=base64:x\nCACHE_DRIVER=file\n' > .env
ensure_cache_store >/dev/null
expect "a 5.x cache driver is carried over" "file" "$(env_get .env CACHE_STORE)"
ensure_cache_store >/dev/null
expect "and only once" "1" "$(grep -c '^CACHE_STORE=' .env)"
printf 'APP_KEY=base64:x\n' > .env
ensure_cache_store >/dev/null
expect "an .env with neither gets redis" "redis" "$(env_get .env CACHE_STORE)"
printf 'CACHE_STORE=array\nCACHE_DRIVER=redis\n' > .env
ensure_cache_store >/dev/null
expect "a set CACHE_STORE is left alone" "array" "$(env_get .env CACHE_STORE)"
popd >/dev/null || exit 1
rm -rf "$env_dir"

if (( failures > 0 )); then
    printf '\n%d case(s) failed\n' "$failures" >&2
    exit 1
fi
