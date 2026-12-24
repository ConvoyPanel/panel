#!/usr/bin/env bash
#
# Checks that the bundled Redis comes back after a full disk with everything it
# had, using the command and the healthcheck from compose.yml, and that
# `convoy` carries the same repair for installs with a compose.yml of their
# own (docker/convoy). Needs Docker. Run from anywhere: tests/cli/redis.sh
#
# After a rewrite of its append-only file, Redis 8 leaves a run of zero bytes
# where a write failed for lack of space, and can't read the file at its next
# start. Here the data is on a tmpfs that starts out too small and is grown
# when the disk is meant to have room again, which takes SYS_ADMIN in the
# container.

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
# NAME, then a command that has to succeed.
check() {
    local name="$1"
    shift
    if "$@"; then pass "$name"; else fail "$name"; fi
}

# The script under KEY ("command" or "test") of the redis service, as the
# container gets it: without the indent, and with $$ as $.
script_of() {
    awk -v key="$1:" '
        /^  [^ #]/ { redis = ($1 == "redis:") }
        redis && !found && $1 == key { found = 1; next }
        found && !block && $0 ~ /- \|$/ { block = 1; match($0, /[^ ]/); indent = RSTART + 1; next }
        block { match($0, /[^ ]/); if (RSTART && RSTART <= indent) exit; print substr($0, indent + 1) }
    ' "$here/../../compose.yml" | sed 's/\$\$/$/g'
}
start="$(script_of command)"
health="$(script_of test)"
expect "convoy has the same repair as compose.yml" \
    "$(sed '$d' <<<"$start")" "$(redis_repair_script)"

container="convoy-redis-test-$$"
trap 'docker stop -t 1 "$container" >/dev/null 2>&1' EXIT
docker run -d --rm --name "$container" --cap-add SYS_ADMIN --security-opt apparmor=unconfined \
    --tmpfs /data:size=100k,mode=777 redis:8-alpine sleep 600 >/dev/null \
    || { fail "a Redis container starts"; exit 1; }

inside() { docker exec "$container" "$@"; }
redis() { inside redis-cli "$@" | tr -d '\r'; }
start_redis() {
    local tries=0
    docker exec -d "$container" sh -c "($start) >> /proc/1/fd/1 2>&1"
    until [[ "$(redis ping 2>/dev/null)" == PONG ]]; do
        (( tries++ < 40 )) || return 1
        sleep 0.25
    done
}
stop_redis() {
    redis shutdown >/dev/null 2>&1
    sleep 0.5
}
# What the panel writes: jobs, and values with zero bytes in them, which PHP's
# serializer puts around the names of private properties. Stops after COUNT
# jobs or once Redis refuses them for a full disk.
# shellcheck disable=SC2016 # Expanded in the container.
write_jobs() {
    inside sh -c '
        i=0
        while [ "$i" -lt "$1" ]; do
            i=$((i + 1))
            printf "RPUSH jobs %s-%0300d\r\n*3\r\n\$3\r\nSET\r\n\$8\r\ncache:%d\r\n\$8\r\n\000*\000a\000*\0009\r\n" "$2" "$i" "$((i % 90 + 10))" \
                | nc -w 1 127.0.0.1 6379 | grep -q MISCONF && exit
        done' sh "$1" "$2"
}
fill_disk() { write_jobs 20000 "$1"; }
grow_disk_to() { inside mount -o "remount,size=$1" /data; sleep 1.5; }
contents() { redis lrange jobs 0 -1 | cksum; }
readable() { inside sh -c 'cd /data/appendonlydir && redis-check-aof appendonly.aof.manifest' >/dev/null 2>&1; }
damaged() { ! readable; }
rewrites() { docker logs "$container" 2>&1 | grep -c 'Background AOF rewrite finished successfully'; }

check "Redis starts without any data" start_redis
write_jobs 5 first
redis bgrewriteaof >/dev/null
sleep 1.5
fill_disk before
check "a full disk is noticed" grep -q 'MISCONF' <<<"$(redis set x y)"
grow_disk_to 400k
write_jobs 3 after
check "and damages the file" damaged

before="$(redis llen jobs) $(contents)"
stop_redis
check "Redis starts again" start_redis
expect "with every job it had" "$before" "$(redis llen jobs) $(contents)"
expect "and says what it cut" 1 "$(docker logs "$container" 2>&1 | grep -c 'damaged bytes, left by a full disk')"

# While Redis runs, the healthcheck finds the hole and has the file rewritten.
redis bgrewriteaof >/dev/null
sleep 1.5
finished="$(rewrites)"
inside sh -c "$health" >/dev/null
sleep 1
expect "the healthcheck leaves a good file alone" "$finished" "$(rewrites)"
fill_disk again
grow_disk_to 1m
check "a second full disk damages it again" damaged
before="$(redis llen jobs) $(contents)"
inside sh -c "$health" >/dev/null
expect "the healthcheck passes" 0 "$?"
sleep 1.5
check "and has the file rewritten" readable
expect "with the same jobs" "$before" "$(redis llen jobs) $(contents)"

# Two full disks with no repair in between. The second one also cuts off the
# end of what was written before it, which is lost.
for size in 1500k 4m; do
    fill_disk "$size"
    grow_disk_to "$size"
    write_jobs 3 "after-$size"
done
check "so do two in a row" damaged
jobs="$(redis llen jobs)"
stop_redis
check "Redis starts after those too" start_redis
left="$(redis llen jobs)"
check "with all but a few jobs ($left of $jobs)" test "$((jobs - left))" -le 5

if (( failures > 0 )); then
    printf '\n%d case(s) failed\n' "$failures" >&2
    exit 1
fi
