#!/usr/bin/env bash
#
# A Docker for the convoy command's tests, sourced after docker/convoy: one
# install whose containers and images are files in $FAKE, so a command run in a
# subshell changes the same stack the next one sees. Calls that change
# something are recorded in $CALLS.

# shellcheck disable=SC2034,SC2154 # Read by the tests that source this, or set by them.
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

expect_not() {
    local name="$1" unwanted="$2" got="$3"
    if [[ "$got" != *"$unwanted"* ]]; then
        pass "$name"
    else
        fail "$name"
        printf '  want text without: %s\n  got: %s\n' "$unwanted" "$got" >&2
    fi
}

finish() {
    if (( failures > 0 )); then
        printf '\n%d case(s) failed\n' "$failures" >&2
        exit 1
    fi
}

work="$(mktemp -d)"
trap 'rm -rf "${work:?}"' EXIT
CALLS="$work/calls"
INSTALLS=0

SERVICES=(web worker scheduler postgres redis relay)
PANEL=ghcr.io/convoypanel/panel ANCHOR=ghcr.io/convoypanel/anchor

# What a test sets to change how the next command goes.
PORTS="3 80,443,443,"    # docker inspect: ports the web container should publish, then does
UP_FAILS=0               # `compose up` fails this many times
HOLDER=""                # what ss says of port 80
FREE=50000               # free megabytes
HEALTH=healthy           # health of a running container
RESTARTS=0
PULL_FAILS=0 MANIFEST="manifest unknown"
REGISTRY=""              # images it has, one word each; asking for any other says MANIFEST
JOBS=""                  # queued jobs, by name
QUEUE_SIZE=0             # and how many
RUNNING_JOBS=0           # what counting the reserved jobs says, one word per call
DUMP=$'CREATE TABLE users ();\n--\n-- PostgreSQL database dump complete\n--\n\n\\unrestrict x'
KEY="c2VlZA==" NEXT_KEY=""
KEY_ERROR=""             # why the key can't be read
RUNNING_URL=https://panel.example.com # what the running panel was started with
STRANDED=""              # what it says of accounts whose passkeys a move breaks
CERTIFICATE=1            # whether the panel answers with a trusted certificate

# image NAME ID VERSION: an image on this machine, with an empty NAME for one
# whose tag has moved on.
image() {
    printf '%s\n' "$3" > "$FAKE/images/$2"
    [[ -z "$1" ]] || printf '%s\n' "$2" > "$FAKE/tags/${1//\//_}"
}
id_of_tag() { cat "$FAKE/tags/${1//\//_}" 2>/dev/null; }

# A fresh, running install of Convoy 6.0.0 with Anchor 0.1.0.
new_install() {
    local service
    INSTALLS=$(( INSTALLS + 1 ))
    FAKE="$work/$INSTALLS/docker"
    export CONVOY_DIR="$work/$INSTALLS/install"
    mkdir -p "$FAKE"/{state,image,name,env,id,log,tags,images,lost,shipped} "$CONVOY_DIR"
    cp "$here/../../compose.yml" "$CONVOY_DIR/compose.yml"
    printf '%s\n' APP_URL=https://panel.example.com APP_DOMAIN=panel.example.com \
        CONVOY_VERSION=6 CONVOY_RELAY_TOKEN=x CACHE_STORE=redis > "$CONVOY_DIR/.env"
    image "$PANEL:6" sha256:panel600 6.0.0
    image "$ANCHOR:0.1.0" sha256:anchor010 0.1.0
    for service in "${SERVICES[@]}"; do put "$service" running; done
}

wanted_image() {
    case "$1" in
        web|worker|scheduler) printf '%s:%s' "$PANEL" "$(env_get "$CONVOY_DIR/.env" CONVOY_VERSION)" ;;
        relay) printf '%s:%s' "$ANCHOR" "$(cat "$FAKE/anchor" 2>/dev/null || echo 0.1.0)" ;;
        *) printf '%s:1' "$1" ;;
    esac
}

