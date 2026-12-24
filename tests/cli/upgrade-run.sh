#!/usr/bin/env bash
#
# Runs whole upgrades against a fake Docker (docker/convoy): what stops when,
# what an upgrade refuses before it stops anything, and what is running again
# after one fails, is interrupted or loses its terminal. Run from anywhere:
# tests/cli/upgrade-run.sh

# shellcheck disable=SC2016 # Scripts written for the fake Docker to run.
set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=docker/convoy
source "$here/../../docker/convoy"
set +e
# shellcheck source=tests/cli/fake-docker.sh
source "$here/fake-docker.sh"

# What `compose pull` brings: Convoy 6.0.1, under the tag the install follows.
with_new_release() {
    new_install
    cat > "$FAKE/on-pull" <<ON
#!/usr/bin/env bash
echo 6.0.1 > '$FAKE/images/sha256:panel601'
echo sha256:panel601 > '$FAKE/tags/ghcr.io_convoypanel_panel:6'
ON
    chmod +x "$FAKE/on-pull"
}
# The stops, starts, and the backup among them, without the seconds left.
steps() {
    sed -nE -e 's/^compose (stop|start|up|down)( -d --remove-orphans)?( --timeout [0-9]+)?(.*)$/\1\4/p' \
        -e 's/^compose exec .*(horizon:[a-z]+).*/\1/p' -e 's/^compose exec .*pg_dump.*/pg_dump/p' "$CALLS" \
        | grep -v horizon:status | tr '\n' ';'
}
states() { local service; for service in web worker scheduler; do printf '%s ' "$(state "$service")"; done; }
upgrade_log() { cat "$CONVOY_DIR"/backups/upgrade-*.log 2>/dev/null; }

with_new_release
image "" sha256:panel599 5.9.9
image "" sha256:anchor009 0.0.9
RUNNING_JOBS="2 1 0" run upgrade
expect "an upgrade stops, backs up, migrates, then starts the rest" \
    "0 stop scheduler;horizon:pause;stop worker;pg_dump;up web;up;" "$STATUS $(steps)"
expect_part "it says which jobs it waits for" "Still running: 2 jobs" "$OUT"
expect_part "and which release it moved to" "Upgrade complete: Convoy 6.0.1" "$OUT"
expect "everything runs" "running running running " "$(states)"
expect "images from before the replaced release are removed" "image rm sha256:anchor009;image rm sha256:panel599;" "$(grep '^image rm' "$CALLS" | sort | tr '\n' ';')"
expect_part "its messages are in a log too" "==> Upgrade complete: Convoy 6.0.1" "$(upgrade_log)"
expect "for its owner alone" "600" "$(stat -c '%a' "$CONVOY_DIR"/backups/upgrade-*.log)"
run up
expect "and convoy up then starts the new release" "0 up;" "$STATUS $(steps)"

# ---- refused before anything stops
new_install
image "$PANEL:5.0.2" sha256:panel502 5.0.2
sed -i 's/^CONVOY_VERSION=.*/CONVOY_VERSION=v5.0.2/' "$CONVOY_DIR/.env"
run upgrade
expect "an older release is refused" "1 " "$STATUS $(steps)"
expect_part "with both versions" "Convoy 5.0.2 is older than Convoy 6.0.0, which this install runs, so nothing was changed." "$OUT"
expect "GitHub's v is taken off the version" "5.0.2" "$(env_get "$CONVOY_DIR/.env" CONVOY_VERSION)"

new_install
sed -i 's/^CONVOY_VERSION=.*/CONVOY_VERSION=6.0.99/' "$CONVOY_DIR/.env"
PULL_FAILS=1 run upgrade
expect "a release that doesn't exist stops nothing" "1 " "$STATUS $(steps)"
expect_part "and is named" "there's no Convoy release called 6.0.99, so nothing was changed." "$OUT"
PULL_FAILS=1 MANIFEST="dial tcp: lookup ghcr.io: no such host" run upgrade
expect_part "a registry that can't be reached is something else" "Check that this machine can reach ghcr.io" "$OUT"
REGISTRY="$PANEL:6.0.99 postgres:1 redis:1" PULL_FAILS=1 run upgrade
expect "an Anchor image that doesn't exist stops nothing" "1 " "$STATUS $(steps)"
expect_part "and is named, not the release" "there's no image $(wanted_image relay), so nothing was changed. Set CONVOY_ANCHOR_VERSION in" "$OUT"
REGISTRY="$PANEL:6.0.99 $(wanted_image relay)" PULL_FAILS=1 run upgrade
expect_part "nor is any other" "there's no image $(wanted_image postgres), so nothing was changed. Correct its name in $CONVOY_DIR/compose.yml" "$OUT"

with_new_release
FREE=900 run upgrade
expect "too little disk space stops nothing" "1 " "$STATUS $(steps)"
expect_part "and says how much it takes" "needs 1.0 GB of free disk space for the backup and the new release, and this machine has 900 MB" "$OUT"

