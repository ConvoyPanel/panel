#!/usr/bin/env bash
#
# Runs the image's web server with the panel's configuration around a stand-in
# for the panel: what a missing file gets, what the access log keeps, which
# certificate an unknown name gets, and what the start-up scripts work out
# (docker/caddy, docker/entrypoint.d). Needs Docker. Run from anywhere:
# tests/cli/web-server.sh

set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
root="$(cd "$here/../.." && pwd)"
# shellcheck source=docker/convoy
source "$root/docker/convoy"
set +e
# shellcheck source=tests/cli/fake-docker.sh
source "$here/fake-docker.sh"
unset -f docker curl sleep

# ---- the scripts, on this machine
export CONVOY_RUNTIME_DIR="$work"
alt_svc() { env "$@" sh "$root/docker/entrypoint.d/42-convoy-web-server.sh" && cat "$work/convoy-server.caddyfile"; }
expect "HTTP/3 is announced on 443" 'header Alt-Svc "h3=\":443\"; ma=2592000"' "$(alt_svc CADDY_AUTO_HTTPS=on)"
expect "or on the port it's published on" 'header Alt-Svc "h3=\":8443\"; ma=2592000"' "$(alt_svc CADDY_AUTO_HTTPS=on CONVOY_HTTPS_PORT=8443)"
expect "not behind a proxy on this machine" "header -Alt-Svc" "$(alt_svc CADDY_AUTO_HTTPS=on CONVOY_HTTPS_PORT=127.0.0.1:8443)"
expect "nor with a certificate browsers don't trust" "header -Alt-Svc" "$(alt_svc CADDY_AUTO_HTTPS=off)"
memory="$(awk '/^MemTotal:/ { printf "%d", $2 / 1024 }' /proc/meminfo)"
threads="$(sed 's/max_threads //' "$work/convoy-threads.caddyfile")"
if (( (memory - 2048) / 128 > 2 * $(nproc) )); then
    expect "PHP may run more threads when the memory is there" "yes" "$( (( threads > 2 * $(nproc) && threads <= 32 )) && echo yes || echo "$threads")"
else
    expect "PHP keeps its own number of threads on a small machine" "" "$threads"
fi

tls="$work/tls"
certificate() { openssl x509 -in "$tls/panel.crt" -noout -subject | tr -d ' '; }
serve() {
    SSL_MODE=full CADDY_AUTO_HTTPS=off APP_DOMAIN=panel.example.com SSL_CERTIFICATE_FILE="$tls/panel.crt" SSL_PRIVATE_KEY_FILE="$tls/panel.key" \
        sh "$root/docker/entrypoint.d/4-convoy-tls.sh" >/dev/null
}
serve
expect "the panel makes a certificate for its domain" "subject=CN=panel.example.com" "$(certificate)"
before="$(cksum < "$tls/panel.crt")"
serve
expect "and keeps it" "$before" "$(cksum < "$tls/panel.crt")"
mkdir -p "$tls/own"
openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -keyout "$work/own.key" -out "$work/own.crt" -days 9 -subj "/CN=mine" 2>/dev/null
cat "$work/own.crt" "$work/own.key" > "$tls/own/panel.pem"
serve
expect "the admin's own is served instead" "subject=CN=mine" "$(certificate)"
expect "with its key" "$(openssl pkey -in "$work/own.key" -pubout)" "$(openssl pkey -in "$tls/panel.key" -pubout)"
: > "$tls/own/panel.pem"
serve
expect "until it's taken away" "subject=CN=panel.example.com" "$(certificate)"