# put SERVICE STATE: its container, with what's configured now.
put() {
    printf '%s\n' "$2" > "$FAKE/state/$1"
    [[ -s "$FAKE/id/$1" ]] || printf '%s-1\n' "$1" > "$FAKE/id/$1"
    id_of_tag "$(wanted_image "$1")" > "$FAKE/image/$1"
    wanted_image "$1" > "$FAKE/name/$1"
    cksum < "$CONVOY_DIR/.env" > "$FAKE/env/$1"
}
state() { cat "$FAKE/state/$1" 2>/dev/null; }
service_of() { basename "$(grep -lx -- "$1" "$FAKE"/id/* 2>/dev/null | head -n 1)"; }
known() { [[ -s "$FAKE/id/$1" ]]; }

# A removed container has an empty id.
take_away() {
    local service
    for service in "$@"; do
        printf '' > "$FAKE/id/$service"
        printf 'gone\n' > "$FAKE/state/$service"
        printf '' > "$FAKE/image/$service"
    done
}

fake_up() {
    local service fails
    fails="$(cat "$FAKE/up-fails" 2>/dev/null || echo "$UP_FAILS")"
    if (( fails > 0 )); then
        echo $(( fails - 1 )) > "$FAKE/up-fails"
        echo "Error response from daemon: it failed" >&2
        return 1
    fi
    (( $# )) || set -- "${SERVICES[@]}"
    for service in "$@"; do
        # Compose makes a new container for new settings or another image.
        if [[ "$(cat "$FAKE/env/$service" 2>/dev/null)" != "$(cksum < "$CONVOY_DIR/.env")" ||
              "$(cat "$FAKE/image/$service" 2>/dev/null)" != "$(id_of_tag "$(wanted_image "$service")")" ]]; then
            printf '%s-%s\n' "$service" "$RANDOM$RANDOM" > "$FAKE/id/$service"
        fi
        put "$service" running
    done
}

fake_compose() {
    local command="$1" service words=() word all=0
    shift
    case "$command" in
        config)
            if [[ "${1:-}" == --services ]]; then printf '%s\n' "${SERVICES[@]}"; return; fi
            printf 'services:\n'
            for service in "${SERVICES[@]}"; do
                printf '  %s:\n    image: %s\n' "$service" "$(wanted_image "$service")"
                [[ "$service" != web ]] || printf '    ports:\n      - mode: ingress\n        published: "80"\n      - mode: ingress\n        published: "443"\n      - published: "443"\n'
            done
            printf 'networks:\n  default: null\n' ;;
        ps)
            for word in "$@"; do
                case "$word" in
                    -a) all=1 ;;
                    -*|running) ;;
                    *) words+=("$word") ;;
                esac
            done
            (( ${#words[@]} )) || words=("${SERVICES[@]}")
            for service in "${words[@]}"; do
                known "$service" || continue
                if [[ $all == 1 || "$(state "$service")" == running ]]; then cat "$FAKE/id/$service"; fi
            done ;;
        port) echo 0.0.0.0:443 ;;
        logs) cat "$FAKE/log/${!#}" 2>/dev/null || true ;;
        pull)
            if (( PULL_FAILS )); then
                echo "Error: failed to resolve reference" >&2
                return 1
            fi
            [[ ! -x "$FAKE/on-pull" ]] || "$FAKE/on-pull" ;;
        up)
            while [[ "${1:-}" == -* ]]; do shift; done
            fake_up "$@" ;;
        down) take_away "${SERVICES[@]}" ;;
        rm) while [[ "${1:-}" == -* ]]; do shift; done
            take_away "$@" ;;
        stop|start|restart)
            [[ "${1:-}" != --timeout ]] || shift 2
            [[ ! -e "$FAKE/fail-$command" ]] || return 1
            for service in "$@"; do
                if [[ "$command" == stop ]]; then echo exited; else echo running; fi > "$FAKE/state/$service"
                # Horizon only remembers that it's paused until it stops.
                [[ "$service" != worker ]] || echo running > "$FAKE/horizon"
            done ;;
        run) fake_run "$@" ;;
        exec) fake_exec "$@" ;;
    esac
}

