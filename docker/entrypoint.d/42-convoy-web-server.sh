#!/bin/sh
# The parts of the web server's configuration that depend on this machine and
# on .env, which Caddy's own files can't work out. They go in /tmp, since the
# image's configuration belongs to root. docker/caddy/convoy-server.caddyfile
# and FRANKENPHP_CONFIG in the Dockerfile import them.

##########################################################################
# Threads
##########################################################################
# FrankenPHP starts two PHP threads per core. A few requests waiting for nodes
# that don't answer take all of them on a small machine, and the panel stops for
# everyone. It may start more while requests wait: up to 32, one for each 128 MB
# of memory beyond the 2 GB that everything else on the machine needs.
cores="$(nproc 2>/dev/null || echo 2)"
memory="$(awk '/^MemTotal:/ { printf "%d", $2 / 1024 }' /proc/meminfo 2>/dev/null)"
limit="$(cat /sys/fs/cgroup/memory.max 2>/dev/null)"
case "$limit" in
    ""|max|*[!0-9]*) ;;
    # The container's own limit, which holds only the panel.
    *) limit=$(( limit / 1048576 + 1536 )); [ "$limit" -ge "${memory:-0}" ] || memory="$limit" ;;
esac
threads=$(( (${memory:-2048} - 2048) / 128 ))
[ "$threads" -le 32 ] || threads=32
if [ "$threads" -gt $(( cores * 2 )) ]; then
    echo "max_threads $threads"
fi > "${CONVOY_RUNTIME_DIR:-/tmp}/convoy-threads.caddyfile" || exit 1

##########################################################################
# HTTP/3
##########################################################################
# Caddy names the port it listens on inside the container, 8443, which isn't
# the one browsers can reach. Behind a proxy, or with a certificate browsers
# don't trust, there is no HTTP/3 to name.
case "${CADDY_AUTO_HTTPS:-off} ${CONVOY_HTTPS_PORT:-443}" in
    on\ *[!0-9]*) port="" ;;
    on\ *) port="${CONVOY_HTTPS_PORT:-443}" ;;
    *) port="" ;;
esac
if [ -n "$port" ]; then
    echo "header Alt-Svc \"h3=\\\":$port\\\"; ma=2592000\""
else
    echo "header -Alt-Svc"
fi > "${CONVOY_RUNTIME_DIR:-/tmp}/convoy-server.caddyfile" || exit 1

exit 0
