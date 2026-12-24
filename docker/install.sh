#!/usr/bin/env bash
#
# Convoy installer.
#
#   curl -fsSL https://install.convoypanel.com/6 | sudo bash
#   curl -fsSL https://install.convoypanel.com/6 | sudo bash -s -- --domain panel.example.com --email you@example.com
#
# Installs Docker if it is missing, writes /opt/convoy, starts the stack and
# creates the first administrator. The buyer never has to know that any of this
# is Docker underneath -- which is the point.
#
# People get this file from the main branch, and with it the newest release,
# which is older than this file until the next one is out. So whatever it does
# or prints has to be true for that release's compose.yml, image and command.

set -euo pipefail

CONVOY_DIR="${CONVOY_DIR:-/opt/convoy}"
CONVOY_VERSION="${CONVOY_VERSION:-6}"
CONVOY_GITHUB_REPO="${CONVOY_GITHUB_REPO:-ConvoyPanel/panel}"
CONVOY_REPO="${CONVOY_REPO:-https://raw.githubusercontent.com/$CONVOY_GITHUB_REPO}"
DOMAIN=""
ADMIN_EMAIL=""
ASSUME_YES=0
HTTP_PORT=80
HTTPS_PORT=443
BEHIND_PROXY=0

if [[ -t 1 && -z "${NO_COLOR:-}" ]]; then
    readonly RED=$'\033[0;31m' GREEN=$'\033[0;32m' YELLOW=$'\033[0;33m' BOLD=$'\033[1m' DIM=$'\033[2m' RESET=$'\033[0m'
else
    readonly RED="" GREEN="" YELLOW="" BOLD="" DIM="" RESET=""
fi

info() { printf '%s\n' "${GREEN}==>${RESET} $*"; }
warn() { printf '%s\n' "${YELLOW}warning:${RESET} $*" >&2; }
die()  { printf '%s\n' "${RED}error:${RESET} $*" >&2; exit 1; }

usage() {
    cat <<'EOF'
Convoy installer

  --domain <host>     Hostname or IP the panel will be reached on
  --email <address>   Email address for the first administrator
  --version <version> 6 for the newest 6.x release (the default), 6.1 for the
                      newest 6.1.x, an exact release such as 6.0.1, or main
                      for unreleased builds of the main branch
  --dir <path>        Install directory (default: /opt/convoy)
  --behind-proxy[=<http port>:<https port>]
                      Leave ports 80 and 443 to a proxy on this machine. The
                      panel listens on 127.0.0.1 only, on 8080 and 8443 unless
                      you name other ports
  --yes               Do not prompt; fail instead of asking
  --help              Show this message

EOF
}

need_value() { [[ -n "${2:-}" ]] || die "$1 needs a value."; }

while [[ $# -gt 0 ]]; do
    case "$1" in
        --domain)  need_value "$@"; DOMAIN="$2"; shift 2 ;;
        --email)   need_value "$@"; ADMIN_EMAIL="$2"; shift 2 ;;
        --version) need_value "$@"; CONVOY_VERSION="$2"; shift 2 ;;
        --dir)     need_value "$@"; CONVOY_DIR="$2"; shift 2 ;;
        --yes|-y)  ASSUME_YES=1; shift ;;
        --behind-proxy|--behind-proxy=*)
            BEHIND_PROXY=1 HTTP_PORT=8080 HTTPS_PORT=8443
            if [[ "$1" == *=* ]]; then
                [[ "$1" =~ =([0-9]{1,5}):([0-9]{1,5})$ ]] || die "--behind-proxy takes two ports, such as --behind-proxy=8080:8443."
                HTTP_PORT="${BASH_REMATCH[1]}" HTTPS_PORT="${BASH_REMATCH[2]}"
            fi
            shift ;;
        --help|-h) usage; exit 0 ;;
        *)         usage; die "unknown option: $1" ;;
    esac
done

##########################################################################
# Preflight
##########################################################################
[[ "$(id -u)" -eq 0 ]] || die "run this as root (prefix the command with sudo)."

