#!/usr/bin/env bash
#
# Checks what the installer refuses before it writes anything: answers that
# can't work, Podman, a missing Compose plugin and the leftovers of an earlier
# install (docker/install.sh). Run from anywhere: tests/cli/install.sh
#
# Every case has to stop before the installer writes a file, since the rest of
# it changes the machine it runs on. The stubs below see to that: curl can't
# download compose.yml, so an install that gets past its checks dies there, and
# install and ln, which would touch /usr, do nothing.

set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
installer="$(cd "$here/../../docker" && pwd)/install.sh"

failures=0
fail() { printf 'FAIL: %s\n' "$*" >&2; failures=$(( failures + 1 )); }
pass() { printf 'ok:   %s\n' "$*"; }

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
mkdir -p "$work/bin"

stub() {
    printf '#!/usr/bin/env bash\n%s\n' "$2" > "$work/bin/$1"
    chmod +x "$work/bin/$1"
}
stub id 'echo 0'
stub ss ''
stub openssl ''
stub systemctl ''
stub install 'exit 1'
stub ln 'exit 1'
# shellcheck disable=SC2016
stub curl '[[ "$*" == *" -o /dev/null "* ]]'
# STUB_DOCKER is what `docker --version` says, STUB_COMPOSE whether the plugin
# is there, STUB_VOLUMES the volumes of an earlier install and STUB_DIR the
# directory its containers came from.
# shellcheck disable=SC2016 # Expanded when the stub runs.
stub docker '
case "$*" in
    --version) echo "${STUB_DOCKER:-Docker version 29.1.3, build x}" ;;
    "compose version") [[ -z "${STUB_NO_COMPOSE:-}" ]] ;;
    "volume ls "*) printf "%s\n" ${STUB_VOLUMES:-} ;;
    "ps -a "*) [[ -z "${STUB_DIR:-}" ]] || echo "$STUB_DIR" ;;
    info) [[ -z "${STUB_STOPPED:-}" ]] ;;
    *) exit 0 ;;
esac'
# STUB_PACKAGES: "name=version" for each package apt has.
# shellcheck disable=SC2016
stub apt-cache '
for package in ${STUB_PACKAGES:-}; do
    [[ "${package%%=*}" == "$2" ]] && { printf "%s:\n  Candidate: %s\n" "$2" "${package#*=}"; exit 0; }
done
printf "%s:\n  Candidate: (none)\n" "$2"'

run() {
    PATH="$work/bin:$PATH" CONVOY_DIR="$work/convoy" CONVOY_ALLOW_LOW_MEMORY=1 \
        bash "$installer" --version main "$@" 2>&1 < /dev/null
}

# NAME, the text the run has to end with an error about, then the arguments.
# "" means it got through its checks, to the download that always fails here.
stops() {
    local name="$1" want="${2:-could not download compose.yml}" out status=0
    shift 2
    out="$(run "$@")" || status=$?
    rm -rf "$work/convoy"
    if (( status != 0 )) && [[ "${out##*error:}" == *"$want"* ]]; then
        pass "$name"
    else
        fail "$name"
        printf '  want: %s\n  got (%s):\n%s\n' "$want" "$status" "$out" >&2
    fi
}

domain() { stops "$1" "$2" --yes --email you@example.com --domain "$3"; }
email() { stops "$1" "$2" --yes --domain panel.example.com --email "$3"; }

domain "a hostname is taken"             "" panel.example.com
domain "in any case, with a final dot"   "" Panel.Example.COM.
domain "a name without a dot"            "" panel
domain "an IPv4 address"                 "" 203.0.113.7
domain "an IPv6 address"                 "" 2001:db8::7
domain "an IPv6 address in brackets"     "" "[2001:db8::7]"
domain "a URL isn't"                     "without https://" https://panel.example.com/
domain "nor a name with a path"          "without https://" panel.example.com/admin
domain "nor one with a port"             "without a port" panel.example.com:8443
domain "nor an address that isn't one"   "isn't an IPv4 address" 203.0.113.256
domain "nor half of one"                 "isn't an IPv4 address" 203.0.113
domain "nor a broken IPv6 address"       "isn't an IPv6 address" 2001:db8:::7
domain "nor an underscore"               "isn't a hostname" my_panel.example.com
domain "nor a space"                     "isn't a hostname" "panel example.com"

email "an email address is taken"        "" you+convoy@mail.example.com
email "a sentence isn't"                 "isn't an email address" "admin at example dot test"
email "nor one without a domain"         "isn't an email address" admin@
email "nor one with two dots"            "isn't an email address" admin..x@example.com

stops "--yes needs --domain"             "--domain is required with --yes" --yes
stops "a flag without its value"         "--domain needs a value" --domain

ok=(--yes --domain panel.example.com --email you@example.com)
STUB_DOCKER="podman version 5.8.2" stops "Podman is refused" "is Podman" "${ok[@]}"
export STUB_NO_COMPOSE=1
STUB_PACKAGES="docker-compose-v2=2.40.3 docker-compose=1.29.2-6" \
    stops "Ubuntu's Compose package is named" "Install the docker-compose-v2 package" "${ok[@]}"
STUB_PACKAGES="docker-compose=2.26.1-4" \
    stops "Debian 13's too" "Install the docker-compose package" "${ok[@]}"
STUB_PACKAGES="docker-compose-plugin=5.8.1 docker-compose=1.29.2-3" \
    stops "Docker's own comes first" "Install the docker-compose-plugin package" "${ok[@]}"
STUB_PACKAGES="docker-compose=1.29.2-3" \
    stops "the old Python Compose isn't offered" "docs.docker.com/compose/install" "${ok[@]}"
unset STUB_NO_COMPOSE

STUB_VOLUMES="convoy_postgres convoy_storage" \
    stops "an earlier install's volumes stop it" "over an earlier install's data" "${ok[@]}"
mkdir -p "$work/other" && : > "$work/other/.env"
STUB_DIR="$work/other" \
    stops "so does an install elsewhere" "already installed in $work/other" "${ok[@]}"
STUB_STOPPED=1 stops "and Docker that isn't running" "isn't running" "${ok[@]}"

# A prompt asks again. script(1) gives the installer a terminal to ask in.
out="$( { sleep 1; printf 'https://panel.example.com\n\npanel.example.com\nnope\nyou@example.com\n'; sleep 1; } \
    | PATH="$work/bin:$PATH" CONVOY_DIR="$work/convoy" CONVOY_ALLOW_LOW_MEMORY=1 \
        script -qec "bash '$installer' --version main" /dev/null || true )"
if [[ "$out" == *"without https://"*"'nope' isn't an email address"*"could not download compose.yml"* ]]; then
    pass "a prompt asks again until the answer works"
else
    fail "a prompt asks again until the answer works"
    printf '%s\n' "$out" >&2
fi

if (( failures > 0 )); then
    printf '\n%d case(s) failed\n' "$failures" >&2
    exit 1
fi
