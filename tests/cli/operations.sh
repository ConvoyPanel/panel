#!/usr/bin/env bash
#
# Checks the convoy command's day-two commands (docker/convoy): arguments they
# don't take, ports another program holds, a `$` in .env, what `up` and
# `restart` wait for and report, `ps`, `logs` and `backup`. Run from anywhere:
# tests/cli/operations.sh

# shellcheck disable=SC2016 # .env values with a $, on purpose.
set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=docker/convoy
source "$here/../../docker/convoy"
set +e

# shellcheck source=tests/cli/fake-docker.sh
source "$here/fake-docker.sh"
new_install

for command in "upgrade --help" "up -h" "down --help" "backup --help" "horizon --help"; do
    # shellcheck disable=SC2086 # Two words on purpose.
    run $command
    expect "convoy $command only prints help" "0 " "$STATUS $(changed)"
    expect_part "convoy $command says what it does" "convoy ${command% *} -- " "$OUT"
done
run up web
expect "convoy up web starts nothing" "1 " "$STATUS $(changed)"
expect_part "and names the command for it" "convoy restart web" "$OUT"
run down -v
expect "convoy down -v stops nothing" "1 " "$STATUS $(changed)"
expect_part "and says how to delete the volumes" "docker compose down -v" "$OUT"
run backup --to /tmp
expect "convoy backup --to makes no backup" "1 " "$STATUS $(changed)"

run status
expect "a command that doesn't exist runs nothing" "1 " "$STATUS $(changed)"
expect_part "and the one that does is named" "Did you mean 'convoy ps'?" "$OUT"
run help logs
expect_part "convoy help logs describes one command" "convoy logs web --errors" "$OUT"

# ---- up: starts, waits, and says where the panel is
run up
expect "convoy up starts the stack" "0 up -d --remove-orphans;" "$STATUS $(changed)"
expect_part "and prints the panel's address" "The panel is running at https://panel.example.com" "$OUT"
expect_not "with no word of a disk that has room" "disk space" "$OUT"
FREE=700 run up
expect_part "a disk that is nearly full is said" "700 MB of disk space left" "$OUT"
PORTS="0 " run up
expect "a web service that publishes nothing is left alone" "0 up -d --remove-orphans;" "$STATUS $(changed)"

# Docker can start the container without its ports once another program has
# them. A container like that is replaced, and `up` fails while they're taken.
HOLDER='LISTEN 0 511 *:80 *:* users:(("apache2",pid=812,fd=4),("apache2",pid=811,fd=4))'
PORTS="3 "
run up
expect "a panel without its ports is created again" "rm -f -s web;up -d --remove-orphans;" "$(changed)"
expect "and the command fails while they're taken" 1 "$STATUS"
expect_part "naming the port and the program" "is using port 80 (used by apache2)" "$OUT"
run upgrade
expect "an upgrade then stops before it changes anything" "1 " "$STATUS $(changed)"
PORTS="3 80,443,443," UP_FAILS=1 run up
expect_part "so does an up Docker fails" "is using port 80 (used by apache2)" "$OUT"
HOLDER="" PORTS="3 80,443,443,"

new_install
echo unhealthy > "$FAKE/health-web"; echo 3 > "$FAKE/restarts-web"
cat > "$FAKE/log/web" <<'LOG'
👉 41-convoy-panel-key
ERROR (preflight): DB_PASSWORD isn't the password of the user convoy in the database at postgres.
LOG
run up
expect "a panel that doesn't start fails convoy up" 1 "$STATUS"
expect_part "with the reason its start-up script gave" "  DB_PASSWORD isn't the password of the user convoy" "$OUT"

# With automatic HTTPS, a healthy panel without a certificate can't be opened.
new_install
cat > "$FAKE/log/web" <<'LOG'
{"level":"error","ts":1,"logger":"tls.obtain","msg":"could not get certificate from issuer","identifier":"panel.example.com","issuer":"acme","error":"[panel.example.com] solving challenge: panel.example.com: authorization failed: HTTP 400 urn:ietf:params:acme:error:dns - no valid A records found for panel.example.com (order=https://acme/1) (ca=https://acme)"}
LOG
CERTIFICATE=0 run up
expect "a panel without a certificate isn't a failed start" 0 "$STATUS"
expect_part "but its reason is printed" "The certificate authority answered: solving challenge: panel.example.com: authorization failed: HTTP 400 urn:ietf:params:acme:error:dns - no valid A records found for panel.example.com" "$OUT"
expect_not "and no address that wouldn't open" "The panel is running at" "$OUT"
echo "CONVOY_AUTO_HTTPS=off" >> "$CONVOY_DIR/.env"
CERTIFICATE=0 run up
expect_part "with a proxy or an own certificate nothing is checked" "The panel is running at" "$OUT"

