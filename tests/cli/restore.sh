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
        *"to_regclass('public.users')"*) if grep -q 'CREATE TABLE users' "$FAKE/db/$database"; then echo t; else echo f; fi ;;
        *"to_regclass('public.migrations')"*) [[ ! -e "$FAKE/psql-error" ]] || { cat "$FAKE/psql-error" >&2; return 2; }
            [[ -e "$FAKE/db/$database" ]] && echo t ;;
        *"SELECT migration FROM migrations"*) grep -E '^[0-9]{4}_' "$FAKE/db/$database" || fake_migrations "$database" ;;
        *"count(*) FROM nodes"*) cat "$FAKE/nodes" 2>/dev/null || echo 2 ;;
    esac
}
# The same as run, on a terminal where the question is answered with "no".
ask() {
    printf '' > "$CALLS"
    { declare -p; declare -f; } > "$work/session" 2>/dev/null
    OUT="$( { sleep 0.5; echo n; } | script -qec "bash -c 'source \"$work/session\" 2>/dev/null; set -e; main $*'" /dev/null )"
    STATUS=$?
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

# ---- how a backup can be named
mkdir -p "$work/offsite"
for name in "$backup" "${backup%.sql.gz}" "backups/${backup%.sql.gz}" "$work/offsite/copy.sql.gz" "$work/offsite/copy"; do
    with_backup
    cp "$CONVOY_DIR/backups/$backup" "$work/offsite/copy.sql.gz"
    run restore "$name" --yes
    expect "a backup is found as ${name#"$work"/}" "0 convoy=-- monday convoy_before_restore=-- tuesday " "$STATUS $(databases)"
done
with_backup
echo 0 > "$FAKE/nodes"
echo oldkey > "$CONVOY_DIR/backups/${backup%.sql.gz}.identity.key"
run restore "${backup%.sql.gz}" --yes
expect "without the ending its key is found too" "oldkey" "$(cat "$FAKE/restored-identity.key")"
printed="$(sed -nE 's/.*Restored ([^ ]+)\. Everyone.*/\1/p' <<<"$OUT")"
with_backup
run restore "$printed" --yes
expect "the name it prints works" "${backup%.sql.gz} 0" "$printed $STATUS"

# ---- a release that can't pause changes to nodes, as 6.0.0-alpha.8
with_backup
ask restore "$backup"
expect_part "the question says that changes are paused" "The panel starts with changes to nodes paused" "$OUT"
expect "and no is no" "1 convoy=-- tuesday  no" "$STATUS $(databases) $([[ -e "$FAKE/paused-convoy_restoring" ]] && echo yes || echo no)"

set_release() { ( cd "$CONVOY_DIR" && set_env CONVOY_VERSION "$1" ); }
older_release() {
    with_backup
    mkdir -p "$FAKE"/panel/{app/Services/Nodes,database/migrations,database/settings}
    echo "<?php" > "$FAKE/panel/app/Services/Nodes/NodeService.php"
    touch "$FAKE/panel/database/migrations/2026_12_22_150002_keep_why_a_port_forward_is_refused.php"
    image "$PANEL:6.0.0-alpha.8" sha256:panelalpha8 6.0.0-alpha.8
    set_release 6.0.0-alpha.8
}
older_release
ask restore "$backup"
expect_part "an older release is said to act at once, before the question" \
    "Convoy 6.0.0-alpha.8 can't pause changes to nodes. The panel acts on them as soon as it starts." "${OUT%%Restore it?*}"
expect_not "without the pause" "paused" "$OUT"
expect "and nothing is done before the answer" "convoy=-- tuesday  " "$(databases) $(changed)"
run restore "$backup" --yes
expect "it gets the backup" "0 convoy=-- monday convoy_before_restore=-- tuesday " "$STATUS $(databases)"
expect "without a pause that would wait for the next upgrade" "" "$(find "$FAKE" -name 'paused-*')"
expect_part "it says what to check instead" \
    "Look in Proxmox for servers created, deleted or moved since the backup." "$OUT"
expect_not "and names no page that isn't there" "Continue" "$OUT"
expect_part "but how to go back" "'convoy restore --undo' puts it back" "$OUT"
rm -r "${FAKE:?}/panel"
set_release 6
run restore --undo --yes
expect "undoing it with the newer release pauses, since the older one changed the nodes" "0 yes 1" \
    "$STATUS $([[ -e "$FAKE/paused-convoy_before_restore" ]] && echo yes || echo no) $(grep -c 'press Continue' <<<"$OUT")"
older_release
run restore "$backup" --yes
run restore --undo --yes
expect "and with the older one doesn't" "0 convoy=-- tuesday convoy_before_restore=-- monday  0" \
    "$STATUS $(databases)$(find "$FAKE" -name 'paused-*') $(grep -c Continue <<<"$OUT")"

# ---- a database that a newer release than the panel's has used
newer=2026_12_24_800004_let_users_confirm_a_new_email
older_release
echo "$newer" >> "$FAKE/db/convoy"
run restore "$backup" --yes
expect "going back to an older release works" "0 convoy=-- monday convoy_before_restore=-- tuesday " "$STATUS $(databases)"
expect_part "and names the release to set first, then --undo" \
    "It's from a newer release, so to put it back,
  first set CONVOY_VERSION in $CONVOY_DIR/.env to 6, then run 'convoy restore --undo'." "$OUT"
run restore --undo --yes
expect "--undo alone would start the older one on it, so it's refused" \
    "1 convoy=-- monday convoy_before_restore=-- tuesday  running running running  no" \
    "$STATUS $(databases) $(states) $(changed)$([[ -e "$FAKE/paused-convoy_before_restore" ]] && echo yes || echo no)"
expect_part "with the reason" "the database from before the restore is from a newer release than Convoy 6.0.0-alpha.8, so nothing was changed." "$OUT"
expect_part "and the way out" "Set CONVOY_VERSION in $CONVOY_DIR/.env to the release that used it, then run 'convoy restore --undo' again." "$OUT"
ask restore --undo
expect "before it asks" "1 0" "$STATUS $(grep -c 'Restore it?' <<<"$OUT")"
expect_part "also without --yes" "is from a newer release than Convoy 6.0.0-alpha.8" "$OUT"
rm -r "${FAKE:?}/panel"
set_release 6
ask restore --undo
expect_part "with the right release it asks" "Restore it?" "$OUT"
run restore --undo --yes
expect "in that order it works" "0 convoy=-- tuesday convoy_before_restore=-- monday " "$STATUS $(databases)"
expect_not "and --undo is the way back from it" "from a newer release" "$OUT"

for name in older current; do
    if [[ "$name" == older ]]; then older_release; made="$newer"; else with_backup; made=2999_01_01_000000_from_later; fi
    printf '%s\n%s' "$made" "$complete" | gzip > "$work/offsite/newer.sql.gz"
    run restore "$work/offsite/newer" --yes
    expect "a newer release's backup is refused by an $name one" "1 convoy=-- tuesday  running running running " "$STATUS $(databases) $(states)"
    expect_part "with the way out" "to the release that made it, then run 'convoy restore $work/offsite/newer' again." "$OUT"
done
expect "without asking the panel, whose older releases can't tell" 0 "$(grep -c maintenance:check-database "$CALLS")"

with_backup
printf '%s\n' 2026_11_13_000002_store_iso_sizes_in_bytes "$complete" | gzip > "$work/offsite/v5.sql.gz"
run restore "$work/offsite/v5" --yes
expect "a migration of 5.x that 6.x doesn't have is no newer release's" 0 "$STATUS"

# What can't be found out isn't fine.
for name in psql image panel; do
    with_backup
    case "$name" in
        psql) echo "psql: error: connection refused" > "$FAKE/psql-error"; reason="connection refused" ;;
        image) mkdir -p "$FAKE/panel/app"; echo node_changes_paused > "$FAKE/panel/app/x"; reason="database" ;;
        panel) echo 1 > "$FAKE/check-status"; echo "SQLSTATE[08006] no answer" > "$FAKE/check-says"; reason="SQLSTATE[08006] no answer" ;;
    esac
    run restore "$backup" --yes
    expect "a check that fails stops the restore ($name)" "1 convoy=-- tuesday  running running running " "$STATUS $(databases) $(states)"
    expect_part "with the reason" "$reason" "$OUT"
done
with_backup
ask restore --undo
expect_part "without a database to put back it doesn't ask either" "there's no database from before a restore" "${OUT%%Restore it?*}"
run restore "$backup" --yes
echo "psql: error: connection refused" > "$FAKE/psql-error"
run restore --undo --yes
expect "and --undo" "1 convoy=-- monday convoy_before_restore=-- tuesday " "$STATUS $(databases)"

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
echo "docker: Error response from daemon: manifest unknown" > "$FAKE/image-error"
run restore "$backup" --yes
expect "a release whose image isn't there" "$untouched " "$STATUS $(databases) $(changed)"
expect_part "gives Docker's reason" "manifest unknown" "$OUT"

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