# shellcheck disable=SC2016 # The panel's own scripts, as docker/convoy sends them.
fake_run() {
    case "$*" in
        *" cat web $IMAGE_APP_DIR/compose.yml") cat "$FAKE/new-compose.yml" 2>/dev/null || cat "$here/../../compose.yml" ;;
        *" cat web "*) return 1 ;;
        *redis-check-aof*) [[ ! -e "$FAKE/redis-broken" ]] ;;
        *maintenance:check-database*)
            cat "$FAKE/check-says" 2>/dev/null
            return "$(cat "$FAKE/check-status" 2>/dev/null || echo 0)" ;;
        *storage/tls/own*)
            cat > "$FAKE/own-certificate"
            cat "$FAKE/own-says" 2>/dev/null
            return "$(cat "$FAKE/own-status" 2>/dev/null || echo 0)" ;;
        *'cat > "storage/anchor/$1"'*) cat > "$FAKE/restored-${!#}" ;;
        *) fake_exec "$@" ;;
    esac
}

fake_exec() {
    local left
    case "$*" in
        *pg_dump*)
            printf '%s\n' "$DUMP"
            if [[ -e "$FAKE/dump-error" ]]; then cat "$FAKE/dump-error" >&2; return 1; fi ;;
        *storage/anchor/identity*)
            if [[ -n "$KEY_ERROR" ]]; then printf '%s\n' "$KEY_ERROR" >&2; return 1; fi
            if [[ "$*" == *identity.key ]]; then left="$KEY"; else left="$NEXT_KEY"; fi
            [[ -n "$left" ]] || return 44
            printf '%s\n' "$left" ;;
        *horizon:pause*) echo paused > "$FAKE/horizon" ;;
        *horizon:continue*) echo running > "$FAKE/horizon" ;;
        *horizon:status*) echo "Horizon is $(cat "$FAKE/horizon" 2>/dev/null || echo running)." ;;
        *":reserved', time()"*)
            left="$(cat "$FAKE/running-jobs" 2>/dev/null || echo "$RUNNING_JOBS")"
            printf '%s\n' "${left%% *}"
            [[ "$left" != *" "* ]] || echo "${left#* }" > "$FAKE/running-jobs" ;;
        *"JOB "*) printf '%s' "$JOBS" ;;
        *"Queue::size"*) echo "$QUEUE_SIZE" ;;
        *config/app.php) printf "    'version' => '%s',\n" "$(cat "$FAKE/images/$(cat "$FAKE/image/web")")" ;;
        *users:check-passkeys*) [[ "$STRANDED" != none ]] || return 1; printf '%s' "$STRANDED" ;;
        *psql*) fake_psql "$@" ;;
    esac
}
# The migrations of DATABASE, which a test writes to $FAKE/ran-DATABASE. Without
# that it has one that every release has.
fake_migrations() { cat "$FAKE/ran-$1" 2>/dev/null || echo 2014_10_12_000000_create_users_table; }
# tests/cli/restore.sh has its own.
fake_psql() {
    if [[ -e "$FAKE/psql-error" ]]; then cat "$FAKE/psql-error" >&2; return 2; fi
    case "$*" in
        *"to_regclass('public.migrations')"*) echo t ;;
        *"SELECT migration FROM migrations"*) fake_migrations convoy ;;
    esac
}