# How to call the convoy command for the install in a directory. By itself it
# looks in /opt/convoy, and the user sudo ran this for can't read .env.
convoy_for() {
    local command=convoy
    [[ "$1" == /opt/convoy ]] || command="CONVOY_DIR=$(printf '%q' "$1") convoy"
    [[ -z "${SUDO_USER:-}" ]] || command="sudo $command"
    printf '%s' "$command"
}
convoy="$(convoy_for "$CONVOY_DIR")"

# The settings of an install that hasn't finished, so running the installer
# again after a dropped connection finishes it. It holds the administrator's
# password until that has been printed, and is deleted then.
UNFINISHED="$CONVOY_DIR/.installing"
RESUMING=0
if [[ -e "$CONVOY_DIR/.env" ]]; then
    [[ -e "$UNFINISHED" ]] || die "a Convoy install already exists at $CONVOY_DIR. Use '$convoy upgrade' to update it."
    RESUMING=1
fi

# How to throw away an install that didn't finish.
start_over="sudo sh -c 'cd $CONVOY_DIR && docker compose down -v; rm -rf $CONVOY_DIR'"

command -v curl >/dev/null 2>&1 || die "curl is required but not installed."
command -v openssl >/dev/null 2>&1 || die "openssl is required but not installed."

# Podman's docker command passes for Docker until its Compose fails halfway
# through the install.
refuse_podman() {
    if docker --version 2>/dev/null | grep -i podman >/dev/null; then
        die "the docker command on this machine is Podman, which Convoy doesn't run on. Remove the podman-docker package, then run the installer again to install Docker."
    fi
}

# Docker's own repository calls the Compose plugin docker-compose-plugin, Ubuntu
# docker-compose-v2 and Debian 13 docker-compose. Debian 12's docker-compose is
# the old Python one, which doesn't provide 'docker compose'.
compose_package() {
    local name candidate
    if ! command -v apt-cache >/dev/null 2>&1; then
        echo docker-compose-plugin
        return 0
    fi
    for name in docker-compose-plugin docker-compose-v2 docker-compose; do
        candidate="$(apt-cache policy "$name" 2>/dev/null | awk '$1 == "Candidate:" { print $2 }')"
        case "$name $candidate" in
            *" (none)"|*" "|"docker-compose 1."*) ;;
            *) echo "$name"; return 0 ;;
        esac
    done
}

require_compose() {
    local package
    docker compose version >/dev/null 2>&1 && return 0
    if command -v dpkg >/dev/null 2>&1 && [[ -n "$(dpkg --audit 2>/dev/null)" ]]; then
        die "a package install on this machine was interrupted, so Docker isn't complete. Run 'sudo dpkg --configure -a', then run the installer again."
    fi
    package="$(compose_package)"
    [[ -z "$package" ]] || die "Docker is installed without its Compose plugin. Install the $package package, then run the installer again."
    die "Docker is installed without its Compose plugin, and this system's repositories don't have it. Install it as https://docs.docker.com/compose/install/linux/ describes, then run the installer again."
}

# What an install whose directory was deleted leaves behind. Its database only
# opens with the password from the deleted .env, so a new install on top of it
# never came up. Compose names the project "convoy" whatever the directory.
refuse_leftovers() {
    local project="label=com.docker.compose.project=convoy" dir containers volumes
    while read -r dir; do
        [[ -n "$dir" && -e "$dir/.env" ]] || continue
        die "Convoy is already installed in $dir, and a machine can run only one install. Update it with '$(convoy_for "$dir") upgrade'. A v4 install moves to 5.x first."
    done < <(docker ps -a --filter "$project" --format '{{.Label "com.docker.compose.project.working_dir"}}' 2>/dev/null || true)
    containers="$(docker ps -aq --filter "$project" 2>/dev/null || true)"
    volumes="$(docker volume ls -q --filter "$project" 2>/dev/null || true)"
    [[ -n "$containers$volumes" ]] || return 0
    warn "this machine still has the containers or data of an earlier Convoy install, and $CONVOY_DIR has no .env for it."
    cat >&2 <<EOF

To keep that panel, put its .env and compose.yml back in the directory it was
installed in and run 'docker compose up -d' there.

To erase it, with its database, run:

  docker ps -aq --filter $project | xargs -r docker rm -f
  docker volume ls -q --filter $project | xargs -r docker volume rm

EOF
    die "Convoy can't be installed over an earlier install's data. Keep it or erase it as above, then run the installer again."
}

