#!/usr/bin/env bash
#
# Fixture tests for the redaction and env.json steps of `convoy support`
# (docker/convoy). Run from anywhere: tests/cli/redact.sh
#
# A failing case prints a diff. To accept a deliberate change in the output,
# re-run with UPDATE=1 and review the fixture diff before committing it.

set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
fixtures="$here/fixtures"

# shellcheck source=docker/convoy
source "$here/../../docker/convoy"

failures=0
fail() { printf 'FAIL: %s\n' "$*" >&2; failures=$(( failures + 1 )); }
pass() { printf 'ok:   %s\n' "$*"; }

compare() {
    local name="$1" expected="$2" actual="$3"
    if [[ "${UPDATE:-0}" == 1 ]]; then
        cp "$actual" "$expected"
        pass "$name (fixture updated)"
    elif diff -u "$expected" "$actual"; then
        pass "$name"
    else
        fail "$name"
    fi
}

out="$(mktemp -d)"
trap 'rm -rf "$out"; [[ -n "${REDACT_SED:-}" ]] && rm -f "$REDACT_SED"' EXIT

redact_init "$fixtures/redact.env"
redact < "$fixtures/redact.input.log" > "$out/redact.log"
compare "redaction matches fixtures/redact.output.log" "$fixtures/redact.output.log" "$out/redact.log"