# What a full disk leaves behind.
new_install
echo "# Bad file format reading the append only file appendonly.aof.1.incr.aof: make a backup of your AOF file" > "$FAKE/log/redis"
UP_FAILS=1 run up
expect "Redis's file is repaired when it can't be loaded, then the stack starts" "0 up -d --remove-orphans;stop redis;up -d --remove-orphans;" "$STATUS $(changed)"
new_install
echo "# Bad file format reading the append only file appendonly.aof.1.incr.aof: make a backup of your AOF file" > "$FAKE/log/redis"
touch "$FAKE/redis-broken"
UP_FAILS=1 run up
expect_part "a file that can't be repaired says so" "Redis can't load its data, and it couldn't be repaired" "$OUT"
new_install
touch "$FAKE/lost/postgres"
UP_FAILS=1 run up
expect "containers Docker lost track of are created again" "0 up -d --remove-orphans;down;up -d --remove-orphans;" "$STATUS $(changed)"
new_install
UP_FAILS=1 FREE=20 run up
expect_part "a full disk is named as the reason" "because the disk is full" "$OUT"

# Only an upgrade moves the panel to another release.
new_install
image "$PANEL:6.0.1" sha256:panel601 6.0.1
sed -i 's/^CONVOY_VERSION=.*/CONVOY_VERSION=6.0.1/' "$CONVOY_DIR/.env"
run up
expect "convoy up doesn't move to another release" "1 " "$STATUS $(changed)"
expect_part "and says what does" "from Convoy 6.0.0 to Convoy 6.0.1 without backing up the database, so nothing was done. Run 'convoy upgrade' instead." "$OUT"
run restart
expect "nor does convoy restart" "1 " "$STATUS $(changed)"
sed -i 's/^CONVOY_VERSION=.*/CONVOY_VERSION=6.0.9/' "$CONVOY_DIR/.env"
run up
expect "one that hasn't been downloaded is no different" "1 " "$STATUS $(changed)"
# To an older one there's no upgrade, which would only refuse it too.
new_install
run up
image "$PANEL:5.0.2" sha256:panel502 5.0.2
for version in 5.0.2 5.0.1; do
    sed -i "s/^CONVOY_VERSION=.*/CONVOY_VERSION=$version/" "$CONVOY_DIR/.env"
    for command in up restart; do
        run "$command"
        expect "convoy $command doesn't move to an older release, $version" "1 " "$STATUS $(changed)"
        expect_part "and says how to stay" "To stay on Convoy 6.0.0, set CONVOY_VERSION=6.0.0 in $CONVOY_DIR/.env." "$OUT"
        expect_not "not to upgrade" "convoy upgrade" "$OUT"
    done
done
run down
run up
expect_part "also after convoy down" "Convoy 5.0.1 is older than Convoy 6.0.0, which this install runs" "$OUT"
new_install
run up
run down
image "$PANEL:6" sha256:panel601 6.0.1
run up
expect "also after convoy down, when no container says what ran" "1 " "$STATUS $(changed)"
new_install
take_away "${SERVICES[@]}"
run up
expect "a first start has nothing to compare with" "0 up -d postgres;up -d --remove-orphans;" "$STATUS $(changed)"

# An older release isn't started on a newer one's database, also when neither a
# container nor .convoy-release tells what ran.
newer=2999_01_01_000000_from_later
for command in up restart upgrade; do
    new_install
    take_away "${SERVICES[@]}"
    echo "$newer" > "$FAKE/ran-convoy"
    run "$command"
    expect "convoy $command starts no panel on a newer release's database" "1 up -d postgres;" "$STATUS $(changed | sed 's/^pull;//')"
    expect_part "and says why" "the database was last used with a newer release than Convoy 6.0.0, so the panel wasn't started." "$OUT"
    expect_part "and how to go on" "set CONVOY_VERSION to it in $CONVOY_DIR/.env, then run 'convoy $command' again." "$OUT"
done
new_install
echo "$newer" > "$FAKE/ran-convoy"
run up
expect "a panel that already runs isn't asked" "0 up -d --remove-orphans;" "$STATUS $(changed)"
take_away "${SERVICES[@]}"
echo "psql: error: connection refused" > "$FAKE/psql-error"
run up
expect "a database that can't be asked doesn't stop convoy up" "0 up -d postgres;up -d --remove-orphans;" "$STATUS $(changed)"
expect_part "but it's said" "couldn't find out whether the database was last used with a newer release" "$OUT"
# Upgraded with Docker's own commands, then set back.
new_install
run up
image "$PANEL:6.0.1" sha256:panel601 6.0.1
for service in web worker scheduler; do echo sha256:panel601 > "$FAKE/image/$service"; done
run up
expect "nor is a newer panel replaced by an older one" "1 " "$STATUS $(changed)"
expect_part "whatever .convoy-release says" "Convoy 6.0.0 is older than Convoy 6.0.1, which this install runs" "$OUT"

