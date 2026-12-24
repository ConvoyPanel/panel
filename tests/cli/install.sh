#!/usr/bin/env bash
#
# Checks what the installer refuses before it writes anything: answers that
# can't work, Podman, a missing Compose plugin and the leftovers of an earlier
# install. Then whole installs: when the password is printed, one that was
# interrupted and one behind a proxy (docker/install.sh). Run from anywhere:
# tests/cli/install.sh
#
# The installer changes the machine it runs on, and the stubs below keep it from
# that. For the first part curl can't download compose.yml, so an install that
# gets past its checks dies there. install and ln, which would touch /usr, do
# nothing.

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
# STUB_SS is what listens on every port the installer asks about.
# shellcheck disable=SC2016
stub ss 'printf "%s" "${STUB_SS:-}"'
stub openssl ''
stub systemctl ''
stub install 'exit 1'
stub ln 'exit 1'
# shellcheck disable=SC2016
stub dpkg 'printf "%s" "${STUB_AUDIT:-}"'
stub getent 'exit 2'
stub sleep ''
# With STUB_TREE the installer's downloads come from that checkout. The first
# https://DOMAIN/up that works is the STUB_CERTIFICATE'th.
# shellcheck disable=SC2016
stub curl '
case "$*" in
    *ghcr.io*) [[ -z "${STUB_OFFLINE:-}" ]]; exit ;;
    *get.docker.com*) cp "$STUB_GET_DOCKER" "$4"; exit ;;
    *"/up") echo >> "$STUB_TREE_CALLS"; (( $(wc -l < "$STUB_TREE_CALLS") >= ${STUB_CERTIFICATE:-1} )); exit ;;
    *" -o /dev/null "*) exit 0 ;;
esac
[[ "$2" =~ /(main|v6[^/]+)/(.+)$ ]] || exit 1
[[ -n "${STUB_TREE:-}" && "$3" == -o ]] && cp "$STUB_TREE/${BASH_REMATCH[2]}" "$4" 2>/dev/null'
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
    "compose pull"*) [[ -z "${STUB_NO_PULL:-}" ]] ;;
    "compose ps -q web") echo web-1 ;;
    "inspect -f {{.State.Health.Status}} web-1") echo healthy ;;
    "inspect -f {{.Image}} web-1") echo sha256:panel ;;
    *users:create*)
        [[ "$*" =~ --password\ ([^ ]+) ]] && echo "${BASH_REMATCH[1]}" >> "${STUB_ADMINS:-/dev/null}"
        [[ -z "${STUB_HAS_ADMIN:-}" ]] || { echo "ERROR  The email has already been taken."; exit 1; } ;;
    *"anchor:panel-key --fingerprint") echo "sha256:abc" ;;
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
STUB_DIR="$work/other" \
    stops "with a command that finds that one" "CONVOY_DIR=$work/other convoy upgrade" "${ok[@]}"
STUB_STOPPED=1 stops "and Docker that isn't running" "isn't running" "${ok[@]}"
STUB_NO_COMPOSE=1 STUB_AUDIT="The following packages are only half configured: docker-ce" \
    stops "a Docker install that was cut off is named" "dpkg --configure -a" "${ok[@]}"
STUB_OFFLINE=1 stops "a machine that can't reach the images" "can't reach ghcr.io" "${ok[@]}"
nginx='LISTEN 0 511 0.0.0.0:80 0.0.0.0:* users:(("nginx",pid=7,fd=6))'
STUB_SS="$nginx" stops "a taken port, with who has it" "port 80 is already in use by nginx" "${ok[@]}"
STUB_SS="$nginx" stops "and what to do about a proxy" "pass --behind-proxy instead" "${ok[@]}"
stops "ports that aren't" "takes two ports" "${ok[@]}" --behind-proxy=8080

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

# Ctrl-C while Docker is being installed, on a machine without it. dpkg's hooks
# don't ignore the key like the shell around them does.
mkdir -p "$work/no-docker"
find /usr/bin -maxdepth 1 ! -name docker ! -name bin -exec ln -s -t "$work/no-docker" {} +
for file in "$work"/bin/*; do
    [[ "$file" == */docker ]] || ln -sf "$file" "$work/no-docker"
done
cat > "$work/get-docker" <<EOF
: > "$work/installing-docker"
env --default-signal=INT /usr/bin/sleep 2 || exit 1
cp "$work/bin/docker" "$work/no-docker/docker"
EOF
out="$( { until [[ -e "$work/installing-docker" ]]; do sleep 0.2; done; sleep 0.5; printf '\003'; sleep 4; } \
    | timeout 60 env PATH="$work/no-docker" CONVOY_DIR="$work/stopped" CONVOY_ALLOW_LOW_MEMORY=1 \
        STUB_GET_DOCKER="$work/get-docker" TMPDIR="$work" \
        script -qec "bash '$installer' --version main ${ok[*]}" /dev/null || true )"
if [[ -e "$work/no-docker/docker" && "$out" == *"now that Docker is installed"* && ! -e "$work/stopped" ]]; then
    pass "Ctrl-C waits for Docker's install, then stops"
else
    fail "Ctrl-C waits for Docker's install, then stops"
    printf '%s\n' "$out" >&2
fi