# ---- put back when it can't go on
with_new_release
echo "gzip: write error: No space left on device" > "$FAKE/dump-error"
run upgrade
expect "a failed backup leaves the old release running" "1 running running running " "$STATUS $(states)"
expect "on the old image" "sha256:panel600" "$(cat "$FAKE/image/web")"
expect_part "with the reason" "backups has no room for it" "$OUT"

with_new_release
printf '#!/usr/bin/env bash\nkill -INT "$PPID"\n' > "$FAKE/on-sleep"
chmod +x "$FAKE/on-sleep"
RUNNING_JOBS="2 2 2 2" run upgrade
expect "Ctrl-C while the worker finishes puts everything back" "130 running running running " "$STATUS $(states)"
expect "the worker takes jobs again" "running" "$(cat "$FAKE/horizon")"
expect_part "and it's called what it was" "interrupted." "$OUT"
expect_not "rather than Docker's failure" "Docker couldn't" "$OUT"

with_new_release
echo starting > "$FAKE/health-web"
printf '#!/usr/bin/env bash\nkill -INT "$PPID"\n' > "$FAKE/on-sleep"
chmod +x "$FAKE/on-sleep"
run upgrade
expect "Ctrl-C once the new release starts still starts the rest" "130 running running running " "$STATUS $(states)"

with_new_release
echo unhealthy > "$FAKE/health-web"; echo 3 > "$FAKE/restarts-web"
echo '[2026-12-23 04:24:14] production.ERROR: Duplicate email addresses. {"exception":"x"}' > "$FAKE/log/web"
run upgrade
expect "a new release that doesn't start leaves the worker and scheduler stopped" "1 running exited exited " "$STATUS $(states)"
expect_part "says so" "the panel didn't start, so the worker and scheduler are still stopped" "$OUT"
expect_part "and why" "  Duplicate email addresses." "$OUT"

# The SSH connection drops: nothing the upgrade prints arrives any more, and
# writing to a terminal that's gone fails.
with_new_release
( set -e; main upgrade ) 2> >(while read -r line; do [[ "$line" != *"Stopping the scheduler"* ]] || exit 0; done) >/dev/null < /dev/null
expect "an upgrade finishes after its terminal is gone" "0 sha256:panel601 running running running " "$? $(cat "$FAKE/image/worker") $(states)"
expect_part "and says in the log how it went" "Upgrade complete: Convoy 6.0.1" "$(upgrade_log)"

# ---- an install that's down
with_new_release
take_away "${SERVICES[@]}"
run upgrade
expect "a stack that's down has its database started for the backup" "0 up -d postgres;stop scheduler;stop worker;pg_dump;up web;up;" "$STATUS $(steps)"

# compose.yml from a release before the one that runs isn't an edit.
with_new_release
printf 'services:\n  web:\n    image: old\n  worker:\n    image: old\n' > "$CONVOY_DIR/compose.yml"
image "" sha256:panel599 5.9.9
cp "$CONVOY_DIR/compose.yml" "$FAKE/shipped/sha256:panel599"
run upgrade
expect "an older release's compose.yml is brought up to date" "" "$(diff "$CONVOY_DIR/compose.yml" "$here/../../compose.yml")"
with_new_release
sed -i '1i # my edit' "$CONVOY_DIR/compose.yml"
run upgrade
expect "an edited one is kept" "# my edit" "$(head -n 1 "$CONVOY_DIR/compose.yml")"
expect "with the new one next to it" "" "$(diff "$CONVOY_DIR/compose.yml.new" "$here/../../compose.yml")"

# ---- versions
expect "a prerelease is older than its release" "older" "$(compare_versions 6.0.0-alpha.8 6.0.0)"
expect "alpha.10 is newer than alpha.9" "newer" "$(compare_versions 6.0.0-alpha.10 6.0.0-alpha.9)"
expect "beta is newer than alpha" "newer" "$(compare_versions 6.0.0-beta.1 6.0.0-alpha.12)"
expect "the same is the same" "same" "$(compare_versions v6.0.0 6.0.0)"
expect "main can't be compared" "" "$(compare_versions main 6.0.0)"

# An upgrade across majors says what it waits for and how to clear it.
queue_size() { echo 3; }
sleep() { :; }
JOBS=$'JOB 2 MonitorBackupJob\nJOB 1 BuildServerJob\n'
expect "the queued jobs are listed" "2 MonitorBackupJob and 1 BuildServerJob" "$(queue_jobs worker)"
UPGRADE_QUEUE_TIMEOUT=2
out="$( ( queue_empty_or_die "Convoy 5.0.2" "Convoy 6.0.0" ) 2>&1 )"
expect_part "while it waits" "Still queued: 2 MonitorBackupJob and 1 BuildServerJob" "$out"
expect_part "and when it gives up" "still has 3 queued jobs after 0 minutes (2 MonitorBackupJob and 1 BuildServerJob)" "$out"
expect_part "with the command that clears them" "for queue in default sync webhooks; do convoy artisan horizon:clear --queue=\$queue --force; done" "$out"

finish
