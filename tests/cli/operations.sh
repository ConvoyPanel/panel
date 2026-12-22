#!/usr/bin/env bash
#
# Checks what `convoy up`, `down`, `backup` and `upgrade` do with arguments they
# don't take, a host port another program holds, a `$` in .env, an edited
# compose.yml and a queue that doesn't empty (docker/convoy). Run from anywhere:
# tests/cli/operations.sh
#
# The functions are sourced, with docker replaced by a function that records
# its arguments and answers from the variables below.

# shellcheck disable=SC2016 # .env values with a $, on purpose.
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

expect_part() {
    local name="$1" want="$2" got="$3"
    if [[ "$got" == *"$want"* ]]; then
        pass "$name"
    else
        fail "$name"
        printf '  want text containing: %s\n  got: %s\n' "$want" "$got" >&2
    fi
}

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
mkdir -p "$work/install"
cp "$here/../../compose.yml" "$work/install/compose.yml"
: > "$work/install/.env"
export CONVOY_DIR="$work/install"
CALLS="$work/calls"

# PORTS is what docker inspect says of the web container: how many ports it
# should publish, then the ones it does. UP is the status of `compose up`.
PORTS="3 80,443,443," UP=0 HOLDER="" JOBS=""
docker() {
    printf '%s\n' "$*" >> "$CALLS"
    case "$*" in
        "compose ps "*) echo "id-${!#}" ;;
        "compose up "*) return "$UP" ;;
        "compose config") printf 'services:\n  web:\n    ports:\n      - mode: ingress\n        published: "80"\n      - mode: ingress\n        published: "443"\n      - published: "443"\n  relay:\n    image: x\nnetworks:\n  default: null\n' ;;
        *".HostConfig.PortBindings"*) printf '%s\n' "$PORTS" ;;
        *"JOB "*) printf '%s' "$JOBS" ;;
    esac
}
ss() { [[ "$*" != *":80" ]] || printf '%s' "$HOLDER"; }

# Runs the convoy command, leaving what it printed in OUT and its exit status
# in STATUS.
run() {
    : > "$CALLS"
    STATUS=0
    OUT="$( ( main "$@" ) 2>&1 < /dev/null )" || STATUS=$?
}
changed() { grep -E '^compose (up|down|stop|rm|pull|exec)' "$CALLS" | tr '\n' ';'; }

for command in "upgrade --help" "up -h" "down --help" "backup --help" "horizon --help"; do
    # shellcheck disable=SC2086 # Two words on purpose.
    run $command
    expect "convoy $command only prints help" "0 " "$STATUS $(changed)"
    expect_part "convoy $command says what it does" "convoy ${command% *} -- " "$OUT"
done
run up web
expect "convoy up web starts nothing" "1 " "$STATUS $(changed)"
expect_part "and names the command for it" "convoy restart web" "$OUT"
run down -v
expect "convoy down -v stops nothing" "1 " "$STATUS $(changed)"
expect_part "and says how to delete the volumes" "docker compose down -v" "$OUT"
run backup --to /tmp
expect "convoy backup --to makes no backup" "1 " "$STATUS $(changed)"

run up
expect "convoy up starts the stack" "0 compose up -d --remove-orphans;" "$STATUS $(changed)"
PORTS="0 " run up
expect "a web service that publishes nothing is left alone" "0 compose up -d --remove-orphans;" "$STATUS $(changed)"

# Docker can start the container without its ports once another program has
# them. A container like that is replaced, and `up` fails while they're taken.
HOLDER='LISTEN 0 511 *:80 *:* users:(("apache2",pid=812,fd=4),("apache2",pid=811,fd=4))'
PORTS="3 "
run up
expect "a panel without its ports is created again" "compose rm -f -s web;compose up -d --remove-orphans;" "$(changed)"
expect "and the command fails while they're taken" 1 "$STATUS"
expect_part "naming the port and the program" "is using port 80 (used by apache2)" "$OUT"
run upgrade
expect "an upgrade then stops before it changes anything" "1 " "$STATUS $(changed)"
PORTS="3 80,443,443," UP=1 run up
expect_part "so does an up Docker fails" "is using port 80 (used by apache2)" "$OUT"
UP=0 HOLDER="" PORTS="3 80,443,443,"

cd "$work/install" || exit 1
dollars() { printf '%s\n' "$@" > .env; warn_env_dollars .env 2>&1; }
expect_part "a \$ Compose would cut is named" "DB_PASSWORD in .env has a \$" "$(dollars 'DB_PASSWORD=Ext$Pg9-Pass')"
expect_part "in double quotes too" "A='...'" "$(dollars 'A="x$y"')"
expect_part "and with braces" "without \$y" "$(dollars 'A=x${y}')"
expect "single quotes are fine" "" "$(dollars "A='Ext\$Pg9-Pass'")"
expect "so is \$\$" "" "$(dollars 'A=Ext$$Pg9-Pass')"
expect "a reference to another key" "" "$(dollars 'APP_NAME=Convoy' 'MAIL_FROM_NAME="${APP_NAME}"')"
expect "a default" "" "$(dollars 'A=${NOPE:-x}')"
expect "a comment" "" "$(dollars '# costs $five' 'A=x # $five')"
expect "and a \$ no name follows" "" "$(dollars 'A=x$9$' 'B=')"
: > .env

# An edited compose.yml keeps its edits, and its relay moves with the release.
new="$work/new.yml"
sed -E 's/(CONVOY_ANCHOR_VERSION:-)[^}]*/\19.9.9/' "$here/../../compose.yml" > "$new"
sed -i '1i # my edit' compose.yml
cp compose.yml "$work/edited.yml"
out="$(update_relay_version "$new" 2>&1)"
expect_part "the relay's version moves" "Moved the relay in compose.yml to Anchor 9.9.9" "$out"
expect "and nothing else does" "2" "$(diff "$work/edited.yml" compose.yml | grep -c '^[<>]')"
expect "a file that's already there stays quiet" "" "$(update_relay_version "$new" 2>&1)"
sed -i 's#ghcr.io/convoypanel/anchor#mirror.example/anchor#; s/9\.9\.9/0.0.1/' compose.yml
cp compose.yml "$work/edited.yml"
expect_part "another image is only reported" "runs an image you chose" "$(update_relay_version "$new" 2>&1)"
expect "and kept" "" "$(diff "$work/edited.yml" compose.yml)"

# An upgrade across majors says what it waits for and how to clear it.
queue_size() { echo 3; }
sleep() { :; }
JOBS=$'JOB 2 MonitorBackupJob\nJOB 1 BuildServerJob\n'
expect "the queued jobs are listed" "2 MonitorBackupJob and 1 BuildServerJob" "$(queue_jobs worker)"
UPGRADE_QUEUE_TIMEOUT=2
out="$( ( queue_empty_or_die "Convoy 5.0.2" "Convoy 6.0.0" ) 2>&1 )"
expect_part "while it waits" "Still queued: 2 MonitorBackupJob and 1 BuildServerJob" "$out"
expect_part "and when it gives up" "still has 3 queued jobs after 0 minutes (2 MonitorBackupJob and 1 BuildServerJob)" "$out"
expect_part "with the command that clears them" "convoy artisan horizon:clear --queue=default --force" "$out"

if (( failures > 0 )); then
    printf '\n%d case(s) failed\n' "$failures" >&2
    exit 1
fi