if command -v docker >/dev/null 2>&1; then
    refuse_podman
    require_compose
    (( RESUMING )) || refuse_leftovers
fi

# Caddy binds the host's 80 and 443. Finding out from a crash loop three minutes
# from now is a worse experience than finding out here. The panel of an install
# that didn't finish may hold them itself, through Docker's proxy.
for port in "$HTTP_PORT" "$HTTPS_PORT"; do
    holder="$(ss -Hltnp "sport = :$port" 2>/dev/null || true)"
    [[ -n "$holder" ]] || continue
    (( RESUMING )) && [[ "$holder" == *docker-proxy* ]] && continue
    used_by=""
    [[ ! "$holder" =~ \(\(\"([^\"]+)\" ]] || used_by=" by ${BASH_REMATCH[1]}"
    if (( BEHIND_PROXY )); then
        die "port $port is already in use$used_by. Name two free ports for the panel, such as --behind-proxy=9080:9443."
    fi
    die "port $port is already in use$used_by, and Convoy needs both 80 and 443. Stop that program, then run the installer again. If it's a proxy the panel should be behind, pass --behind-proxy instead."
done

# Before Docker is installed for nothing. Any answer will do: a registry
# refuses a request without a token.
for host in ghcr.io registry-1.docker.io; do
    curl -sS -o /dev/null --max-time 20 "https://$host/v2/" 2>/dev/null \
        || die "this machine can't reach $host, where the panel's images come from. It needs outbound HTTPS over IPv4 to ghcr.io, registry-1.docker.io, get.docker.com and github.com. Those have no IPv6 addresses, or not all of them do."
done

# Horizon starts its workers together, and below about 4 GB that start uses up
# the machine's memory and it stops responding. A 4 GB machine reports a little
# less than 4 GiB, so the line is drawn under it.
MIN_MEMORY_MIB=3500
memory_mib="$(awk '/^MemTotal:/ { printf "%d", $2 / 1024 }' /proc/meminfo 2>/dev/null || true)"
if [[ -n "$memory_mib" ]] && (( memory_mib < MIN_MEMORY_MIB )) && [[ -z "${CONVOY_ALLOW_LOW_MEMORY:-}" ]]; then
    die "Convoy needs 4 GB of memory, and this machine has ${memory_mib} MiB. Add memory, or set CONVOY_ALLOW_LOW_MEMORY=1 to install anyway."
fi

# The newest published release whose tag starts with PREFIX (v6. or v6.1.),
# skipping drafts, and prereleases unless the second argument is "prereleases".
newest_release() {
    local prefix="$1" prereleases="${2:-}" releases
    releases="$(curl -fsSL -H 'Accept: application/vnd.github+json' \
        "https://api.github.com/repos/$CONVOY_GITHUB_REPO/releases?per_page=100")" \
        || die "couldn't list Convoy's releases on GitHub. Check that this host can reach api.github.com, or pass an exact --version such as 6.0.1."
    printf '%s\n' "$releases" \
        | { grep -oE '"(tag_name|draft|prerelease)": *("[^"]*"|true|false)' || true; } \
        | awk -v prefix="$prefix" -v prereleases="$prereleases" '
            /"tag_name"/   { tag = $0; sub(/^"tag_name": *"/, "", tag); sub(/"$/, "", tag); seen = 0; skip = 0; next }
            /"draft"/      { seen++; if ($0 ~ /true/) skip = 1 }
            /"prerelease"/ { seen++; if ($0 ~ /true/ && prereleases == "") skip = 1 }
            seen == 2 && tag != "" { if (!skip && index(tag, prefix) == 1) print tag; tag = "" }
        ' \
        | sort -V | tail -1
}

# The compose file and the image have to come from the same release, so the
# version is resolved to a git tag for the files and an image tag for .env.
# `6` follows the newest 6.x release, so `convoy upgrade` picks up fixes but
# never turns into a major upgrade on its own. `latest` means the same here:
# it's never written to .env.
# This runs before the prompts and the Docker install, so a version that
# doesn't exist fails before anything is asked or installed.
version="${CONVOY_VERSION#v}"
prefix=""
if (( RESUMING )); then
    asked_domain="$DOMAIN"
    # Written below by this installer, readable by root alone.
    # shellcheck source=/dev/null
    source "$UNFINISHED"
    version=unfinished
    if [[ -n "$asked_domain" && "${asked_domain,,}" != "$DOMAIN" ]]; then
        die "an install for $DOMAIN was started in $CONVOY_DIR and didn't finish. Run the installer again without --domain to finish it. To start over with other settings, run: $start_over"
    fi
    info "finishing the install of $DOMAIN that was interrupted"
fi
case "$version" in
    unfinished) ;;
    latest|6)
        prefix=v6.
        ref="$(newest_release "$prefix")"
        image_tag=6 ;;
    main)
        # The main branch as it stands: unreleased, rebuilt on every push.
        ref=main
        image_tag=main ;;
    6.[0-9]*.[0-9]*)
        ref="v$version"
        image_tag="$version" ;;
    6.[0-9]*)
        prefix="v$version."
        ref="$(newest_release "$prefix")"
        image_tag="$version" ;;
    *)
        die "$CONVOY_VERSION isn't a Convoy 6 version. Use --version 6 for the newest release, or an exact one such as --version 6.0.1." ;;