# ---- the web server
image="$(sed -n 's/^ARG PHP_RUNTIME_IMAGE=//p' "$root/Dockerfile")"
mkdir -p "$work/public/build"
# shellcheck disable=SC2016 # PHP's variable.
echo '<?php echo "the panel ", $_SERVER["REQUEST_URI"];' > "$work/public/index.php"
echo 'x' > "$work/public/build/here-abc.js"
chmod -R a+rX "$work"
etc=/etc/frankenphp
# start HTTPS OPTIONS: a web server with automatic HTTPS on or off, in $containers.
containers=()
start() {
    containers+=("$(docker run -d --rm -p 127.0.0.1::8443 \
        -e SSL_MODE=full -e "CADDY_AUTO_HTTPS=$1" -e APP_DOMAIN=panel.example.com \
        -e CADDY_GLOBAL_OPTIONS="default_sni panel.example.com
$2" \
        -e CADDY_HTTP_SERVER_ADDRESS=http://panel.example.com -e CADDY_HTTPS_SERVER_ADDRESS=https://panel.example.com \
        -e CADDY_LOG_FORMAT=convoy -e FRANKENPHP_CONFIG="import /tmp/convoy-threads.caddyfile" -e TRUSTED_PROXY=off \
        -v "$work/public:/var/www/html/public:ro" \
        -v "$root/docker/entrypoint.d/4-convoy-tls.sh:/etc/entrypoint.d/4-convoy-tls.sh:ro" \
        -v "$root/docker/entrypoint.d/42-convoy-web-server.sh:/etc/entrypoint.d/42-convoy-web-server.sh:ro" \
        -v "$root/docker/caddy/convoy-internal.caddyfile:$etc/caddyfile.d/convoy-internal.caddyfile:ro" \
        -v "$root/docker/caddy/convoy-anchor-any-host.caddyfile:$etc/caddyfile.d/convoy-anchor-any-host.caddyfile:ro" \
        -v "$root/docker/caddy/convoy-server.caddyfile:$etc/caddyfile-server.d/convoy-server.caddyfile:ro" \
        -v "$root/docker/caddy/convoy-global.caddyfile:$etc/caddyfile-global.d/convoy-global.caddyfile:ro" \
        -v "$root/docker/caddy/convoy-log.caddyfile:$etc/log-format/convoy.caddyfile:ro" \
        "$image")") || exit 1
    container="${containers[-1]}"
    port="$(docker port "$container" 8443 | head -n 1 | sed 's/.*://')"
    for _ in $(seq 30); do
        [[ "$(get panel.example.com /)" == 200* ]] && break
        sleep 1
    done
}
trap 'docker stop -t 1 "${containers[@]}" >/dev/null 2>&1; rm -rf "${work:?}"' EXIT
# get HOST PATH: status, Cache-Control and body.
get() {
    curl -sk --max-time 10 --connect-to "$1:443:127.0.0.1:$port" -D "$work/headers" "https://$1$2" > "$work/body"
    printf '%s|%s|%s' "$(sed -nE '1s/^HTTP[^ ]* ([0-9]+).*/\1/p' "$work/headers")" \
        "$(tr -d '\r' < "$work/headers" | sed -nE 's/^cache-control: //Ip' | tr '\n' ';')" "$(cat "$work/body")"
}
start off ""
expect "a page goes to the panel" "200||the panel /admin/servers" "$(get panel.example.com /admin/servers)"
expect_part "a script that's there is cached for a year" "max-age=31536000" "$(get panel.example.com /build/here-abc.js)"
expect "one that isn't is a 404 nothing keeps" "404|no-store;|" "$(get panel.example.com /build/gone-abc.js)"
expect "so is a missing picture" "404|no-store;|" "$(get panel.example.com /nothere.png)"
expect_part "the API's own files still reach the panel" "the panel /api/docs/application.json" "$(get panel.example.com /api/docs/application.json)"
expect_part "Anchor on another name reaches it too" "the panel /api/anchor/config" "$(get old.example.com /api/anchor/config)"
get panel.example.com "/auth/reset-password/SECRET1?email=a@b.c" >/dev/null
get panel.example.com "/auth/invite/SECRET2" >/dev/null
get panel.example.com "/auth/callback?code=SECRET3&state=SECRET4" >/dev/null
sleep 1
log="$(docker logs "$container" 2>&1 | grep 'handled request')"
expect_part "the access log has the pages people opened" '"uri": "/admin/servers"' "$log"
expect_part "with a reset link's token left out" '"uri": "/auth/reset-password/[redacted]?email=a@b.c"' "$log"
expect_not "and every other secret in a link" "SECRET" "$log"
expect_not "without headers" "User-Agent" "$log"
expect_not "or the panel's scripts" "/build/here-abc.js" "$log"

# With certificates it gets by itself, here from its own authority. A name it
# has none for used to fail the handshake.
start on "local_certs"
expect "a node on the panel's old domain still reaches it" "200||the panel /api/anchor/config" "$(get old.example.com /api/anchor/config)"
expect_part "and people are sent to the new one" "308" "$(get old.example.com /servers)"
expect_part "with the certificate of the new one" "panel.example.com" \
    "$(openssl s_client -connect "127.0.0.1:$port" -servername old.example.com < /dev/null 2>/dev/null | openssl x509 -noout -ext subjectAltName)"

finish