# ---- another domain
new_install
STRANDED="sam@example.com has a passkey as the only second step and will need a recovery code."
RUNNING_URL=https://cloud.example.org
run up
expect "without a terminal, a move is announced and goes on" "0 up -d --remove-orphans;" "$STATUS $(changed)"
expect_part "with who needs a recovery code" "$STRANDED" "$OUT"
run restart
expect_part "a restart that moves the panel says it too" "moves from cloud.example.org to panel.example.com" "$OUT"
STRANDED="" run up
expect_not "nobody is named if nobody is locked out" "Passkeys" "$OUT"
STRANDED=none run up
expect "a release that can't tell moves without a word" "0 up -d --remove-orphans;" "$STATUS $(changed)"
STRANDED="" RUNNING_URL=https://panel.example.com

# ---- restart
new_install
run restart
expect "a restart keeps the containers whose settings didn't change" \
    "0 up -d --remove-orphans;restart web worker scheduler postgres redis relay;" "$STATUS $(changed)"
echo "SESSION_LIFETIME=60" >> "$CONVOY_DIR/.env"
run restart
expect "and applies a change to .env, which makes new ones" "0 up -d --remove-orphans;" "$STATUS $(changed)"
echo "SESSION_LIFETIME=90" >> "$CONVOY_DIR/.env"
run restart worker
expect "one service too" "0 up -d --remove-orphans worker;" "$STATUS $(changed)"
run restart wrk
expect "a service that doesn't exist restarts nothing" "1 " "$STATUS $(changed)"
expect_part "and lists the ones that do" "The services are postgres, redis, relay, scheduler, web and worker." "$OUT"