esac
# Until 6 has a stable release, the `6` image tag follows its alphas and betas,
# so the default installs the newest of those. A minor such as `6.1` has no
# moving tag before its first stable release, so it names the version to pass.
if [[ -z "$ref" && -n "$prefix" ]]; then
    prerelease="$(newest_release "$prefix" prereleases)"
    if [[ -n "$prerelease" && "$image_tag" == 6 ]]; then
        ref="$prerelease"
        warn "Convoy 6 has no stable release yet, so this installs the test release ${prerelease#v}. convoy upgrade moves it to each newer 6.x release."
    else
        [[ -z "$prerelease" ]] || die "Convoy $version has no stable release yet. To install the newest test release, pass --version ${prerelease#v}."
    fi
fi
[[ -n "$ref" ]] || die "couldn't find a published Convoy $version release. Pass --version with an exact release (for example --version 6.0.1)."
curl -fsSL -o /dev/null "$CONVOY_REPO/$ref/compose.yml" 2>/dev/null \
    || die "there's no Convoy release $version. See https://github.com/$CONVOY_GITHUB_REPO/releases for the versions there are."
# What the release being installed can do, which main's docs may be ahead of.
docs="https://github.com/$CONVOY_GITHUB_REPO/blob/$ref/docs/deployment.md"

