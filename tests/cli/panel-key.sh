#!/usr/bin/env bash
#
# Checks `convoy panel-key`, `convoy enrollment-command` and that `convoy
# backup` keeps the panel's identity key with the dump (docker/convoy). Run
# from anywhere: tests/cli/panel-key.sh
#
# Every node and relay pins the panel's key, so a backup without it restores
# a panel that has to enroll them all again.
#
# The functions are sourced, with docker replaced by a function that records
# its arguments and answers from the variables below.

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

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
mkdir -p "$work/install"
printf 'services:\n  web:\n    image: x\n  worker:\n    image: x\n' > "$work/install/compose.yml"
: > "$work/install/.env"
export CONVOY_DIR="$work/install"
CALLS="$work/calls"

# What the containers hold: the key files in the web container's storage, and
# which services are running.
KEY="" NEXT_KEY="" RUNNING="web worker scheduler postgres redis"
docker() {
    local quoted
    quoted="$(printf '%q ' "$@")"
    printf '%s\n' "${quoted% }" >> "$CALLS"
    case "$*" in
        "compose ps -q --status running "*)
            [[ " $RUNNING " == *" ${!#} "* ]] && echo "id-${!#}"
            return 0 ;;
        "compose config --services") printf '%s\n' web worker scheduler postgres redis ;;
        "compose exec -T postgres pg_dump "*) echo "-- PostgreSQL database dump complete" ;;
        *" storage/anchor/identity.key") [[ -n "$KEY" ]] && printf '%s\n' "$KEY" || return 44 ;;
        *" storage/anchor/identity.next.key") [[ -n "$NEXT_KEY" ]] && printf '%s\n' "$NEXT_KEY" || return 44 ;;
    esac
    return 0
}

# Runs the convoy command and prints the last docker call it made.
ran() {
    : > "$CALLS"
    ( main "$@" ) > /dev/null 2>&1 < /dev/null
    tail -n 1 "$CALLS"
}

expect "panel-key shows the key through Artisan" \
    "compose exec -T web php artisan anchor:panel-key" "$(ran panel-key)"
expect "panel-key passes on the action and --force" \
    "compose exec -T web php artisan anchor:panel-key retire --force" "$(ran panel-key retire --force)"
expect "enrollment-command names the node" \
    "compose exec -T web php artisan anchor:enrollment-command pve-07" "$(ran enrollment-command pve-07)"
expect "enrollment-command keeps a name with spaces whole" \
    "compose exec -T web php artisan anchor:enrollment-command --new Rack\\ 4" "$(ran enrollment-command --new 'Rack 4')"
expect "it reaches Artisan when only the panel is down" \
    "compose run --rm --no-deps -T --entrypoint /usr/bin/env web php artisan anchor:panel-key" \
    "$(RUNNING='postgres redis' ran panel-key)"

backups() { find "$work/install/backups" -maxdepth 1 -type f -name 'convoy-*' -printf '%f\n' 2>/dev/null | sed -E 's/^convoy-[0-9TZ]+//' | sort | tr '\n' ' '; }
key_of() { cat "$work/install/backups/"convoy-*"$1" 2>/dev/null; }

KEY="c2VlZA==" NEXT_KEY=""
ran backup > /dev/null
expect "a backup keeps the key next to the dump" ".identity.key .sql.gz " "$(backups)"
expect "with the key's contents" "c2VlZA==" "$(key_of .identity.key)"
expect "readable by its owner alone" "600" "$(stat -c '%a' "$work/install/backups/"convoy-*.identity.key)"

rm -rf "$work/install/backups"
KEY="c2VlZA==" NEXT_KEY="bmV4dA=="
ran backup > /dev/null
expect "a rotation's new key goes with it" ".identity.key .identity.next.key .sql.gz " "$(backups)"
expect "with its contents" "bmV4dA==" "$(key_of .identity.next.key)"

rm -rf "$work/install/backups"
KEY="" NEXT_KEY=""
ran backup > /dev/null
expect "a release from before the key leaves just the dump" ".sql.gz " "$(backups)"

rm -rf "$work/install/backups"
KEY="c2VlZA==" RUNNING="postgres redis"
expect "the key is read from a throwaway container while the panel is down" \
    "compose run --rm --no-deps -T --entrypoint /usr/bin/env web sh -c" "$(ran backup | cut -d ' ' -f 1-10)"
expect "and kept" ".identity.key .sql.gz " "$(backups)"

: > "$CALLS"
( cd "$work/install" && main backup ) > "$work/stdout" 2> /dev/null < /dev/null
expect "stdout still carries only the dump's path" "1" "$(grep -c . "$work/stdout")"

if (( failures > 0 )); then
    printf '\n%d case(s) failed\n' "$failures" >&2
    exit 1
fi
