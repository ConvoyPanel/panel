#!/bin/sh
# The panel's own certificate, for an install without automatic HTTPS: one on an
# IP address, which no public CA issues for, or one behind the admin's own proxy.
#
# Runs before serversideup's 5-generate-ssl.sh, which generates a CN=localhost
# certificate marked as a CA whenever it finds none. That one changed with every
# new container, so every upgrade, and Anchor refuses a CA as a server
# certificate whatever trusts it. This one names APP_DOMAIN, is no CA, and is
# kept in the storage volume. The panel's identity key vouches for it to Anchor,
# which accepts it because the key it pinned signs its fingerprint, and keeping
# it the same across upgrades means Anchor doesn't have to fetch the new one.

script_name="convoy-tls"

[ "${SSL_MODE:-off}" = "off" ] && exit 0

cert="${SSL_CERTIFICATE_FILE:-/etc/ssl/private/self-signed-web.crt}"
key="${SSL_PRIVATE_KEY_FILE:-/etc/ssl/private/self-signed-web.key}"

# 5-generate-ssl.sh writes a certificate here whatever the HTTPS mode, and fails
# the container if the directory is missing, as it is on a new storage volume.
mkdir -p "$(dirname "$cert")" "$(dirname "$key")" || exit 1

[ "${CADDY_AUTO_HTTPS:-on}" = "off" ] || exit 0
domain="${APP_DOMAIN:-localhost}"

case "$domain" in
    *:*|*[!0-9.]*) san_type=DNS ;;
    *) san_type=IP ;;
esac
# An IPv6 literal has colons and is an IP too.
case "$domain" in
    *:*) san_type=IP ;;
esac
san="$san_type:$domain"

# The subject too, because OpenSSL prints an IPv6 address in the SAN written out.
if [ -f "$cert" ] && [ -f "$key" ] \
    && openssl x509 -in "$cert" -noout -subject -ext subjectAltName 2>/dev/null | grep -qF "$domain"; then
    exit 0
fi

echo "🔐 $script_name: generating the panel's certificate for $domain"
openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes \
    -keyout "$key" -out "$cert" -days 3650 \
    -subj "/CN=$domain" \
    -addext "subjectAltName=$san" \
    -addext "basicConstraints=critical,CA:FALSE" \
    -addext "keyUsage=critical,digitalSignature" \
    -addext "extendedKeyUsage=serverAuth" >/dev/null 2>&1 \
    || { echo "🛑 ERROR ($script_name): couldn't generate the panel's certificate" >&2; exit 1; }
chmod 600 "$key"
exit 0