is_ipv6() {
    local colons="${1//[^:]/}"
    [[ "$1" =~ ^[0-9a-f:]+$ && ! "$1" =~ [0-9a-f]{5} && "$1" != *:::* ]] || return 1
    if [[ "$1" == *::* ]]; then
        [[ "${1#*::}" != *::* ]] && (( ${#colons} <= 7 ))
    else
        [[ "$1" != :* && "$1" != *: ]] && (( ${#colons} == 7 ))
    fi
}

# Each prints what's wrong with a value, or nothing.
domain_problem() {
    local host="$1" label='[a-z0-9]([a-z0-9-]*[a-z0-9])?' octet
    case "$host" in
        *://*|*/*) echo "enter the hostname alone, such as panel.example.com, without https:// or a path."; return ;;
        *:*:*)     is_ipv6 "$host" || echo "$host isn't an IPv6 address."; return ;;
        *:*)       echo "enter the hostname without a port."; return ;;
    esac
    if [[ "$host" =~ ^[0-9.]+$ ]]; then
        if [[ "$host" =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}$ ]]; then
            for octet in ${host//./ }; do
                (( 10#$octet <= 255 )) || break
            done
            (( 10#$octet > 255 )) || return 0
        fi
        echo "$host isn't an IPv4 address."
    elif (( ${#host} > 253 )) || [[ ! "$host" =~ ^$label(\.$label)*$ ]]; then
        echo "'$host' isn't a hostname. Enter one such as panel.example.com, or an IPv4 address."
    fi
}

email_problem() {
    local atom='[A-Za-z0-9!#$%&'\''*+/=?^_`{|}~-]+' label='[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?'
    [[ "$1" =~ ^$atom(\.$atom)*@$label(\.$label)+$ ]] \
        || echo "'$1' isn't an email address. Enter one such as you@example.com."
}

# Without the spaces around it, and a hostname in lowercase without the dot
# that can end a DNS name.
clean_value() {
    local value="$2"
    value="${value#"${value%%[![:space:]]*}"}"
    value="${value%"${value##*[![:space:]]}"}"
    if [[ "$1" == DOMAIN ]]; then
        value="${value,,}"
        value="${value%.}"
        # An IPv6 address is in brackets only inside a URL.
        [[ "$value" =~ ^\[([0-9a-f:]+)\]$ ]] && value="${BASH_REMATCH[1]}"
    fi
    printf '%s' "$value"
}

# Under `curl | bash` stdin is the script itself, so the question goes to the
# terminal. /dev/tty only opens when there is one, which cron and CI lack. An
# answer that can't work is asked for again; a flag that can't work stops the
# install before anything is written.
prompt_for() {
    local var="$1" flag="$2" message="$3" check="$4" value problem
    if [[ -n "${!var}" ]]; then
        value="$(clean_value "$var" "${!var}")"
        problem="$("$check" "$value")"
        [[ -z "$problem" ]] || die "$flag: $problem"
        printf -v "$var" '%s' "$value"
        return 0
    fi
    (( ASSUME_YES )) && die "$flag is required with --yes ($message)."
    { exec 3</dev/tty; } 2>/dev/null || die "there's no terminal to ask in, so pass $flag ($message)."
    while :; do
        read -rp "$message: " value <&3 || die "$flag is required ($message)."
        value="$(clean_value "$var" "$value")"
        [[ -n "$value" ]] || continue
        problem="$("$check" "$value")"
        [[ -n "$problem" ]] || break
        warn "$problem"
    done
    exec 3<&-
    printf -v "$var" '%s' "$value"
}

prompt_for DOMAIN --domain "Hostname or IP customers will reach this panel on" domain_problem
prompt_for ADMIN_EMAIL --email "Email address for the administrator account" email_problem

# Let's Encrypt cannot issue for a bare IP, so an IP silently means self-signed.
# Say so now rather than letting the operator wonder why the browser complains.
AUTO_HTTPS=on
if (( BEHIND_PROXY )); then
    AUTO_HTTPS=off
elif [[ "$DOMAIN" =~ ^[0-9.]+$ || "$DOMAIN" == *:* ]]; then
    AUTO_HTTPS=off
    warn "$DOMAIN is an IP address. Certificate authorities do not issue for bare IPs, so Convoy will serve a self-signed certificate and browsers will show a warning. To move to a domain later, see $docs#tls"
fi

##########################################################################
# Docker
##########################################################################
# True while another process holds one of apt's locks, as cloud-init does while
# it upgrades packages on a new server's first boot. Read from the kernel's list
# of locks, because a minimal image has no fuser.
apt_locked() {
    local file inode
    for file in /var/lib/dpkg/lock-frontend /var/lib/dpkg/lock /var/lib/apt/lists/lock; do
        inode="$(stat -c %i "$file" 2>/dev/null)" || continue
        if awk -v inode=":$inode$" '$6 ~ inode { found = 1 } END { exit !found }' /proc/locks 2>/dev/null; then
            return 0
        fi
    done
    return 1
}

# Waits until SECONDS reaches DEADLINE for apt's locks to be released.
wait_for_apt() {
    local deadline="$1"
    apt_locked || return 0
    info "waiting for another package manager to finish (up to $(( (deadline - SECONDS + 59) / 60 )) minutes)"
    while apt_locked; do
        (( SECONDS < deadline )) || return 1
        sleep 3
    done
}

install_docker() {
    local script log status interrupted=0 deadline=$(( SECONDS + ${CONVOY_APT_TIMEOUT:-600} ))
    script="$(mktemp)"
    log="$(mktemp)"
    curl -fsSL https://get.docker.com -o "$script" \
        || die "couldn't download Docker's install script. Check that this machine can reach get.docker.com, then run the installer again."
    # A package manager between two steps holds no lock for a moment, so Docker's
    # script can still run into one. It can be run again when it does.
    while :; do
        wait_for_apt "$deadline" || break
        info "installing Docker (up to a minute, and Ctrl-C has to wait for it)"
        # Stopping apt between unpacking and configuring leaves half a Docker.
        # Its hooks don't all ignore Ctrl-C, so it runs away from the terminal.
        status=0
        trap 'interrupted=1' INT
        ( trap '' INT HUP TERM; exec setsid -w sh "$script" >"$log" 2>&1 </dev/null ) || status=$?
        trap - INT
        if (( status == 0 && interrupted )); then
            die "stopped, now that Docker is installed. To go on, run the installer again."
        elif (( status == 0 )); then
            rm -f "$script" "$log"
            return 0
        fi
        grep -E 'Could not get lock|Unable to lock|is another process using it' "$log" >/dev/null || {
            tail -n 20 "$log" >&2
            die "Docker's install script failed. The end of its output is above, and all of it is in $log. Fix that, or install Docker yourself (https://docs.docker.com/engine/install/), then run the installer again."
        }
        (( SECONDS < deadline )) || break
        sleep 3
    done
    die "another package manager is still running, so Docker couldn't be installed. A new server often upgrades its packages on first boot. Wait for that to finish, then run the installer again."
}

if ! command -v docker >/dev/null 2>&1; then
    install_docker
    require_compose
fi
systemctl enable --now docker >/dev/null 2>&1 || true
docker info >/dev/null 2>&1 || die "Docker is installed but isn't running. Start it with 'systemctl start docker', then run the installer again."
# Docker may only just be running, and its data may be older than this install.
(( RESUMING )) || refuse_leftovers

##########################################################################
# Files
##########################################################################
# Until the panel's address and password are printed, a run that stops says how
# to go on.
did_not_finish() {
    (( $? )) || return 0
    printf '%s\n' "" "The install didn't finish. To finish it, run the installer again." "To start over, run: $start_over" >&2
}

write_files() {
    info "writing $CONVOY_DIR"
    mkdir -p "$CONVOY_DIR"
    trap did_not_finish EXIT

    # Neither alphabet below contains `$`, so nothing here can be mangled by
    # Compose's interpolation of .env. 32 bytes is what Laravel's AES-256 key needs.
    app_key="base64:$(openssl rand -base64 32)"
    db_password="$(openssl rand -hex 24)"
    admin_password="$(openssl rand -base64 18 | tr -d '/+=' | cut -c1-20)"
    relay_token="$(openssl rand -hex 32)"

    url="https://$DOMAIN"
    [[ "$DOMAIN" != *:* ]] || url="https://[$DOMAIN]"

    ( umask 077; for name in ref image_tag DOMAIN ADMIN_EMAIL AUTO_HTTPS BEHIND_PROXY HTTP_PORT HTTPS_PORT url admin_password; do
        printf '%s=%q\n' "$name" "${!name}"
    done > "$UNFINISHED" )

    curl -fsSL "$CONVOY_REPO/$ref/compose.yml" -o "$CONVOY_DIR/compose.yml" \
        || die "could not download compose.yml for $ref."
    # Under another name until it's complete, since .env is what an install is
    # recognized by.
    env_file="$CONVOY_DIR/.env.new"
    curl -fsSL "$CONVOY_REPO/$ref/.env.docker.example" -o "$env_file" \
        || die "could not download the environment template."
    chmod 600 "$env_file"

    # Replaces the first KEY= line, or appends one. awk because minimal Debian
    # installs have no python3. Key and value go through the environment: `awk -v`
    # would expand backslashes in them, and sed would trip on slashes.
    set_env() {
        local file="$env_file"
        (
            umask 077
            KEY="$1" VALUE="$2" awk '
                BEGIN { line = ENVIRON["KEY"] "=" ENVIRON["VALUE"] }
                !done && index($0, ENVIRON["KEY"] "=") == 1 { print line; done = 1; next }
                { print }
                END { if (!done) print line }
            ' "$file" > "$file.tmp"
        )
        cat "$file.tmp" > "$file"
        rm -f "$file.tmp"
    }

    set_env APP_KEY "$app_key"
    set_env APP_DOMAIN "$DOMAIN"
    set_env APP_URL "$url"
    set_env CONVOY_AUTO_HTTPS "$AUTO_HTTPS"
    set_env CONVOY_VERSION "$image_tag"
    set_env DB_PASSWORD "$db_password"
    set_env CONVOY_RELAY_TOKEN "$relay_token"
    if (( BEHIND_PROXY )); then
        # Loopback only, so nothing can go around the proxy. It reaches the
        # container from Docker's network, not from 127.0.0.1.
        set_env CONVOY_HTTP_PORT "127.0.0.1:$HTTP_PORT"
        set_env CONVOY_HTTPS_PORT "127.0.0.1:$HTTPS_PORT"
        set_env TRUSTED_PROXIES 172.16.0.0/12
    fi
    mv "$env_file" "$CONVOY_DIR/.env"
}
(( RESUMING )) || write_files
trap did_not_finish EXIT

# A released command comes from the release assets, where it carries its
# version; a branch build from the tree.
info "installing the convoy command"
cli_tmp="$(mktemp)"
if [[ "$ref" =~ ^v[0-9] ]] && curl -fsSL "https://github.com/$CONVOY_GITHUB_REPO/releases/download/$ref/convoy" -o "$cli_tmp" 2>/dev/null; then
    :
else
    curl -fsSL "$CONVOY_REPO/$ref/docker/convoy" -o "$cli_tmp" || die "could not download the convoy command for $ref."
fi
install -m 755 "$cli_tmp" /usr/local/bin/convoy
# Releases up to 6.0.0-alpha.8 don't have this one.
has_reset_access=0
! grep -q '^  convoy reset-access ' "$cli_tmp" || has_reset_access=1
# On AlmaLinux and Rocky Linux neither sudo nor root's login shell looks in
# /usr/local/bin. A link, so there is one file for `convoy upgrade` to replace.
if [[ -L /usr/bin/convoy || ! -e /usr/bin/convoy ]]; then
    ln -sfn /usr/local/bin/convoy /usr/bin/convoy || warn "couldn't create /usr/bin/convoy. If 'sudo convoy' isn't found, use 'sudo /usr/local/bin/convoy'."
fi
rm -f "$cli_tmp"

##########################################################################
# Start
##########################################################################
cd "$CONVOY_DIR"

info "pulling images (this takes a minute on a fresh host)"
if ! docker compose pull --quiet; then
    if [[ -n "${https_proxy:-}${HTTPS_PROXY:-}" ]]; then
        die "Docker couldn't download the images. It doesn't use this shell's proxy and needs its own setting: https://docs.docker.com/engine/daemon/proxy/"
    fi
    die "Docker couldn't download the images, for the reason above."
fi

info "starting Convoy"
docker compose up -d --remove-orphans

info "waiting for the panel to come up"
waited=0
until [[ "$(docker inspect -f '{{.State.Health.Status}}' "$(docker compose ps -q web)" 2>/dev/null)" == "healthy" ]]; do
    if (( waited >= 300 )); then
        docker compose logs --tail=50 web >&2
        die "the panel did not start within 5 minutes. The last 50 log lines are above."
    fi
    sleep 5
    waited=$(( waited + 5 ))
done
# The release `convoy up` and `convoy restart` may start. Another one takes
# `convoy upgrade`, which backs up the database first.
docker inspect -f '{{.Image}}' "$(docker compose ps -q web)" > .convoy-release 2>/dev/null || true

##########################################################################
# First administrator
##########################################################################
# Under `curl | bash` stdin is the rest of this script. `docker compose exec`
# forwards stdin, so without /dev/null it swallowed everything below and the
# install ended without printing the URL or the password.
info "creating the administrator account"
if ! admin_output="$(docker compose exec -T web php artisan users:create \
    --email "$ADMIN_EMAIL" \
    --name "Administrator" \
    --password "$admin_password" \
    --admin true </dev/null 2>&1)" \
    && ! { (( RESUMING )) && [[ "$admin_output" == *"already been taken"* ]]; }; then
    printf '%s\n' "$admin_output" | tail -n 20 >&2
    die "couldn't create the administrator, for the reason above. The panel is running, so create one with '$convoy artisan users:create'."
fi

# What every enrollment command pins. Printed here, over SSH, so it can be
# compared with the commands the browser shows, which on an IP address come
# through a certificate warning.
panel_key="$(docker compose exec -T web php artisan anchor:panel-key --fingerprint </dev/null 2>/dev/null || true)"
# The container is healthy whether or not anyone can open the URL: until a
# certificate authority issues the domain's certificate, every browser gets a
# TLS error. Caddy asks for one as it starts, which takes a few seconds.
certificate_ready() {
    curl -fsS -o /dev/null --noproxy '*' --connect-timeout 5 --max-time 10 \
        --resolve "$DOMAIN:443:127.0.0.1" "https://$DOMAIN/up" 2>/dev/null
}

# A release from before the key prints that there's no such command.
[[ "$panel_key" == sha256:* && "$panel_key" != *$'\n'* ]] || panel_key="run '$convoy panel-key' to see it"

lost_password=""
(( ! has_reset_access )) || lost_password=$'\n'"  '$convoy reset-access $ADMIN_EMAIL' makes a new one."

# Before the wait for the certificate, which is when people press Ctrl-C: this
# is the only time the password is shown.
cat <<EOF

${GREEN}${BOLD}Convoy is installed.${RESET}

  URL        ${BOLD}$url${RESET}
  Email      $ADMIN_EMAIL
  Password   ${BOLD}$admin_password${RESET}
  Panel key  $panel_key

  ${DIM}Change this password after signing in. It is not stored anywhere else.$lost_password${RESET}

Manage the install with ${BOLD}$convoy${RESET}:

  $convoy ps               status of every service
  $convoy logs web         follow the panel's logs
  $convoy backup           back up the database and the panel key
  $convoy upgrade          back up, then move to the newest release
  $convoy help             everything else

Configuration lives in ${BOLD}$CONVOY_DIR/.env${RESET}.
EOF
rm -f "$UNFINISHED"
trap - EXIT

if (( BEHIND_PROXY )); then
    printf '\n%s\n' "${YELLOW}The panel listens on 127.0.0.1, HTTP on port $HTTP_PORT and HTTPS on $HTTPS_PORT. Point your proxy at https://127.0.0.1:$HTTPS_PORT. nginx, Caddy and Traefik examples: https://github.com/ConvoyPanel/panel/blob/main/docs/deployment.md#your-own-proxy${RESET}"
elif [[ "$AUTO_HTTPS" == "off" ]]; then
    printf '\n%s\n' "${YELLOW}The certificate is self-signed. Your browser will warn on first visit. Before you run an enrollment command on a node, check that its --panel-key matches the panel key above.${RESET}"
else
    printf '\n'
    info "waiting for the certificate for $DOMAIN (up to a minute, and Ctrl-C is safe: the panel keeps trying)"
    waited=0
    until certificate_ready; do
        if (( waited >= 60 )); then
            addresses="$(getent ahosts "$DOMAIN" 2>/dev/null | awk '!seen[$1]++ { printf "%s%s", sep, $1; sep = ", " }' || true)"
            resolves="doesn't resolve to an address"
            [[ -z "$addresses" ]] || resolves="resolves to $addresses"
            warn "no certificate has been issued for $DOMAIN, so browsers can't open the panel yet. $DOMAIN $resolves. Point it at this machine and open ports 80 and 443 to the internet. The panel keeps asking for the certificate, and '$convoy logs web' shows why it was refused."
            exit 0
        fi
        sleep 5
        waited=$(( waited + 5 ))
    done
    info "$url is ready"
fi