# ---- ps and logs
new_install
put worker exited
run ps
expect_part "convoy ps shows a stopped service" "worker     Exited (137) 2 minutes ago" "$OUT"
expect_part "and says so below the table" "worker isn't running. Start everything with 'convoy up'." "$OUT"
expect_part "next to the ones that run" "Up 3 minutes (healthy)" "$OUT"
expect_part "with the ports they publish" "80 443" "$OUT"
take_away relay
run ps
expect_part "one without a container too" "relay      Not created" "$OUT"
run logs wrk
expect_part "logs of a service that doesn't exist" "there's no service called 'wrk'" "$OUT"
run logs relay
expect_part "logs of a stack that's down" "relay has no container. Start it with 'convoy up'." "$OUT"
cat > "$FAKE/log/web" <<'LOG'
2026-12-23T04:23:14.841023Z {"level":"info","msg":"handled request","status":200}
2026-12-23T04:24:14.841023Z [2026-12-23 04:24:14] production.ERROR: cURL error 28: Connection timed out {"exception":"[object] (Illuminate)
2026-12-23T04:24:14.841023Z [stacktrace]
LOG
run logs --errors
expect "convoy logs --errors prints the panel's own errors, one per line" "2026-12-23 04:24:14  cURL error 28: Connection timed out" "$OUT"

# ---- one command at a time
(
    exec 8>>"$CONVOY_DIR/.convoy.lock"
    flock 8
    echo "upgrade (started Dec 23, 04:20)" > "$CONVOY_DIR/.convoy.lock"
    run backup
    printf '%s %s\n' "$STATUS" "$OUT" > "$work/locked"
)
expect_part "a second command waits its turn" "1 error: 'convoy upgrade (started Dec 23, 04:20)' is still running, so nothing was done." "$(cat "$work/locked")"

# ---- backup
in_backups() { find "$CONVOY_DIR/backups" -type f -printf '%f\n' 2>/dev/null | sed -E 's/[0-9]{8}T[0-9]{6}Z/T/' | sort | tr '\n' ' '; }
new_install
run backup
expect "without a terminal a backup prints only its path" "0 1" "$STATUS $(grep -c . <<<"$OUT")"
expect "and keeps the key next to the dump" "convoy-T.identity.key convoy-T.sql.gz " "$(in_backups)"
new_install
DUMP="CREATE TABLE users ();" run backup
expect "a dump that was cut off is no backup" "1 " "$STATUS $(in_backups)"
new_install
echo "gzip: write error: No space left on device" > "$FAKE/dump-error"
run backup
expect "nor is one the disk had no room for" "1 " "$STATUS $(in_backups)"
expect_part "which says why" "backups has no room for it" "$OUT"
new_install
KEY_ERROR="Error response from daemon: container is restarting" run backup
expect "a backup without the panel's key fails" "1 " "$STATUS $(in_backups)"
expect_part "with the reason" "container is restarting" "$OUT"
new_install
SERVICES=(web worker scheduler redis relay)
run backup
expect "with an own database only the key is saved" "0 convoy-T.identity.key " "$STATUS $(in_backups)"
expect_part "and the command says so" "uses its own database, which isn't in the backup" "$OUT"
SERVICES=(web worker scheduler postgres redis relay)

# ---- the admin's own certificate
new_install
echo "CONVOY_AUTO_HTTPS=off" >> "$CONVOY_DIR/.env"
mkdir "$CONVOY_DIR/tls"
echo CERT > "$CONVOY_DIR/tls/panel.crt"
run up
expect_part "a certificate needs its key" "needs both" "$OUT"
echo PRIVATE > "$CONVOY_DIR/tls/panel.key"
echo changed > "$FAKE/own-says"
run up
expect "the panel gets a new certificate, and restarts to serve it" "CERT  PRIVATE " "$(tr '\n' ' ' < "$FAKE/own-certificate")"
new_install
echo "CONVOY_AUTO_HTTPS=off" >> "$CONVOY_DIR/.env"
for service in "${SERVICES[@]}"; do put "$service" running; done
mkdir "$CONVOY_DIR/tls"
echo CERT > "$CONVOY_DIR/tls/panel.crt"
echo PRIVATE > "$CONVOY_DIR/tls/panel.key"
echo changed > "$FAKE/own-says"
run up
expect "when it was running already" "0 up -d --remove-orphans;restart web;" "$STATUS $(changed)"
echo "" > "$FAKE/own-says"
run up
expect "and not again" "0 up -d --remove-orphans;" "$STATUS $(changed)"
echo "panel.key doesn't belong to the certificate in panel.crt." > "$FAKE/own-says"
echo 1 > "$FAKE/own-status"
run up
expect "a pair that doesn't fit changes nothing" "1 " "$STATUS $(changed)"
expect_part "and is named" "panel.key doesn't belong to the certificate in panel.crt." "$OUT"

new_install
cd "$CONVOY_DIR" || exit 1
dollars() { printf '%s\n' "$@" > .env; warn_env_dollars .env 2>&1; }
expect_part "a \$ Compose would cut is named" "DB_PASSWORD in .env has a \$" "$(dollars 'DB_PASSWORD=Ext$Pg9-Pass')"
expect_part "in double quotes too" "A='...'" "$(dollars 'A="x$y"')"
expect_part "and with braces" "without \$y" "$(dollars 'A=x${y}')"
expect "single quotes are fine" "" "$(dollars "A='Ext\$Pg9-Pass'")"
expect "so is \$\$" "" "$(dollars 'A=Ext$$Pg9-Pass')"
expect "a reference to another key" "" "$(dollars 'APP_NAME=Convoy' 'MAIL_FROM_NAME="${APP_NAME}"')"
expect "a default" "" "$(dollars 'A=${NOPE:-x}')"
expect "a comment" "" "$(dollars '# costs $five' 'A=x # $five')"
expect "and a \$ no name follows" "" "$(dollars 'A=x$9$' 'B=')"
: > .env

# An edited compose.yml keeps its edits, and its relay moves with the release.
new="$work/new.yml"
sed -E 's/(CONVOY_ANCHOR_VERSION:-)[^}]*/\19.9.9/' "$here/../../compose.yml" > "$new"
sed -i '1i # my edit' compose.yml
cp compose.yml "$work/edited.yml"
out="$(update_relay_version "$new" 2>&1)"
expect_part "the relay's version moves" "Moved the relay in compose.yml to Anchor 9.9.9" "$out"
expect "and nothing else does" "2" "$(diff "$work/edited.yml" compose.yml | grep -c '^[<>]')"
expect "a file that's already there stays quiet" "" "$(update_relay_version "$new" 2>&1)"
sed -i 's#ghcr.io/convoypanel/anchor#mirror.example/anchor#; s/9\.9\.9/0.0.1/' compose.yml
cp compose.yml "$work/edited.yml"
expect_part "another image is only reported" "runs an image you chose" "$(update_relay_version "$new" 2>&1)"
expect "and kept" "" "$(diff "$work/edited.yml" compose.yml)"

finish