# Independently of the expected file: no secret value from the .env survives,
# in plain or JSON-escaped form.
while IFS=$'\t' read -r key value; do
    is_secret_key "$key" || continue
    [[ ${#value} -ge 4 && ! "$value" =~ ^(null|true|false)$ ]] || continue
    for form in "$value" "${value//\//\\/}"; do
        if grep -qF -- "$form" "$out/redact.log"; then
            fail "$key's value survives redaction"
        fi
    done
done < <(env_each "$fixtures/redact.env")
pass "no secret value from the .env survives"

for pattern in '9f0c2e1a-3b4d-4e5f-8a9b-0c1d2e3f4a5b' 'Hunter2' 'abc123def456' 'hex0123456789' 'dXNlcjpwYXNzd29yZA' \
               'abcdefghijklmnopqrstuvwxyz0123456789' 'eyJpdiI6' 'b2xkLWtleS1vbGQta2V5' 'abcdef123456' 'k_9876543210' 'Old\\"Pass' 'c2lnbmF0dXJl' \
               'fakeCsrfTokenForTheRedactionFixtureNo1' 'ak_5f2e8c1d9b7a' 'tk_7f3a9c2e5b1d' 'cHJveHk6c2VjcmV0' 'Snd0U2lnbmF0dXJl' \
               'rememberme123' 'fakeCsrfTokenForTheRedactionFixtureNo2' 'Second4csrf5value6here7' 'escapedbearer123' 'escapednegotiate456' 'escapedtoken321' \
               'OneSlashTail' 'TwoSlashTail' '6629fae49393a05397450978507c4ef1'; do
    if grep -qF -- "$pattern" "$out/redact.log"; then
        fail "pattern-matched secret survives: $pattern"
    fi
done
pass "no pattern-matched secret survives"

# What diagnosis needs is still there.
for keep in 'https://panel.example.com' 'pve1.example.com:8006' 'root@pam!convoy=' 'theme=dark' 'GuzzleHttp\\Exception\\ConnectException(code: 0)' \
            'Basic checks passed' 'mail username null' '"remember":true' '"name\":\"x\"' 'CurlFactory.php:275' \
            '"uri": "/login"' '"Accept": ["application/json"]' '"X-Inertia-Version":["7c1e5f0a"]' '"X-Ratelimit-Remaining":["59"]' \
            '"Authorization":["Token [redacted]"]' '"Proxy-Authorization":["Basic [redacted]"]' '"authorization":"Digest [redacted]"' '\"accept\":[\"application'; do
    grep -qF -- "$keep" "$out/redact.log" || fail "redaction removed something it should keep: $keep"
done
pass "non-secrets survive"

# A redacted line of JSON is still JSON, and so is JSON nested in one of its
# strings: replacing a value mustn't take the \ of an escaped quote with it.
if command -v python3 >/dev/null 2>&1; then
    if python3 - "$fixtures/redact.input.log" "$out/redact.log" <<'PY'
import json, sys

def parses(line):
    try:
        value = json.loads(line)
        for field in value.values() if isinstance(value, dict) else []:
            if isinstance(field, str) and field.startswith("{"):
                json.loads(field)
    except ValueError:
        return False
    return True

with open(sys.argv[1]) as before, open(sys.argv[2]) as after:
    for number, (a, b) in enumerate(zip(before, after), 1):
        if parses(a) and not parses(b):
            sys.exit(f"line {number} is no longer JSON: {b.strip()}")
PY
    then
        pass "JSON stays valid"
    else
        fail "redaction broke a line of JSON"
    fi
fi

support_env_json "$fixtures/redact.env" > "$out/env.json"
compare "env.json matches fixtures/redact.env.json" "$fixtures/redact.env.json" "$out/env.json"
if command -v python3 >/dev/null 2>&1; then
    python3 -m json.tool "$out/env.json" > /dev/null || fail "env.json is not valid JSON"
fi
if grep -qF 'p4ss.w0rd' "$out/env.json" || grep -qF 'tok_1234567890abcdef' "$out/env.json"; then
    fail "env.json carries a secret value"
fi

# The dotenv reader, which both of the above depend on.
[[ "$(env_get "$fixtures/redact.env" REDIS_PASSWORD)" == "redis-secret-value-1234" ]] || fail "env_get: double quotes"
[[ "$(env_get "$fixtures/redact.env" MAIL_PASSWORD)" == "quoted pass with spaces" ]] || fail "env_get: single quotes"
[[ "$(env_get "$fixtures/redact.env" SOME_API_TOKEN)" == "tok_1234567890abcdef" ]] || fail "env_get: inline comment"
[[ "$(env_get "$fixtures/redact.env" CONVOY_TELEMETRY_ENABLED)" == "false" ]] || fail "env_get: export prefix"
env_get "$fixtures/redact.env" NOT_THERE >/dev/null && fail "env_get: missing key reported as present"
pass "dotenv parsing"

# ---- logs over the cap (SUPPORT_LOG_CAP)
request() { printf '2026-11-19T17:48:%02dZ handled request {"request": {"uri": "/%s"}, "status": %s}\n' "$1" "$2" "$3"; }
{
    printf '2026-11-19T17:48:00Z production.ERROR: the first error\n'
    for i in 1 2 3 4 5; do request "$i" page 200; done
    request 6 broken 500
} > "$out/web.log"
SUPPORT_SKIPPED=()
SUPPORT_LOG_CAP=100000 cap_file "$out/web.log" logs/web.log
[[ "$(wc -l < "$out/web.log")" == 7 && ${#SUPPORT_SKIPPED[@]} == 0 ]] || fail "cap_file: changed a log that fits"
SUPPORT_LOG_CAP=250 cap_file "$out/web.log" logs/web.log
[[ "$(wc -l < "$out/web.log")" == 2 ]] || fail "cap_file: didn't leave out only the requests that succeeded"
grep -q 'the first error' "$out/web.log" || fail "cap_file: lost the oldest error while there were requests to leave out"
[[ "${SUPPORT_SKIPPED[*]}" == *"requests that succeeded were left out"* ]] || fail "cap_file: the manifest doesn't say so"
SUPPORT_LOG_CAP=100 cap_file "$out/web.log" logs/web.log
[[ "$(cat "$out/web.log")" == *broken* && "$(wc -l < "$out/web.log")" == 1 ]] || fail "cap_file: didn't keep the end of a log that's all errors"
[[ "${SUPPORT_SKIPPED[*]}" == *"which start at 2026-11-19T17:48:06"* ]] || fail "cap_file: the manifest doesn't say where the log starts"
pass "logs over the cap"

if (( failures )); then
    printf '\n%d failure(s)\n' "$failures" >&2
    exit 1
fi
printf '\nall passed\n'
