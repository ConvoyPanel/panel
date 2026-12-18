#!/bin/sh
# The panel's identity key, which every node and relay pins at enrollment
# (anchor enroll --panel-key) and checks the panel's replies against. Created
# at boot so the installer can print its fingerprint, and before any request
# needs it. The panel creates it on first use too, the same way.
#
# Runs in the web, worker and scheduler containers, which start together on
# one storage volume. The key goes into a temporary file and is linked into
# place, which fails if another container got there first, so none of them
# ever reads a half-written key or replaces another's. These scripts run as
# the web user, so the key is that user's, readable by it alone.

script_name="convoy-panel-key"

dir="${APP_BASE_DIR:-/var/www/html}/storage/anchor"
key="$dir/identity.key"

[ -f "$key" ] && exit 0

if ! { mkdir -p "$dir" && chmod 700 "$dir"; }; then
    echo "🛑 ERROR ($script_name): couldn't create $dir for the panel's key" >&2
    exit 1
fi

tmp="$dir/.identity-$$"
( umask 077; head -c 32 /dev/urandom | base64 > "$tmp" ) \
    || { rm -f "$tmp"; echo "🛑 ERROR ($script_name): couldn't write the panel's key in $dir" >&2; exit 1; }

if ln "$tmp" "$key" 2>/dev/null; then
    echo "🔑 $script_name: created the panel's identity key"
fi
rm -f "$tmp"

[ -f "$key" ] || { echo "🛑 ERROR ($script_name): couldn't create the panel's key in $dir" >&2; exit 1; }
exit 0