docker() {
    local service id
    case "$1 ${2:-}" in
        "compose config"|"compose ps"|"compose port"|"compose logs") ;;
        "compose run"|"compose exec") printf '%s\n' "$(tr '\n' ' ' <<<"$*" | cut -c1-200)" >> "$CALLS" ;;
        "image rm"|"volume rm"|compose*) printf '%s\n' "$*" >> "$CALLS" ;;
    esac
    case "$1" in
        compose) shift; fake_compose "$@" ;;
        info) return 1 ;;
        manifest)
            [[ " $REGISTRY " != *" $3 "* ]] || return 0
            printf '%s\n' "$MANIFEST" >&2
            return 1 ;;
        images)
            if [[ "${!#}" == *anchor ]]; then id=anchor; else id=panel; fi
            find "$FAKE/images" -name "sha256:$id*" -printf '%f\n' ;;
        run)
            # run --rm --network none --entrypoint cat IMAGE FILE, or sh IMAGE -c SCRIPT
            # with the panel's own files, or those in $FAKE/panel.
            id="$7"
            if [[ "$6" == sh ]]; then
                if [[ -e "$FAKE/image-error" ]]; then cat "$FAKE/image-error" >&2; return 125; fi
                id="$here/../.."
                [[ ! -e "$FAKE/panel" ]] || id="$FAKE/panel"
                sh -c "${9//"$IMAGE_APP_DIR"/$id}"
                return
            fi
            [[ -e "$FAKE/images/$id" ]] || id="$(id_of_tag "$7")"
            case "$8" in
                *config/app.php) printf "    'version' => '%s',\n" "$(cat "$FAKE/images/$id" 2>/dev/null)" ;;
                *compose.yml) cat "$FAKE/shipped/$id" 2>/dev/null ;;
            esac ;;
        ps)
            service="$(service_of "${4#id=}")"
            case "$(state "$service")" in
                running) echo "running Up 3 minutes ($HEALTH)" ;;
                exited) echo "exited Exited (137) 2 minutes ago" ;;
            esac ;;
        image)
            case "$2" in
                rm) [[ -e "$FAKE/images/$3" ]] ;;
                inspect)
                    id="$5"
                    [[ -e "$FAKE/images/$id" ]] || id="$(id_of_tag "$5")"
                    [[ -n "$id" ]] || return 1
                    if [[ "$4" == *version* ]]; then cat "$FAKE/images/$id"; else printf '%s\n' "$id"; fi ;;
            esac ;;
        inspect)
            [[ -n "${4:-}" ]] || return 1
            service="$(service_of "$4")"
            case "$3" in
                *PortBindings*) printf '%s\n' "$PORTS" ;;
                "{{.Config.Image}}") cat "$FAKE/name/$service" ;;
                "{{.Image}}") cat "$FAKE/image/$service" ;;
                "{{.Image}} "*) printf '%s %s\n' "$(cat "$FAKE/image/$service")" "$HEALTH" ;;
                "{{.RestartCount}}") echo "$RESTARTS" ;;
                "{{.State.Status}}") if [[ -e "$FAKE/lost/$service" ]]; then echo exited; else state "$service"; fi ;;
                "{{.State.Status}} "*) printf '%s %s %s\n' "$(state "$service")" "$(cat "$FAKE/restarts-$service" 2>/dev/null || echo "$RESTARTS")" "$(cat "$FAKE/health-$service" 2>/dev/null || echo "$HEALTH")" ;;
                *Mounts*) echo convoy_anchor-data ;;
                *Config.Env*) printf 'PATH=/bin\nAPP_URL=%s\n' "$RUNNING_URL" ;;
                *HostPort*) [[ "$service" != web ]] || echo "80 443 443 " ;;
            esac ;;
    esac
}
ss() { [[ "$*" != *":80" ]] || printf '%s' "$HOLDER"; }
free_mb() { printf '%s\n' "$FREE"; }
curl() { (( CERTIFICATE )); }
sleep() { [[ ! -x "$FAKE/on-sleep" ]] || "$FAKE/on-sleep"; }

# Runs the convoy command, leaving what it printed in OUT and its exit status
# in STATUS.
run() {
    printf '' > "$CALLS"
    # Not "|| STATUS=$?", which would turn set -e off inside.
    OUT="$( ( set -e; main "$@" ) 2>&1 < /dev/null )"
    STATUS=$?
}

# The calls that change the stack, as "up -d --remove-orphans;stop web;".
changed() { sed -nE 's/^compose ((up|down|stop|start|rm|pull|restart)( .*)?)$/\1/p' "$CALLS" | tr '\n' ';'; }
