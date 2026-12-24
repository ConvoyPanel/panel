#!/usr/bin/env bash
#
# Checks the docker calls `convoy artisan`, `convoy shell` and `convoy upgrade`
# make for each kind of caller and state of the stack (docker/convoy). Run from
# anywhere: tests/cli/tty.sh
#
# Artisan only asks for input when its stdin is a terminal, so the command has
# to give the container one exactly when the caller has one. Getting this wrong
# doesn't fail loudly: `convoy artisan users:create` printed "Required." under
# 6.0.0-alpha.1 because every call got -T.
#
# docker is replaced by a stub that records its arguments, and script(1) gives
# the command a terminal where a case needs one.

set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
convoy="$(cd "$here/../../docker" && pwd)/convoy"

failures=0
fail() { printf 'FAIL: %s\n' "$*" >&2; failures=$(( failures + 1 )); }
pass() { printf 'ok:   %s\n' "$*"; }

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

mkdir -p "$work/bin" "$work/install"
ln -s "$convoy" "$work/bin/convoy"
printf 'services:\n  web:\n    image: x\n  worker:\n    image: x\n' > "$work/install/compose.yml"

# A stand-in for docker. `compose ps ... SERVICE` reports SERVICE running when
# it's in STUB_RUNNING. Every container runs image STUB_CURRENT, and every
# image Compose names is STUB_PULLED. Calls that change something are recorded
# as one line of arguments; `compose stop` fails, so an upgrade that gets that
# far stops there.
cat > "$work/bin/docker" <<'STUB'
#!/usr/bin/env bash
case "$1 $2 $3" in
    "compose ps "*)
        [[ " ${STUB_RUNNING-web worker scheduler postgres redis} " == *" ${!#} "* ]] && echo "id-${!#}"
        exit 0 ;;
    "compose config --services")
        printf '%s\n' web worker scheduler postgres redis
        exit 0 ;;
    "compose config ")
        printf 'name: convoy\nservices:\n'
        for service in web worker scheduler; do
            printf '  %s:\n    command: x\n    image: ghcr.io/convoypanel/panel:6\n' "$service"
        done
        printf 'networks:\n  default:\n'
        exit 0 ;;
    "image inspect -f") echo "${STUB_PULLED:-sha256:new}"; exit 0 ;;
    "inspect -f {{range .Config.Env}}{{println .}}{{end}}") echo "APP_URL=${STUB_URL:-}"; exit 0 ;;
    "inspect -f {{.State.Status}} {{.RestartCount}} {{if .State.Health}}{{.State.Health.Status}}{{end}}") echo "running 0 healthy"; exit 0 ;;
    "inspect -f {{.Image}}") echo "${STUB_CURRENT:-sha256:new}"; exit 0 ;;
    "inspect -f {{.Image}} {{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}")
        echo "${STUB_CURRENT:-sha256:new} ${STUB_HEALTH:-healthy}"; exit 0 ;;
esac
if [[ "$1 $2" == "compose exec" && "$*" == *config/app.php ]]; then
    echo "    'version' => '6.0.0-alpha.2',"
    exit 0
fi
if [[ "$*" == "compose exec -T web php artisan users:check-passkeys panel.example.com" ]]; then
    echo "3 accounts have a passkey as their only second step and will need a recovery code, including sam@example.com."
    exit 0
fi
printf '%s\n' "$*" >> "$STUB_LOG"
[[ "$1 $2" == "compose stop" ]] && exit 1
exit 0
STUB
chmod +x "$work/bin/docker"
: > "$work/install/.env"

export PATH="$work/bin:$PATH" CONVOY_DIR="$work/install" STUB_LOG="$work/calls"

# Runs a shell snippet under a terminal or not, and prints the docker calls it
# made. What the snippet itself printed is left in $work/out.
call() {
    local mode="$1" snippet="$2"
    : > "$STUB_LOG"
    case "$mode" in
        tty)    script -qec "$snippet" /dev/null > "$work/out" 2>&1 || true ;;
        no-tty) bash -c "$snippet" < /dev/null > "$work/out" 2>&1 || true ;;
    esac
    cat "$STUB_LOG"
}

said() { tr -d '\r' < "$work/out"; }

expect_said() {
    local name="$1" want="$2"
    if said | grep -qF -- "$want"; then
        pass "$name"
    else
        fail "$name"
        printf '  want output containing: %s\n  got:\n%s\n' "$want" "$(said)" >&2
    fi
}

expect() {
    local name="$1" want="$2" got="$3"
    if [[ "$got" == "$want" ]]; then
        pass "$name"
    else
        fail "$name"
        printf '  want: %s\n  got:  %s\n' "$want" "$got" >&2
    fi
}

command -v script > /dev/null || { printf 'FAIL: script(1) is needed to run these cases\n' >&2; exit 1; }

exec_it='compose exec -it web php artisan users:create'
exec_t='compose exec -T web php artisan users:create'
run_it='compose run --rm --no-deps -it --entrypoint /usr/bin/env web php artisan users:create'
run_t='compose run --rm --no-deps -T --entrypoint /usr/bin/env web php artisan users:create'

expect "a terminal gets one in the container" \
    "$exec_it" "$(call tty 'convoy artisan users:create')"
