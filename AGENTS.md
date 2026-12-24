# AGENTS.md

## Generated frontend artifacts

These are NOT committed (matches the existing `routeTree.gen.ts` convention):

- `resources/scripts/routeTree.gen.ts` — TanStack Router file-based route tree
- `resources/scripts/wayfinder/` — Wayfinder typed route helpers
- `resources/scripts/types/generated.d.ts` — Spatie typescript-transformer output (DTOs + enums)
- `resources/scripts/types/typescript-transformer-manifest.json`

Regenerate with `ddev npm run types:generate` (also runs automatically via `predev` / `prebuild`). CI should run the generators before typecheck/build; a clean-tree assertion afterwards catches anything that drifted.

## Frontend code style

**Arrow functions, not `function` declarations.** Components, hooks, helpers and
callbacks are all `const x = () => …`, with a separate `export default x` at the
bottom where a default export is needed. This is what the codebase already does
almost everywhere (`features/**`, `components/ui/**`); the few `function Foo()`
declarations left are strays, not a second accepted style. Convert them when you
touch them.

## Frontend design consistency

The UI must read as **one app**, not a patchwork of per-page styles. Before building any
screen, find the closest existing one and reuse its structure, spacing, and components —
do not invent new paddings, gaps, type scales, or bespoke card layouts.

- **Reuse components, not one-offs.** Build on `components/ui/*` (`Card`, `Table`,
  `Progress`, `Typography`, …). Match the established grid rhythm (`gap-2` / `gap-4`) and the
  standard `Card` padding — don't hand-roll different padding per section.
- **Page actions never share the heading's row.** An `<h1>` (`Heading`) owns its line —
  only badges and a status indicator may sit beside it, and the identity line under it
  (an email, an FQDN, a hostname) belongs to the heading, not to the actions. Every
  control that *does* something — buttons, create dialogs, dropdowns, filter selects —
  goes in a `PageToolbar` on the next row: filters as children on the left, actions on
  the right, exactly where `DataTableToolbar` puts them. That way a page backed by a
  table and a page backed by cards put their buttons at the same place and height, and a
  long name never crushes the buttons against the right edge. Never re-create the row by
  hand with `justify-between` or `ml-auto`.
- **Favor data density.** No large card wrapping a single small number. Pack related stats
  into one card as a definition list (`<dl>` with `<dt className='text-xs text-muted-foreground'>`
  / `<dd>`), the way `Client/Server/Overview/SpecificationsCard.tsx` does. A screen full of
  near-empty cards is a smell.
- **Format consistently.** Bytes go through `byte-size` (`byteSize(n, { units: 'iec' })`), the
  same as the rest of the app, and other numbers through `formatNumber` (`utils/format.ts`):
  both write them the way the panel's language does. Not `toFixed` or an ad-hoc formatter.

When in doubt, mirror an existing page verbatim rather than introducing a new pattern.

## Frontend copy

The panel labels things; it does not narrate them. Most UI prose in this codebase was
written one screen at a time and drifted into a house voice — balanced clauses, a
semicolon, a knowing little reveal at the end — that reads like documentation being
recited at the user. Do not add more of it, and strip it when you touch a screen.

The full rules, including capitalization, dialogs, errors and command-line output, are in
[docs/writing.md](docs/writing.md).

- **Don't write page subtitles.** A page under an `<h1>` gets no explanatory paragraph.
  If the heading is a decent noun (`Audit Log`, `Users`, `Storage`), the gloss under it is
  the heading again in more words. Delete it rather than rewriting it shorter. Same for
  section headers inside a page.
- **Never state system policy in UI chrome.** Retention windows, precedence rules, sync
  behavior, what the backend does on a schedule — these are not descriptions, they are
  rules, and a subtitle is the wrong place to publish one. The tell is that the reader
  can't act on it and it raises a question it doesn't answer: "operational events age
  out" (after how long?), "once Convoy knows about it" (when is that?). If a rule genuinely
  needs to be visible, attach it to the control or row it governs, with the real number
  in it — otherwise leave it out.
