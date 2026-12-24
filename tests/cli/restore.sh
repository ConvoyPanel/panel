#!/usr/bin/env bash
#
# Runs `convoy restore` against a fake Docker (docker/convoy): what it refuses
# before it touches the database, which database the panel is on afterwards,
# and what an interrupted or failed restore leaves. Run from anywhere:
# tests/cli/restore.sh

set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=docker/convoy
source "$here/../../docker/convoy"
set +e
# shellcheck source=tests/cli/fake-docker.sh
source "$here/fake-docker.sh"

# Databases are files in $FAKE/db holding what was loaded into them.
fake_psql() {
    local database="" sql="" previous="" word name to
    for word in "$@"; do
        case "$previous" in -d) database="$word" ;; -c) sql="$word" ;; esac
        previous="$word"
    done
    name="$(sed -nE 's/[^"]*"([^"]+)".*/\1/p' <<<"$sql" | head -n 1)"
    case "$sql" in
        "")
            [[ ! -e "$FAKE/load-error" ]] || { cat "$FAKE/load-error" >&2; return 3; }
            cat > "$FAKE/db/$database" ;;
        "SELECT 1 FROM pg_database"*)
            name="$(sed -E "s/.*'([^']+)'.*/\1/" <<<"$sql")"
            [[ ! -e "$FAKE/db/$name" ]] || echo 1 ;;
        "DROP DATABASE"*) [[ ! -e "$FAKE/db/$name" ]] || mv "$FAKE/db/$name" "$FAKE/dropped" ;;
        "CREATE DATABASE"*) printf '' > "$FAKE/db/$name" ;;
        "ALTER DATABASE"*)
            to="$(sed -E 's/.*RENAME TO "([^"]+)".*/\1/' <<<"$sql")"
            [[ -e "$FAKE/db/$name" && ! -e "$FAKE/db/$to" ]] || return 1
            mv "$FAKE/db/$name" "$FAKE/db/$to" ;;
        "INSERT INTO settings"*) grep -o "{.*}" <<<"$sql" > "$FAKE/paused-$database" ;;
        *"FROM settings"*) [[ ! -e "$FAKE/live-paused" ]] && echo 0 || echo 1 ;;
        *to_regclass*) if grep -q 'CREATE TABLE users' "$FAKE/db/$database"; then echo t; else echo f; fi ;;
        *"count(*) FROM nodes"*) cat "$FAKE/nodes" 2>/dev/null || echo 2 ;;
    esac
}
databases() { local file; for file in "$FAKE"/db/*; do printf '%s=%s ' "$(basename "$file")" "$(head -n 1 "$file")"; done; }
states() { local service; for service in web worker scheduler; do printf '%s ' "$(state "$service")"; done; }

complete=$'-- monday\nCREATE TABLE users ();\n--\n-- PostgreSQL database dump complete\n--\n'
with_backup() {
    new_install
    mkdir -p "$FAKE/db" "$CONVOY_DIR/backups"
    printf -- '-- tuesday\n' > "$FAKE/db/convoy"
    printf '%s' "$complete" | gzip > "$CONVOY_DIR/backups/convoy-20261221T030000Z.sql.gz"
}
backup=convoy-20261221T030000Z.sql.gz

with_backup
run restore "$backup" --yes
expect "a restore puts the backup in place and keeps the current database" \
    "0 convoy=-- monday convoy_before_restore=-- tuesday " "$STATUS $(databases)"
expect "with everything running again" "running running running " "$(states)"
expect "after a stop of the panel, the worker and the scheduler" "stop web worker scheduler;up -d redis;up -d --remove-orphans;" "$(changed)"
expect_part "Redis is cleared" "redis-cli FLUSHALL" "$(cat "$CALLS")"
expect_part "it says how to go back" "'convoy restore --undo' puts it back" "$OUT"
expect "the restored panel starts with changes to nodes paused, and knows how old its data is" \
    '"backup_made_at": "2026-12-21T03:00:00Z"' "$(grep -o '"backup_made_at.*Z"' "$FAKE/paused-convoy_restoring")"
expect_part "it says what ends that" "compare the servers and press Continue" "$OUT"
touch "$FAKE/live-paused"
run restore --undo --yes
expect "which works" "0 convoy=-- tuesday convoy_before_restore=-- monday " "$STATUS $(databases)"
expect "without a pause, as nothing has changed on the nodes since" "no 0" \
    "$([[ -e "$FAKE/paused-convoy_before_restore" ]] && echo yes || echo no) $(grep -c Continue <<<"$OUT")"
rm -f "${FAKE:?}/live-paused"
run restore --undo --yes
expect "undoing it after Continue pauses them again" "yes 1" \
    "$([[ -e "$FAKE/paused-convoy_before_restore" ]] && echo yes || echo no) $(grep -c 'press Continue' <<<"$OUT")"
run restore --undo --yes
run restore "$backup" --yes
expect "and restoring twice keeps the newest one" "0 convoy=-- monday convoy_before_restore=-- tuesday " "$STATUS $(databases)"

# ---- refused with nothing touched
untouched="1 convoy=-- tuesday "
with_backup
run restore "$backup"
expect "without a terminal it needs --yes" "$untouched" "$STATUS $(databases)"
run restore --yes
expect "it needs a backup" "$untouched" "$STATUS $(databases)"
expect_part "and lists the newest" "  $backup" "$OUT"
run restore nothere.sql.gz --yes
expect "one that exists" "$untouched" "$STATUS $(databases)"
head -c 40 "$CONVOY_DIR/backups/$backup" > "$work/cut.sql.gz"
run restore "$work/cut.sql.gz" --yes
expect "a damaged file is refused" "$untouched" "$STATUS $(databases)"
expect_part "for what it is" "is damaged or was cut off, so nothing was done" "$OUT"
printf 'CREATE TABLE users ();\n' | gzip > "$work/short.sql.gz"
run restore "$work/short.sql.gz" --yes
expect "a dump without its end too" "$untouched" "$STATUS $(databases)"
expect "and nothing was stopped" "" "$(changed)"
printf 'CREATE TABLE posts ();\n-- PostgreSQL database dump complete\n' | gzip > "$work/other.sql.gz"
run restore "$work/other.sql.gz" --yes
expect "another program's database" "$untouched" "$STATUS $(databases)"
expect_part "isn't Convoy's" "isn't a backup of a Convoy panel" "$OUT"
echo "ERROR:  syntax error at or near" > "$FAKE/load-error"
run restore "$backup" --yes
expect "a backup that doesn't load" "$untouched" "$STATUS $(databases)"
expect_part "gives Postgres's reason" "syntax error at or near" "$OUT"
with_backup
echo 3 > "$FAKE/check-status"; printf '\n   ERROR  The backup is from a newer release than Convoy 6.0.0.  \n\n' > "$FAKE/check-says"
run restore "$backup" --yes
expect "a backup from a newer release" "$untouched" "$STATUS $(databases)"
expect_part "says so" "The backup is from a newer release than Convoy 6.0.0." "$OUT"
expect "with the panel still running" "running running running " "$(states)"

with_backup
touch "$FAKE/fail-stop"
run restore "$backup" --yes
expect "a panel that can't be stopped keeps its database" "$untouched" "$STATUS $(databases)"

SERVICES=(web worker scheduler redis relay)
run restore "$backup" --yes
expect_part "an own database is restored elsewhere" "your provider's tooling" "$OUT"
SERVICES=(web worker scheduler postgres redis relay)

# ---- the panel's key
with_backup
echo 0 > "$FAKE/nodes"
echo oldkey > "$CONVOY_DIR/backups/convoy-20261221T030000Z.identity.key"
run restore "$backup" --yes
expect "a new panel without nodes gets the backup's key" "0 oldkey" "$STATUS $(cat "$FAKE/restored-identity.key")"
expect_part "and its relay enrolls again" "volume rm convoy_anchor-data" "$(cat "$CALLS")"
with_backup
echo otherkey > "$CONVOY_DIR/backups/convoy-20261221T030000Z.identity.key"
run restore "$backup" --yes
expect "one with nodes keeps the key they have pinned" "0 no" "$STATUS $([[ -e "$FAKE/restored-identity.key" ]] && echo yes || echo no)"
with_backup
echo 0 > "$FAKE/nodes"
run restore "$backup" --yes
expect_part "a backup without a key says what that means" "have to be enrolled again" "$OUT"

finish