expect "no terminal gets none" \
    "$exec_t" "$(call no-tty 'convoy artisan users:create')"
expect "output into a pipe gets no terminal" \
    "$exec_t" "$(call tty 'convoy artisan users:create | cat')"
expect "input from a pipe gets no terminal" \
    "$exec_t" "$(call tty 'echo | convoy artisan users:create')"

# The panel down and its database up, as when it won't start: the command runs
# in a throwaway container from the same image.
export STUB_RUNNING='postgres redis'
expect "a stopped panel runs a terminal in a throwaway container" \
    "$run_it" "$(call tty 'convoy artisan users:create')"
expect "a stopped panel without a terminal runs none" \
    "$run_t" "$(call no-tty 'convoy artisan users:create')"

# The whole stack down: Artisan would only fail to reach the database.
export STUB_RUNNING=''
expect "a stopped stack runs nothing" \
    "" "$(call no-tty 'convoy artisan users:create')"
expect_said "a stopped stack says to start it" "the panel isn't running. Start it with 'convoy up'"
unset STUB_RUNNING

expect "a shell gets a terminal" \
    "compose exec -it web sh" "$(call tty 'convoy shell')"
expect "a shell in another service" \
    "compose exec -it worker sh" "$(call tty 'convoy shell worker')"
expect "a command after the service runs instead of the shell" \
    "compose exec -T web php -v" "$(call no-tty 'convoy shell web php -v')"

# Moving the panel asks first, if that leaves somebody without a second step.
printf 'APP_URL=https://panel.example.com\n' > "$work/install/.env"
move() { { sleep 1; printf '%s\n' "$1"; sleep 1; } | STUB_URL="$2" call tty 'convoy up' | grep '^compose up' || true; }
expect "a panel that stays at its domain asks nothing" \
    "compose up -d --remove-orphans" "$(move '' https://PANEL.example.com/)"
expect "an answer other than yes leaves it where it is" \
    "" "$(move '' https://cloud.example.org)"
expect_said "after saying what changes" "the panel moves from cloud.example.org to panel.example.com. Passkeys only work on the old address."
expect_said "and for whom" "3 accounts have a passkey as their only second step and will need a recovery code, including sam@example.com."
expect_said "and where the new address is" "the panel stays at cloud.example.org until the next 'convoy up'. Its new address is in $work/install/.env."
expect "a yes moves it" \
    "compose up -d --remove-orphans" "$(move y https://cloud.example.org)"

# An upgrade where `compose pull` brought nothing new stops nothing. The first
# service an upgrade stops is the scheduler.
stops() { grep -E '^compose (stop|up|restart|down)' || true; }
printf 'CONVOY_VERSION=6.0.0-alpha.2\nCACHE_STORE=redis\n' > "$work/install/.env"
expect "an upgrade with nothing new stops nothing" \
    "" "$(STUB_PULLED=sha256:same STUB_CURRENT=sha256:same call no-tty 'convoy upgrade' | stops)"
expect_said "it says nothing changed" "already runs the newest release for this install, Convoy 6.0.0-alpha.2, so nothing was stopped or restarted"
expect_said "it points at the pin" "pinned to CONVOY_VERSION=6.0.0-alpha.2"

# Upgraded from 5.x before `convoy upgrade` set CACHE_STORE: nothing new to pull,
# but the panel restarts once with the setting.
printf 'CONVOY_VERSION=6.0.0-alpha.2\nCACHE_DRIVER=redis\n' > "$work/install/.env"
expect "an up-to-date upgrade without CACHE_STORE restarts the panel" \
    "compose up -d --remove-orphans" "$(STUB_PULLED=sha256:same STUB_CURRENT=sha256:same call no-tty 'convoy upgrade' | stops)"
expect_said "it says why it restarted" "It was restarted only to set CACHE_STORE."
expect "it writes CACHE_STORE" "CACHE_STORE=redis" "$(grep '^CACHE_STORE=' "$work/install/.env")"
expect "an upgrade with a new image goes ahead" \
    "compose stop scheduler" "$(STUB_PULLED=sha256:new STUB_CURRENT=sha256:old call no-tty 'convoy upgrade' | stops | head -n 1)"
expect "a panel that isn't healthy yet means there's something to finish" \
    "compose stop scheduler" "$(STUB_HEALTH=starting STUB_PULLED=sha256:same STUB_CURRENT=sha256:same call no-tty 'convoy upgrade' | stops | head -n 1)"
expect "a stopped worker means there's something to do" \
    "compose stop scheduler" "$(STUB_RUNNING='web scheduler postgres redis' STUB_PULLED=sha256:same STUB_CURRENT=sha256:same call no-tty 'convoy upgrade' | stops | head -n 1)"

# The installer leaves .env readable by root alone. Root reads it anyway.
if (( EUID != 0 )); then
    chmod 000 "$work/install/.env"
    expect "an unreadable .env runs nothing" \
        "" "$(call no-tty 'convoy ps')"
    expect_said "it says to use sudo" "can't read $work/install/.env, which holds the install's settings. Run convoy with sudo."
    chmod 600 "$work/install/.env"
fi

if (( failures > 0 )); then
    printf '\n%d case(s) failed\n' "$failures" >&2
    exit 1
fi