- **Empty states say what's missing and the next action.** One short line, concrete and
  imperative: `No storages` / `Add a storage on this node.` Not lore about how the system
  will eventually notice ("Run the install command on a Proxmox host and it will show up
  here, having already described itself.").
- **Cut the writerly cadence.** No semicolon-balanced pairs, no "not X, but Y", no
  trailing participial reveal, no sentence whose job is tone. This applies to headers,
  empty states, form hints, toasts, dialog bodies and tooltips alike — the disease is
  everywhere, not just on page headers.
- **Prefer no text to filler text.** If you can't say something the user can act on,
  the correct amount of copy is zero.

## Frontend translation

UI text goes through [Lingui](https://lingui.dev). The English stays in the code and is the
message; `npm run i18n:extract` collects it into `resources/locales/*/messages.po`, and CI fails
if the committed catalogs are out of date. Every screen is wrapped, so new text has to be too.

- In components and hooks: `<Trans>` and `t` from `useLingui()`, both from `@lingui/react/macro`.
- At the top of a file (label maps, nav arrays, column defs, route `staticData`): `msg` from
  `@lingui/core/macro`, translated where it renders with `i18n._(…)`. A `t` there runs once, when
  the file loads, and stays English.
- Keep a sentence whole: `` t`${type} fingerprint` ``, never a translated word glued to English.
- Zod messages in exported schemas: the function form, ``{ error: () => t`…` }``.
- Text from the server (validation errors, `message`, `detail`) is translated by Laravel, not
  wrapped here (see below). Admin-entered names aren't translated.

The panel ships in German, Spanish, and Simplified and Traditional Chinese (`de`, `es`, `zh-CN`,
`zh-TW`). Changing an English message drops its translations, and it shows in English until someone
translates it again, so fill in the empty `msgstr`s when you can. Match the words the catalog
already uses. For dates use date-fns `PP`/`PPp` or `lib/dates.ts`, never a pattern like `MMM d`.

Check a screen in the pseudo-locale (`en-XA`, offered on the profile page in debug mode): text
that isn't accented skipped translation.

## Backend translation

Text a person reads goes through `__()`, or `trans_choice()` for a count, with the English as the
key: `__('No storage on :node accepts ISOs.', ['node' => $node->name])`. Run
`php artisan lang:extract` after changing one; it writes `lang/en.json`, and CI fails if the
committed file is out of date.

- Translations are in `lang/<locale>.json`, and Laravel's stock messages in `lang/<locale>/`.
- Pass one plain string. No interpolation, `sprintf` or joining: the extractor refuses it.
- Leave these in English: logs, commands, what Anchor and the provisioner scripts read, and
  messages the code matches by their wording (`ConnectionErrorCode`, `FailureCause`). Queued jobs
  and commands run in English, so what they store reads the same for everyone.
- Never branch on a message's text in the SPA. Check the field or the `code`.
- A refusal with a message is a `RefusedException`, such as
  `RefusedException::conflict('relay_in_use', __('…'))`. The code names the reason in snake_case and doesn't change
  after a release.
- Email copy is in `emails/templates` as `t('…')`, which builds to `__()`. Rebuild with
  `npm run build` in `emails/`.

## Frontend data layer

Don't hand-roll what the wrappers already do. Per `features/<domain>/api.ts`:

- **Fetch** via `apiFetch` + a Wayfinder route object — never raw `axios`/`fetch` or hardcoded URLs.
  Reads are `queryOptions` + a `useX` hook (`@tanstack/react-query`).
- **Mutate** with `useMutation`; update the cache with `useQueryMutator`, surface server errors with
  `handleFormErrors(e, form.setError)`. Don't call `apiFetch` straight from a click handler.
- **Forms** are react-hook-form + `zodResolver`, with the `zod` schema exported from `api.ts`. Use the
  `Form` field wrappers (`InputForm`, `SelectForm`, `CheckboxForm`, …) and `FormButton` — not bare
  `Input`/`Select` + `useState`.
- **Clipboard** goes through the `useClipboard` hook, not `navigator.clipboard` directly.

Reference: `features/template-groups`. Admin controllers are served under both
`/api/admin` and `/api/application/v1`, so Wayfinder emits URI-keyed dicts — reference the admin URI
explicitly (see `features/tokens/api.ts`).

## Local development (ddev)

Local dev runs on [ddev](https://ddev.com) with **Postgres 17**. One-time setup:

```bash
ddev start                        # web + postgres + redis + horizon + scheduler
ddev composer install
ddev artisan migrate              # or: ddev artisan migrate:fresh
ddev npm install && ddev npm run build
```

The app is served at https://convoy.ddev.site. For frontend HMR, run `ddev npm run dev`
(Vite is served at https://convoy.ddev.site:3000).

Roll back the database while iterating on migrations (replaces the old Makefile snapshot hack):

```bash
ddev snapshot --name pre-migration
ddev snapshot restore pre-migration
```

## End-to-end tests (Playwright)

The Playwright suite lives in `tests/e2e/` and runs **inside the ddev web container**, like the rest
of Node. Its headless Chromium runs there too: `.ddev/config.yaml` installs the libraries it needs
through `webimage_extra_packages`, and `PLAYWRIGHT_BROWSERS_PATH` keeps the browser under
`node_modules/.cache` so it survives `ddev restart`. Nothing is installed on the host.

One-time setup (and again after `npm ci`, which clears the browser):

```bash
ddev restart                      # picks up the Chromium libraries
ddev npm run test:e2e:install     # downloads headless Chromium into the container
```

Add this to the panel's `.env` so the catalog specs read the fixture instead of the live CDN.
`tests/e2e/fixtures/registry.json` is served on that port while the suite runs:

```dotenv
IMAGE_REGISTRY_URL=http://127.0.0.1:4174/registry.json
```

Then:

```bash
ddev npm run test:e2e                         # everything except @live
ddev npm run test:e2e -- catalog            # one spec file
ddev npm run test:e2e -- --grep @live         # needs PROXMOX_* exported, see below
```

- **Base URL.** It is `E2E_BASE_URL`, then ddev's `DDEV_PRIMARY_URL`, so it is the project you
  run it in. Outside ddev it falls back to `https://convoy-pr168.ddev.site`. Certificate errors are
  ignored because the container doesn't trust mkcert's CA.
- **Fixtures.** Global setup runs `php artisan db:seed --class=E2eSeeder` before every run. It
  resets three accounts: `admin@e2e.test` (Superadmin), `user@e2e.test` (no role) and
  `guest@e2e.test` (guest), all with the password `password`. It also switches guest accounts off,
  deletes the `E2E …` roles and the images an earlier run imported or uploaded, recreates the
  `E2E Uploads` image, and switches off the limits of the `E2E Limits` server (created with a
  placeholder node on the first run). A run therefore works on a fresh `migrate:fresh` and on a reused database
  alike. It is also why the runner must sit where `php artisan` can reach the panel's database. Set
  `E2E_SKIP_SEED=1` to point the suite at a panel you've seeded yourself.
- **Isolation.** The specs share one database and one global guest switch, so they run with one
  worker.
- **No outside hosts.** Chromium can resolve only the base URL's host, `localhost`/`127.0.0.1`,
  and `PROXMOX_FQDN` when it is set. A request to any other host fails at once, so a spec never
  waits on a third-party server.
- **`@live` specs.** Specs that need a real node are in `tests/e2e/live/`, tagged `@live`. They skip
  unless `PROXMOX_FQDN`, `PROXMOX_TOKEN_ID` and `PROXMOX_TOKEN_SECRET` are set in the runner's
  environment, not just in `.env` (see Live End-to-End Testing).
- **Reports.** Traces and screenshots of failures land in `tests/e2e/.results`, and the HTML report
  in `tests/e2e/.report`. Both are gitignored.

CI runs the same suite (minus `@live`) in the `e2e` job of `.github/workflows/tests.yml`, against
`php artisan serve`.

## Running PHP, Composer, Artisan, and npm

There is no host-side `php` / `composer` / `node`; they run inside the ddev web container:

- `ddev artisan <command>` — Artisan
- `ddev composer <command>` — Composer (the stack is up during `ddev start`, so
  `post-autoload-dump`'s `package:discover` connects to cache/DB fine)
- `ddev npm <command>` — npm runs in-container (so `types:generate` can call
  `php artisan` directly)
- `ddev ssh` — open a shell in the web container

DB / Redis / mail are configured via `web_environment` in `.ddev/config.yaml`, whose values
override `.env` (Laravel's Dotenv does not overwrite real env vars). `ext-gmp` is added
via `webimage_extra_packages`.

## Docker sandbox

When developing inside an isolated **Docker Sandbox** (an AI agent's disposable VM), see
[docs/docker-sandbox.md](docs/docker-sandbox.md). In that environment you are free to install and
run whatever tooling you need to develop and test (it's throwaway and isolated — don't commit those
installs). It also documents the sandbox-local fix for `php artisan tinker` segfaulting
(PsySH `usePcntl` fork crash) and the intermittent heavy-command SIGSEGVs (retry). These are
sandbox-only notes — nothing there belongs in committed project config or CI.

## Laravel style

Prefer current, namespaced support APIs over legacy Laravel 5 helper aliases: use `Arr::get`
/ `Str::slug`, not `array_get` / `str_slug`. Current framework helpers such as `auth()`,
`config()`, `now()`, `filled()`, and `data_get()` are fine; use `$request->user()` when a
request is already available.

## Proxmox VE API documentation

Generated Proxmox VE API docs are in:

- `docs/pve-api/llms.txt` - compact overview
- `docs/pve-api/search-index.json` - endpoint search index
- `docs/pve-api/endpoints.json` - normalized full endpoint data
- `docs/pve-api/markdown/endpoints/` - one Markdown page per endpoint
- `docs/pve-api/llms-full.txt` - full concatenated docs, use only when needed

When answering Proxmox VE API questions:

1. Read `docs/pve-api/llms.txt` first.
2. Use `search-index.json` or `endpoints.json` to find relevant endpoints.
3. Open the specific endpoint Markdown file for details.
4. Do not guess endpoint names from memory.

## Proxmox data DTOs

Model Proxmox data to *our* domain, not Proxmox's wire format. Don't mirror
their property-list layout or their terse/unclear key names (`ssd`, `secret`,
`ro`, `di`) 1:1 — rename to clear domain properties (`isEmulatingSSD`,
`tokenSecret`, `isReadonly`) and lean on PHP features JSON lacks, especially
**backed enums** for closed value sets instead of raw strings/ints. The mapping
back to Proxmox's keys/format is the codec's job (`App\Extensions\Spatie\Data\
Proxmox` — `#[ProxmoxProperty]`, casts, `PropertyList`), so keep conversion
logic there and reusable, not re-implemented per DTO (e.g. byte-unit scaling).
5. Do not call the Proxmox API; these docs are reference-only.

## Live End-to-End Testing

The Proxmox credentials live in the project **`.env`** (`PROXMOX_FQDN`, `PROXMOX_TOKEN_ID`,
`PROXMOX_TOKEN_SECRET`, and usually `PROXMOX_NODE_NAME` / `PROXMOX_SSH_TARGET`). **They are read by
Laravel's Dotenv (`env()` / `config()`), NOT exported into the container shell** — so
`ddev exec sh -c 'echo $PROXMOX_FQDN'` prints nothing even when they are set. Do **not** conclude
from an empty `echo` that they are missing. To check, read the file directly (`grep -E '^PROXMOX_'
.env`) or ask Laravel (`ddev artisan tinker --execute="echo config('...')"`). In practice, assume
they are defined and just run the seeder — it warns and no-ops if they truly are not.

When these credentials are present, **seed a live node so you can test against real data** instead
of stubbing the network:

```bash
ddev artisan db:seed --class=DevNodeSeeder          # a real Proxmox node from the env vars
```

`DevNodeSeeder` is idempotent (skips itself when the creds are unset or the node already exists),
so it is safe to run on every fresh sandbox / after `migrate:fresh`. Optional knobs: `PROXMOX_PORT`,
`PROXMOX_VERIFY_TLS`, `PROXMOX_NODE_NAME` (see the seeder's docblock).

With a node seeded, provision servers to exercise the client/admin UI end-to-end (this clones real
VMs on the node, so it needs the live node above):

```bash
# SEED_SERVER_USER is an email or user id; SEED_SERVER_COUNT defaults to 10.
ddev exec sh -c 'SEED_SERVER_USER=you@example.com SEED_SERVER_COUNT=3 php artisan db:seed --class=ServerSeeder'
```

This is the preferred way to browser-verify frontend work (log in, drive the real screens with a
Playwright/CDP harness) — reach for isolated dev-routes with stubbed responses only when no live
node is available.

The user may also specify an optional corresponding `$PROXMOX_SSH_TARGET` variable for the
`$PROXMOX_FQDN` in the environment.
If set, you may `ssh $PROXMOX_SSH_TARGET` into the Proxmox node for enhanced testing
(e.g., for cases where using the Proxmox API isn't sufficient).

## Issue references

When a change has a GitHub issue, end both its changelog entry and its commit body with it:

- Changelog: `([#123](https://github.com/ConvoyPanel/panel/issues/123))`, or `([#123](…), in part)` when the change covers only some of the issue.
- Commit body: `Closes #123` on its own last line, or `Refs #123` when the change covers only some of the issue.