# ---- whole installs
expect() {
    local name="$1" want="$2" got="$3"
    if [[ "$got" == *"$want"* ]]; then
        pass "$name"
    else
        fail "$name"
        printf '  want text containing: %s\n  got: %s\n' "$want" "$got" >&2
    fi
}
# Runs an install in the directory named by the first argument.
install_in() {
    local dir="$work/$1"
    shift
    : > "$work/certificate-calls"
    out="$(PATH="$work/bin:$PATH" CONVOY_DIR="$dir" CONVOY_ALLOW_LOW_MEMORY=1 SUDO_USER=eric \
        STUB_TREE="${tree:-$here/../..}" STUB_TREE_CALLS="$work/certificate-calls" STUB_ADMINS="$work/admins" \
        bash "$installer" --version main "$@" 2>&1 < /dev/null)"
    status=$?
}
setting() { sed -n "s/^$2=//p" "$work/$1/.env"; }
stub install ''
stub ln ''
# shellcheck disable=SC2016
stub openssl 'printf "%s" "$$" | sha256sum | cut -c1-40'
set +e

STUB_CERTIFICATE=3 install_in one "${ok[@]}"
expect "an install finishes" "0" "$status"
expect "and waits for the certificate" "https://panel.example.com is ready" "$out"
password="$(tail -n 1 "$work/admins")"
expect "the password comes before that wait" "Password   $password" "${out%%waiting for the certificate*}"
expect "with commands that work for whoever ran sudo" "sudo CONVOY_DIR=$work/one convoy ps " "$out"
expect "nothing of it stays on disk" "gone" "$([[ -e "$work/one/.installing" ]] || echo gone)"
expect "the release is noted for convoy up" "sha256:panel" "$(cat "$work/one/.convoy-release")"
install_in one "${ok[@]}"
expect "a second run leaves a finished install alone" "already exists at $work/one. Use 'sudo CONVOY_DIR=$work/one convoy upgrade'" "$out"

STUB_CERTIFICATE=99 install_in slow "${ok[@]}"
expect "a certificate that doesn't come is said after the password" "no certificate has been issued" "${out#*Password}"

# People get the installer from main, so the release it installs can have an
# older command, such as this one with what 6.0.0-alpha.8 had.
tree="$work/older-release"
mkdir -p "$tree/docker"
cp "$here/../../compose.yml" "$here/../../.env.docker.example" "$tree"
printf '  convoy %s \n' up down restart ps logs upgrade backup artisan shell horizon panel-key \
    enrollment-command support version > "$tree/docker/convoy"
# Checks that the last install printed only commands which are in FILE's help.
knows_commands() {
    local name="$1" file="$2" command missing=""
    while read -r command; do
        [[ "$command" == help ]] || grep -q "^  convoy $command " "$file" || missing+=" $command"
    done < <(sed -nE 's/.*sudo (CONVOY_DIR=[^ ]+ )?convoy ([a-z-]+).*/\2/p' <<<"$out" | sort -u)
    if [[ "$out" == *" convoy backup"* && -z "$missing" ]]; then pass "$name"; else fail "$name, but it has no:$missing"; fi
}
knows_commands "every command it names is there" "$here/../../docker/convoy"
expect "also the one for a new password" " convoy reset-access you@example.com' makes a new one" "$out"
STUB_CERTIFICATE=99 install_in older "${ok[@]}" --version 6.0.0-alpha.8
expect "an older release is installed too" "0" "$status"
knows_commands "with the commands it has" "$tree/docker/convoy"
install_in address --yes --email you@example.com --domain 203.0.113.7 --version 6.0.0-alpha.8
expect "and links to its docs" "/blob/v6.0.0-alpha.8/docs/deployment.md#tls" "$out"
tree=""

STUB_NO_PULL=1 install_in two "${ok[@]}"
expect "an install that stops halfway fails" "1" "$status"
expect "and says how to go on" "To finish it, run the installer again." "$out"
key="$(setting two APP_KEY)"
install_in two --yes --domain other.example.com
expect "it isn't finished with other settings" "an install for panel.example.com was started" "$out"
install_in two
expect "running the installer again finishes it" "finishing the install of panel.example.com" "$out"
expect "without a question" "0" "$status"
expect "with the same key" "$key" "$(setting two APP_KEY)"
expect "and prints the password the account has" "Password   $(tail -n 1 "$work/admins")" "$out"

STUB_NO_PULL=1 install_in three "${ok[@]}"
password="$(sed -n 's/^admin_password=//p' "$work/three/.installing")"
STUB_HAS_ADMIN=1 install_in three
expect "also when the account was made already" "Password   $password" "$out"

STUB_SS="" install_in proxy "${ok[@]}" --behind-proxy=9080:9443
expect "behind a proxy the panel listens on loopback" "127.0.0.1:9080 127.0.0.1:9443 off 172.16.0.0/12" \
    "$(setting proxy CONVOY_HTTP_PORT) $(setting proxy CONVOY_HTTPS_PORT) $(setting proxy CONVOY_AUTO_HTTPS) $(setting proxy TRUSTED_PROXIES)"
expect "and says where to point it" "Point your proxy at https://127.0.0.1:9443" "$out"

if (( failures > 0 )); then
    printf '\n%d case(s) failed\n' "$failures" >&2
    exit 1
fi
