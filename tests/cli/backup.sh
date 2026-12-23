#!/usr/bin/env bash
#
# Checks that `convoy backup` and `convoy upgrade` tell the bundled database
# from an external one (docker/convoy). Run from anywhere: tests/cli/backup.sh
#
# They used to pipe Compose's list of services into grep -q. grep stops at the
# first match, Compose was killed by SIGPIPE while it still had services to
# print, and pipefail turned that into "no bundled database".

set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# shellcheck source=docker/convoy
source "$here/../../docker/convoy"
set +e

failures=0
fail() { printf 'FAIL: %s\n' "$*" >&2; failures=$(( failures + 1 )); }
pass() { printf 'ok:   %s\n' "$*"; }

# Prints the services one at a time, as Compose does, and dies of SIGPIPE like
# it when nothing reads the rest.
SERVICES="postgres redis scheduler web worker"
STATUS=0
compose() {
    local service
    (( STATUS == 0 )) || { echo "yaml: line 3: did not find expected key" >&2; return "$STATUS"; }
    for service in $SERVICES; do
        bash -c 'echo "$0"' "$service" || return 141
        sleep 0.02
    done
}

missed=0
for _ in 1 2 3 4 5; do
    ( bundled_postgres ) || missed=$(( missed + 1 ))
done
if (( missed == 0 )); then
    pass "the bundled database is recognized every time"
else
    fail "the bundled database was taken for an external one $missed times out of 5"
fi

SERVICES="redis scheduler web worker"
if ( bundled_postgres ); then
    fail "an install without the postgres service has an external database"
else
    pass "an install without the postgres service has an external database"
fi

STATUS=15
out="$( ( bundled_postgres ) 2>&1 )"
if [[ "$out" == *"couldn't read this install's configuration: yaml: line 3"* ]]; then
    pass "a configuration Compose can't read is an error"
else
    fail "a configuration Compose can't read is an error"
    printf '  got: %s\n' "$out" >&2
fi

if (( failures > 0 )); then
    printf '\n%d case(s) failed\n' "$failures" >&2
    exit 1
fi
