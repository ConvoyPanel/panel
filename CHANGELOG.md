# Changelog

This file is a running track of new features and fixes to each version of the panel released starting with `v2.0.0`.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project
follows [Semantic Versioning](https://semver.org) guidelines.

## Unreleased

### Security

- Guzzle moves to 7.19.1, and seven Symfony components to 8.2.2, Symfony's 16 December security release. This closes
  the 35 advisories `composer audit` reported for v5.0.2. The Guzzle one only affects PHP run by RoadRunner or Octane,
  which Convoy doesn't use.

### Fixed

- `convoy backup` usually refused to back up the bundled database, saying the install uses an external one. `convoy
  upgrade` made the same mistake and upgraded without a backup. Both now recognize the bundled database every time, and
  stop with Docker Compose's own error when it can't read the install's configuration.

## v5.0.2

### Updating

An install that follows `5`, as the installer sets it up, gets this release from:

```bash
convoy upgrade
```

### Security

- The image runs PHP 8.6.1, the 17 December security release, on serversideup/php v5.2.9 instead of v5.2.5
  ([PHP's changelog](https://www.php.net/ChangeLog-8.php#8.6.1)). Among its fixes, OPcache no longer crashes PHP
  workers that read a script while another request caches it (CVE-2026-150690). The new base image also moves to
  FrankenPHP 1.14.2, a security release.

## v5.0.1

### Updating

Set up Windows templates as described under Changed before you upgrade. Otherwise Windows servers built after the
upgrade don't get the password they're given.

An install that follows `5`, as the installer sets it up, gets this release from:

```bash
convoy upgrade
```

An install pinned to 5.0.1-rc.1 or another exact release has to follow `5` again first:

```bash
sed -i 's/^CONVOY_VERSION=.*/CONVOY_VERSION=5/' /opt/convoy/.env
convoy upgrade
```

### Security

- The panel runs on Laravel 13 instead of Laravel 11, which stopped getting security fixes in March 2026. Together
  with the dependency updates that come with it, this closes all 93 advisories `composer audit` reported, 36 of them
  in Laravel itself.
- The image runs PHP 8.6.0 instead of 8.4.28, on serversideup/php v5.2.5 instead of v5.1.5. The new base image fixes
  an open redirect: a link like `https://panel.example.com/index.php/%5Cevil.example` sent visitors to another site
  ([GHSA-3634-2fr7-xpw4](https://github.com/serversideup/docker-php/security/advisories/GHSA-3634-2fr7-xpw4)). It
  also moves to FrankenPHP 1.14.1, a security release.

### Changed

- Server passwords are set through cloud-init alone, on Linux and Windows. A password changed in a server's settings
  applies the next time the server is started or restarted from Convoy, instead of straight away through the QEMU
  guest agent.
- Windows templates need their OS type set to a Windows version in Proxmox, and cloudbase-init configured with
  `inject_user_password=true` and `first_logon_behaviour=no`. The password goes to the account named by `username` in
  cloudbase-init's config, so set it to `Administrator` to keep the account Convoy used before. Nodes need
  qemu-server 8.2.4 or later (Proxmox VE 8.2 and up). Coport's Windows Server templates are already set up this way.
- A Windows server's password can't start with some symbols, such as `!`, `@`, `%`, `&` and `*`, and can't have a colon
  before a space or at the end. Proxmox passes it to cloudbase-init as written, and these passwords stop cloudbase-init
  from setting the server's hostname. Other operating systems take the same passwords as before.

### Fixed

- A server with a bandwidth limit of 0 now shows a limit of 0 Bytes under Settings → Hardware, and its overview shows
  the bandwidth as used up. Previously both said Unlimited, while the panel throttled the server to 1 MB/s
  ([#267](https://github.com/ConvoyPanel/panel/issues/267)).
- Backup, snapshot and bandwidth limits in the admin area take whole numbers only, and a field holding only spaces
  counts as blank, which means no limit. Previously a space saved a limit of 0, and a bandwidth limit under 1 MiB was
  saved as 0 ([#267](https://github.com/ConvoyPanel/panel/issues/267), in part).
- A Windows server built or reinstalled with a password gets that password.
- A Windows server built or reinstalled with Start Server After Installing turned off stays off.

## v5.0.1-rc.1

The first release candidate for 5.0.1. Test it before 5.0.1 ships, and keep production panels on 5.0.0 until then.
The installer only picks up full releases by default, so name this one:

```bash
curl -fsSL https://install.convoypanel.com/5 | sudo bash -s -- --version 5.0.1-rc.1
```

### Updating from 5.0.0

Point the install at this release and upgrade:

```bash
sed -i 's/^CONVOY_VERSION=.*/CONVOY_VERSION=5.0.1-rc.1/' /opt/convoy/.env
convoy upgrade
```

Once 5.0.1 is released, set `CONVOY_VERSION` back to `5` and run `convoy upgrade` to follow 5.x releases again.

### Changed

- Server passwords are set through cloud-init alone, on Linux and Windows. A password changed in a server's settings
  applies the next time the server is started or restarted from Convoy, instead of straight away through the QEMU
  guest agent.
- Windows templates need their OS type set to a Windows version in Proxmox, and cloudbase-init configured with
  `inject_user_password=true` and `first_logon_behaviour=no`. The password goes to the account named by `username` in
  cloudbase-init's config, so set it to `Administrator` to keep the account Convoy used before. Nodes need
  qemu-server 8.2.4 or later (Proxmox VE 8.2 and up). Coport's Windows Server templates are already set up this way.
- A Windows server's password can't start with some symbols, such as `!`, `@`, `%`, `&` and `*`, and can't have a colon
  before a space or at the end. Proxmox passes it to cloudbase-init as written, and these passwords stop cloudbase-init
  from setting the server's hostname. Other operating systems take the same passwords as before.

### Fixed

- A server with a bandwidth limit of 0 now shows a limit of 0 Bytes under Settings → Hardware, and its overview shows
  the bandwidth as used up. Previously both said Unlimited, while the panel throttled the server to 1 MB/s
  ([#267](https://github.com/ConvoyPanel/panel/issues/267)).
- Backup, snapshot and bandwidth limits in the admin area take whole numbers only, and a field holding only spaces
  counts as blank, which means no limit. Previously a space saved a limit of 0, and a bandwidth limit under 1 MiB was
  saved as 0 ([#267](https://github.com/ConvoyPanel/panel/issues/267), in part).
- A Windows server built or reinstalled with a password gets that password.
- A Windows server built or reinstalled with Start Server After Installing turned off stays off.

## v5.0.0

Convoy 5 is released, with the same code as 5.0.0-beta.1. It is ready for production panels. The installer picks up
this release by default:

```bash
curl -fsSL https://install.convoypanel.com/5 | sudo bash
```

To upgrade a v4 install (v4.6.2 or later), rehearse the import on a copy of its data first, then run it for real:

```bash
curl -fsSL https://install.convoypanel.com/5 | sudo bash -s -- --import /var/www/convoy --dry-run
convoy import-v4 /var/www/convoy
```

[Upgrading from v4](https://convoypanel.com/docs/panel/v5/upgrading-from-v4) walks through it. What Convoy 5 changes
from v4 is listed under v5.0.0-alpha.1 and the alphas after it.

### Updating from a beta or alpha

A pre-release install stays pinned to the release it names. Point it at `5` so it follows 5.x releases from now on,
and upgrade:

```bash
sed -i 's/^CONVOY_VERSION=.*/CONVOY_VERSION=5/' /opt/convoy/.env
convoy upgrade
```

On 5.0.0-alpha.1, replace the `convoy` command first, as
[Updating the Panel](https://convoypanel.com/docs/panel/v5/updating-the-panel) shows.

## v5.0.0-beta.1

The first beta of Convoy 5, with the same code as 5.0.0-alpha.7. Use it for test installs and to rehearse the upgrade
from v4, and keep production panels on v4 until 5.0 is released. The installer only picks up full releases by default,
so name this one:

```bash
curl -fsSL https://install.convoypanel.com/5 | sudo bash -s -- --version 5.0.0-beta.1
```

### Updating from an alpha

Point the install at this release and upgrade:

```bash
sed -i 's/^CONVOY_VERSION=.*/CONVOY_VERSION=5.0.0-beta.1/' /opt/convoy/.env
convoy upgrade
```

On 5.0.0-alpha.1, replace the `convoy` command first, as
[Updating the Panel](https://convoypanel.com/docs/panel/v5/updating-the-panel) shows.

## v5.0.0-alpha.7

Still an alpha: use it for test installs and to rehearse the upgrade from v4, and keep production panels on v4 until
5.0 is released. The installer only picks up full releases by default, so name this one:

```bash
curl -fsSL https://install.convoypanel.com/5 | sudo bash -s -- --version 5.0.0-alpha.7
```

### Updating from 5.0.0-alpha.6

Point the install at this release and upgrade:

```bash
sed -i 's/^CONVOY_VERSION=.*/CONVOY_VERSION=5.0.0-alpha.7/' /opt/convoy/.env
convoy upgrade
```

### Fixed

- A Coterm without TLS on the panel's hostname opens consoles again. Earlier 5.0 alphas sent a
  `Strict-Transport-Security` header, which v4 never did, so browsers used HTTPS on every port of the panel's hostname
  and its subdomains for a year. The panel now sends `max-age=0`, so a browser drops that rule the next time it loads
  the panel.

## v5.0.0-alpha.6

Still an alpha: use it for test installs and to rehearse the upgrade from v4, and keep production panels on v4 until
5.0 is released. The installer only picks up full releases by default, so name this one:

```bash
curl -fsSL https://install.convoypanel.com/5 | sudo bash -s -- --version 5.0.0-alpha.6
```

### Updating from 5.0.0-alpha.5

Point the install at this release and upgrade:

```bash
sed -i 's/^CONVOY_VERSION=.*/CONVOY_VERSION=5.0.0-alpha.6/' /opt/convoy/.env
convoy upgrade
```

### Security

- The image runs PHP 8.4.28, the 19 November security release. It fixes 14 security bugs, three of which can let
  someone run their own code on the panel's server ([PHP's changelog](https://www.php.net/ChangeLog-8.php#8.4.28)).
  Earlier 5.0 alphas ran PHP 8.4.23, which also lacks the PHP2Shell fix in 8.4.27 (CVE-2026-109618, CVE-2026-109619).
- `convoy support` removes the `X-XSRF-TOKEN` header from the web container's log. Bundles from earlier 5.0 alphas
  have it on every request a signed-in browser made. It holds that browser session's CSRF token, which can't sign
  anyone in, and signing out replaces it. Other headers that carry a credential, such as `X-CSRF-TOKEN` and
  `Authorization`, are removed too.

### Changed

- The image is built on serversideup/php v5.1.5 instead of v4.5.1, since v4 has no PHP 8.4.28 build. That also
  updates FrankenPHP to 1.13.5 and Caddy to 2.11.9, both with security fixes.
- Requests with large headers, usually from big cookies, are now refused. The limit is about 16 KiB over HTTP/2 and
  20 KiB over HTTP/1.1. The browser gets a `431` error, or over HTTP/2 the connection may close with no response.

### Fixed

- CD drives in the boot order now show the mounted ISO's file name when the ISO isn't in Convoy's library. Previously,
  Convoy would show a blank CD drive in the boot order if its mounted ISO wasn't in Convoy's library.
- A new install starts on the first try. The web, worker and scheduler containers used to fill the new `storage`
  volume at once, so one of them sometimes didn't start (`failed to mkdir .../convoy_storage/_data/...: file exists`)
  and the installer stopped at "Starting Convoy". The worker and scheduler now start after the web container.

## v5.0.0-alpha.5

Still an alpha: use it for test installs and to rehearse the upgrade from v4, and keep production panels on v4 until
5.0 is released. The installer only picks up full releases by default, so name this one:

```bash
curl -fsSL https://install.convoypanel.com/5 | sudo bash -s -- --version 5.0.0-alpha.5
```

Brings over the fixes v4 has had since v4.7.0-rc.4 ([#211](https://github.com/ConvoyPanel/panel/issues/211)).

### Updating from 5.0.0-alpha.4

Point the install at this release and upgrade:

```bash
sed -i 's/^CONVOY_VERSION=.*/CONVOY_VERSION=5.0.0-alpha.5/' /opt/convoy/.env
convoy upgrade
```

### Changed

- An error from a node now says what went wrong instead of "Server Error". A node the panel can't reach at all says so
  ("Couldn't connect to the node..."), without its address, and an error Proxmox answered with is shown as Proxmox
  worded it ("Proxmox returned 500: ..."). Both respond with `502`.
- Validation messages read as sentences: "This field is required." instead of "String must contain at least 1
  character(s)".
- Saving a server's settings or hardware in the admin area says "Saved".
- A server being deleted shows a "Deleting" screen to its owner instead of "Unusable".
- Admin → Settings → Upgrade to Convoy 6 is now **Upgrade Checklist**. It opens with a warning that the upgrade
  permanently drops or changes the data listed, and points to `convoy backup` first. Each item is rewritten in plain
  words, and address pools with per-address MACs show the address blocks each one becomes. The Snapshots, Activity Logs
  and Servers Restoring a Snapshot items are gone. The page now gives `convoy artisan convoy:upgrade-check` instead of
  `php artisan convoy:upgrade-check`, which only works inside the container. With `--json`, those blocks are listed
  under `splits`, which replaces `details`.

### Fixed

- `convoy import-v4` no longer breaks its closing messages partway through a line when the install path is long. Each
  sentence is printed whole and the terminal wraps it.
- Fixed adopting an existing virtual machine (Create Server with "Should Create VM" off). The form demanded an OS
  password it doesn't need, and the request then failed with a 500 after creating the server, which was left behind as
  Ready and never synced. Creating a server is now one transaction whose jobs are queued once it commits, so a failure
  leaves nothing behind. A new VM is no longer accepted without a template.
- Fixed the "Installing", "Restoring Backup" and "Restoring Snapshot" screens and a server's Overview polling forever
  after the server was deleted or the browser signed out. They now show "Server not found" or go to the sign-in page,
  and the Overview switches to the screen for a server's new status, such as suspended.
- Fixed the admin "Deleting" screen never moving on. It now goes to "Failed to Delete" if the delete fails, and back to
  the server list once the server is gone.
- Fixed the backup list keeping a new backup's spinner and "0 Bytes" until the page was reloaded.
- Fixed the Create Server user picker not finding a user by email, and the user search matching an email only in full.
  `%` and `_` in any admin search now match themselves instead of acting as wildcards.
- Fixed a new user not appearing in the admin user list until the page was reloaded.
- Fixed Escape in an open multi-select, such as Create Pool's Nodes, closing the whole dialog and losing the form. It
  closes the list; a second Escape closes the dialog.
- Fixed IPAM pages requesting `/api/admin/address-pools/-1/attached-nodes` and getting a 404 on every load, and the
  pool page's breadcrumb linking to `/admin/ipam/undefined`.
- Fixed uptime reading "1 minutes".
- Fixed a signed-out request to the API without `Accept: application/json` failing with a 500. It gets a `401` in JSON.
- Fixed the `failed_jobs` table growing forever. Failed jobs older than a week are now pruned once a day.
- Fixed the row menus, the search bar's "+" button, the dark mode switch and the boot order's add, remove and drag
  buttons having no name a screen reader could announce.
- Fixed a release's notes picking up every release candidate's notes for the same version.
- A backup created through the API with `"is_locked": true` is locked. The request checked `is_locked` but read
  `locked`, so the backup came out unlocked. The request now takes only `is_locked`, the column's name; `locked` is
  ignored.
- Creating a server through the API with `"should_create_server": false` accepts `"account_password": null`, as it
  already accepted `"template_uuid": null`. It used to fail validation, and only leaving the field out worked.
- Creating addresses through the API without `server_id` or `mac_address` works. Both are optional, but leaving
  either out failed with a 500.
- A range of addresses assigned to a server updates the server's network settings, as a single address already did.
- Addresses, gateways and MAC addresses are stored in lowercase again, when created and when edited. Since
  v4.0.0-beta they were stored as typed, so an IPv6 address differing only in case from an existing one was accepted
  as a duplicate. Addresses already stored with capitals aren't changed.
- Deleting an ISO ejects it from every server it's mounted on first. It used to stay in their CD drives, and Proxmox
  then refused to start them ("volume ... does not exist").
- A server whose CD drive holds an ISO that was already deleted lists it under Mountable ISOs as "Deleted", with an
  Unmount button. It used to be hidden there, so the server couldn't start and nothing in Convoy could eject it.

### Security

- The bundle size report, `stats.html`, is no longer built into `public/`, where the release archive shipped it. It
  listed the frontend's dependencies and their versions. The Docker image never included it.

## v5.0.0-alpha.4

Still an alpha: use it for test installs and to rehearse the upgrade from v4, and keep production panels on v4 until
5.0 is released. The installer only picks up full releases by default, so name this one:

```bash
curl -fsSL https://install.convoypanel.com/5 | sudo bash -s -- --version 5.0.0-alpha.4
```

Use this release to rehearse the move from v4. It downloads everything the import needs before v4 goes into
maintenance mode, and its output says what each step is doing. The fixes v4 has had since v4.7.0-rc.4 still aren't in
5.x ([#211](https://github.com/ConvoyPanel/panel/issues/211)).

### Updating from 5.0.0-alpha.3

Point the install at this release and upgrade:

```bash
sed -i 's/^CONVOY_VERSION=.*/CONVOY_VERSION=5.0.0-alpha.4/' /opt/convoy/.env
convoy upgrade
```

### Changed

- `convoy import-v4` now shows one short line for each thing it does, and before a real import it lists what will
  happen to v4. The output from Compose, pgloader and the migrations is saved to the log instead of the terminal, and
  if one of them fails, the import shows the end of its output. The installer also downloads Convoy without Compose's
  progress bars.
- Text across the panel, the installer and `convoy` follows the new writing guide in `docs/writing.md`:
  - Descriptions that repeated a title are gone, including those on the admin Overview page and its cards.
  - Delete and confirmation dialogs say what will happen instead of asking "Are you sure?".
  - Empty states read "No backups", "No servers" and so on.
  - Errors end with what to do next.
  - Create buttons and their dialogs share one name, such as "Create User".
  - The admin area is called "Admin" everywhere.
  - `convoy --help`, `convoy support --help`, `convoy import-v4 --help` and the installer's `--help` end with examples.
- Form errors read "Required" and "Must be at most 40 characters" instead of "String must contain at least 1
  character(s)". The password rule names the symbols it accepts.

### Fixed

- The server picker in the address form showed a translation key instead of "No servers" when nothing matched.
- `convoy import-v4` now downloads everything it needs, including pgloader and MySQL, before putting v4 into
  maintenance mode. They used to be downloaded after v4 was stopped, so a slow download added to the downtime and a
  failed one ended the import with v4 offline.

## v5.0.0-alpha.3

Still an alpha: use it for test installs and to rehearse the upgrade from v4, and keep production panels on v4 until
5.0 is released. The installer only picks up full releases by default, so name this one:

```bash
curl -fsSL https://install.convoypanel.com/5 | sudo bash -s -- --version 5.0.0-alpha.3
```

It's the first release that can import a panel running v4.7.0. The fixes v4 has had since v4.7.0-rc.4 aren't in 5.x
yet ([#211](https://github.com/ConvoyPanel/panel/issues/211)), so an imported panel goes without them for now. For
example, adopting an existing VM still asks for a System OS Password.

### Updating from 5.0.0-alpha.2

Point the install at this release and upgrade:

```bash
sed -i 's/^CONVOY_VERSION=.*/CONVOY_VERSION=5.0.0-alpha.3/' /opt/convoy/.env
convoy upgrade
```

### Changed

- Deleting a node, a location, a template, a template group, a user or an ISO asks for confirmation first, as do Kill
  on a server's overview and Suspend in its admin settings. Each used to act on the first click, and Kill and Suspend
  both cut the server's power without a clean shutdown.

### Fixed

- A failed ISO or location delete now shows the error. It used to be dropped, so nothing seemed to happen and the row
  stayed put.
- `convoy import-v4` imports panels running v4.7.0. Convoy 5's migrations stopped on "column last_active_at of
  relation users already exists", and past that, every ISO would have shown 1,048,576 times its size: v4.7.0 stores
  ISO sizes in bytes, and 5.x read them as mebibytes.
- Importing a v4.7.0 panel keeps its telemetry switch and installation id. Telemetry an admin turned off on v4.7.0
  came back on.
- ISO sizes are stored in bytes, as on v4.7.0, so a 2.95 MiB ISO no longer reads "2 MiB" in the library. When a
  download finishes, the size recorded is the size of the file the node saved.
- `convoy import-v4` checks, before it touches v4, that every number in v4's unsigned columns fits Postgres, and names
  the ones that don't. Postgres holds half as much in the same column type, so one too large stopped the import
  partway, with v4 already stopped.
- A server's memory, disk or bandwidth, or a node's memory or disk, above 2,147,483,647 MiB (just under 2 PiB) is
  rejected with a validation error instead of failing with a server error.
- Sizes of 1 PiB and more read "PiB" or "EiB" instead of "undefined".

## v5.0.0-alpha.2

Still an alpha: use it for test installs and to rehearse the upgrade from v4, and keep production panels on v4 until
5.0 is released. The installer only picks up full releases by default, so name this one:

```bash
curl -fsSL https://install.convoypanel.com/5 | sudo bash -s -- --version 5.0.0-alpha.2
```

### Updating from 5.0.0-alpha.1

5.0.0-alpha.1's `convoy` command can't replace itself, and it restarts everything at once. Install this release's
once, then point the install at 5.0.0-alpha.2 and upgrade:

```bash
curl -fsSL https://github.com/ConvoyPanel/panel/releases/download/v5.0.0-alpha.2/convoy -o /usr/local/bin/convoy
chmod 755 /usr/local/bin/convoy
sed -i 's/^CONVOY_VERSION=.*/CONVOY_VERSION=5.0.0-alpha.2/' /opt/convoy/.env
convoy upgrade
```

From then on, `convoy upgrade` keeps the command up to date itself.

### Changed

- `convoy upgrade` needs nothing checked first. It stops the scheduler, lets the queue worker finish the jobs it is
  running (for up to ten minutes; `CONVOY_UPGRADE_DRAIN_TIMEOUT` sets a different limit in seconds), backs up the
  database, then starts the web container alone and waits for it to be healthy, so migrations have run before the
  worker and scheduler start on the new code. If a step fails before the new release starts, the worker and scheduler
  start again. If the new release doesn't become healthy, they stay stopped until it's fixed and `convoy up` is run.
- `convoy upgrade` replaces `convoy` with the copy in the image it upgrades to and carries on with that one, so the
  command always matches the panel it manages.
- `convoy upgrade` replaces `/opt/convoy/compose.yml` with the new release's, unless it has been edited. An edited one
  is left alone, and the new release's is saved beside it as `compose.yml.new` to compare.
- Builds of the 5.x branch are published as the image tag `5-canary`, not `5.x`, which read like "any 5.x release",
  and report their version as `canary`. `install.sh --version 5-canary` installs one, and `--version 5.x` is turned
  away with a pointer to `5`.

### Fixed

- Every `convoy` command refused to run on an install that uses its own database, because it looked for the bundled
  `postgres` service, which such an install removes.
- `convoy backup` reported success when the database dump failed partway, and left the truncated file in
  `/opt/convoy/backups`. It now deletes the file and fails, and `convoy upgrade` stops before replacing anything.
- The 5.0.0-alpha.1 image reported its version as `v5.0.0-alpha.1`, while its tarball and `convoy` command said
  `5.0.0-alpha.1`.

## v5.0.0-alpha.1

Convoy 5 is the 4.x panel on a new footing: Postgres instead of MySQL, and a container image run by Docker Compose
instead of a build from source in `/var/www/convoy`. The panel itself works as v4.7 does, with the same pages, the same
API and the same data, so the risky part of moving to Convoy 6 (a new database engine and a new layout on disk) happens
while the application is still the one you know. Convoy 6, the rewritten panel, will upgrade from Convoy 5.

This is an alpha. Use it for test installs and to rehearse the upgrade from v4 on a copy of your data
(`--import --dry-run`); keep production panels on v4 until 5.0 is released. The installer only picks up full releases
by default, so name this one:

```bash
curl -fsSL https://install.convoypanel.com/5 | sudo bash -s -- --version 5.0.0-alpha.1
```

Everything in v4.7.0-rc.4, plus:

### Upgrading from v4

- A v4 install (v4.6.2 or later) moves onto Convoy 5 with one command, `convoy import-v4`. It keeps v4's `APP_KEY`
  (which decrypts node credentials and two-factor secrets), URL and mail settings; dumps the MySQL database to
  `/opt/convoy/backups`; converts it to Postgres with pgloader; compares every table's row count; starts Convoy 5; and
  checks the result with `php artisan import:verify`, which decrypts every encrypted column, loads every record and
  makes requests with an existing API token. `--dry-run` does all of that on a throwaway copy while v4 keeps serving,
  so you can rehearse on your own data first. v4's directory and its MySQL data are only ever read, and the import
  prints the commands that bring v4 back. It needs an `x86_64` host: pgloader crashes under arm64 emulation.
  `docs/deployment.md` walks through it.

### Added

- A container image, `ghcr.io/convoypanel/panel`, and a `compose.yml` that runs it as the panel, its queue worker and
  its scheduler, beside Postgres 17 and Redis 8. An installer sets up `/opt/convoy`, starts the stack and creates the
  first administrator. The image tag `5` follows the newest 5.x release, so updating never moves a panel to Convoy 6
  on its own.
- The `convoy` command for day-to-day work: `convoy upgrade` (back up, pull, restart, wait for the panel to answer),
  `convoy backup`, `convoy logs`, `convoy artisan`, `convoy horizon` and more. It wraps `docker compose`, so it can be
  ignored by anyone who knows Docker.
- `convoy support` collects the container logs, a few diagnostics and details about the host, removes secrets from
  them, and uploads them to the Convoy team. Before uploading it shows what it collected and asks who may open it:
  only the Convoy team (the default), anyone with the link and a password, or anyone with the link. It prints a link
  to share and keeps a token for changing who can open the upload or deleting it later. If an upgrade from v4 fails,
  the upload includes the import's log. It replaces the old log collector, which posted unredacted logs to a public
  paste site. `docs/support-bundle.md` lists everything it collects and removes.
- Announcements from the Convoy team. Once an hour the panel fetches one signed file from convoypanel.com, sending
  nothing about itself, and shows admins the security notices and news that apply to its Convoy and PHP versions. A
  file whose signature doesn't verify against the key the panel ships with is refused, and so is any announcement that
  links outside convoypanel.com and github.com/ConvoyPanel. A critical announcement is a banner on every page an admin
  opens until the panel is no longer affected; the others are on the admin overview until each admin dismisses them. A
  new critical or high announcement is emailed once to every admin, if the panel has mail set up. Setting
  `CONVOY_ANNOUNCEMENTS_URL` to nothing turns the check off.
- Admin → Settings, with three pages. **Updates** shows the panel's Convoy and PHP versions, the latest release on
  GitHub, and every current announcement with the reason it does or doesn't apply. **Telemetry** has the switch
  described below. **Upgrade to Convoy 6** goes through what upgrading to Convoy 6 will drop or change in this panel's
  data (templates, ISOs, activity logs, Coterm and more), so nothing about the upgrade comes as a surprise.
  `php artisan convoy:upgrade-check` prints the same.
- `php artisan activity:export` (`convoy export-activity`) writes the activity log as CSV, to keep a copy before
  upgrading to Convoy 6, which starts a new audit log.
- `APP_MAINTENANCE_DRIVER` and `APP_MAINTENANCE_STORE` choose where maintenance mode is kept. The container install
  keeps it in Redis, so `artisan down` takes the panel, worker and scheduler down together instead of only the
  container it ran in.

### Changed

- Postgres 17 is the panel's database, in place of MySQL. Everything that MySQL did implicitly and Postgres doesn't is
  now done explicitly, so the panel behaves as it did:
    - Signing in and the admin search match email addresses ignoring case, and an email address or
      location short code that differs from an existing one only in case is refused as taken.
    - The API keeps sending `0` and `1` for a backup's `is_successful` and `is_locked` and a template's or template
      group's `hidden`. Postgres has real booleans, which would have turned them into `true` and `false` and broken
      integrations comparing with `=== 1`.
    - A server's addresses come back in the order they were added, so the first IPv4 and IPv6 address stay the ones
      cloud-init configures and the MAC address comes from. Paginated lists are sorted by id, so pages can't overlap,
      and sorting backups by completion time still lists unfinished ones first.
- The container image runs PHP 8.4. The release archive is still published for anyone building their own setup, but
  the image is the supported install.
- `php artisan c:user:make` is now `users:create`. The old name still works.
- Replaced Plausible with anonymous telemetry. Every page used to load Plausible's analytics script from
  beacon.performave.com in the visitor's browser; it's gone. Instead, once a day the panel sends the Convoy console a
  short report of numbers: how many accounts and admins there are and how many were active in the last day, week and 30
  days; the panel, PHP and database versions; each node's Proxmox version, CPU count, memory and number of servers; how
  many locations, backups, ISOs, templates, address pools, SSH keys and API tokens there are; whether Coterm and mail
  are set up; and how many times each page was opened. It's filed under a random installation id and holds nothing that
  names a person or the panel -- no license key, URL, hostname, name or email. The console looks up a country from the
  address the report comes from and doesn't keep the address. `docs/telemetry.md` lists every field. Telemetry is on
  after the upgrade, and each admin sees a notice saying so. Admin → Settings → Telemetry shows the exact report, and
  turning it off there (or with `php artisan c:telemetry:disable`) also has the console erase every report it holds for
  the panel. `CONVOY_TELEMETRY_ENABLED=false`, or setting `CONVOY_TELEMETRY_URL` to nothing, stops the reports without
  contacting the console.

### Fixed

- Fixed `/up` answering 200 however broken the panel was: the catch-all route for the web app answered it. It now
  checks Postgres and Redis and answers 503 naming whichever is down, so the container healthcheck means something.
- Fixed `TRUSTED_PROXIES` being ignored. Behind a load balancer, every client looked like the balancer, in the
  activity log and to the rate limiter.
- Fixed `c:user:make --admin=false` creating an administrator. The option was cast with `(bool)`, and `(bool) "false"`
  is true.
- Fixed searching a node's addresses or an address pool's nodes also returning matches from other nodes and pools.

### Removed

- `docker-compose.yml` and `dockerfiles/`, v4's build-from-source setup. `convoy import-v4` moves an install off it.
- MySQL. Convoy 5 runs on Postgres only.

## v4.7.0-rc.4

Everything in v4.6.2, the security release cut from v4.6.1:

### Security

- PHP no longer announces its exact version in an `X-Powered-By` header on every response, and Caddy no longer sends
  its `Server` header. Anyone could read which PHP a panel ran and pick out the ones still carrying a known
  vulnerability.
- Caddy, the one container that faces the internet, is upgraded from 2.6.4 to 2.11.7. The `caddy:2.6-alpine` tag the
  image was built from stopped moving in February 2023, so panels have been terminating TLS with a web server that
  missed every security fix since, including the HTTP/2 Rapid Reset one.
- The Caddy container now mounts only `public/`, read-only, instead of the whole panel directory. It never needed
  `.env`, which holds the application key and database password, and a bug in the web server should not be able to
  reach them.
- Horizon and the scheduler now run as `www-data`, the user PHP-FPM already serves the panel as, instead of root. A
  queue job is a PHP object handed over through Redis, so anyone who reaches Redis can have Horizon run code, and
  until now that code ran as root with the whole panel directory mounted read-write: it could rewrite the panel and
  `.env`. The php and workers containers now put `storage/` and `bootstrap/cache` under `www-data` each time they
  start, so an existing install needs nothing done by hand, and the install guide's `chmod -R o+w storage/*
  bootstrap/cache` is no longer needed.

### Changed

- MySQL 8.4, the long-term support release, replaces 8.0, which stopped getting security fixes in April 2026. MySQL
  upgrades an 8.0 data directory in place the first time 8.4 starts, and there is no way back, so back up before
  updating, as the update guide already says.
- Redis 8 replaces 7.0, which is end of life. It reads 7.0's data files as they are.
- The php, workers and workspace images are built on an exact PHP version, 8.2.35, which fixes the PHP2Shell remote
  code execution bugs (CVE-2026-109618, CVE-2026-109619). They used to be built on whichever PHP 8.2 Docker had already
  downloaded, so a panel installed in September stayed on 8.2.34 through every update until its base image was pulled
  by hand. A PHP security release now becomes a Convoy patch release that pins the fixed version.
- The redis extension is installed with PIE, from Packagist and GitHub, instead of from PECL. PECL was unreachable for
  most of 21 October, which left panels unable to rebuild their images on the day the PHP fix came out, and the PHP
  project has deprecated it.
- The workspace image is built on Debian bookworm. Debian 11 (bullseye) left support in August 2026 and its security
  packages have since been removed from the mirror, so the old image no longer builds at all: `docker compose up -d
  --build` fails with "404 Not Found" for `sudo` and `unzip` on every fresh install and update. The PHP project also no
  longer publishes 8.2 images for bullseye.

### Fixed

- Fixed rebuilding the workspace image failing, seemingly at random, with "404 Not Found" for packages such as `sudo`
  and `unzip` from the Debian mirror. The Dockerfile ran `apt-get update` and `apt-get install` as two steps, so a
  rebuild could reuse a package index cached months earlier and ask the mirror for versions it had since replaced. They
  now run as one step. (Since bullseye's packages were removed from the mirror, the same error happens on every build;
  moving to bookworm is what fixes that.)
- Fixed `docker compose up -d --build` reinstalling every PHP extension whenever the extension installer published a
  new release, which was most weeks. The installer was fetched as `latest`, which Docker re-downloads on every build,
  and a new copy threw away every cached layer after it. That is how a rebuild could fail on a day nothing in Convoy
  had changed, such as when PECL was down. The installer and PIE are now pinned to exact versions, so a rebuild does
  the same thing every time.

## v4.7.0-rc.3

### Added

- A server whose installation failed can now be retried. The "Install failed" screen was a dead end that only said to
  contact an administrator; it now offers the reinstall form, and the API accepts a reinstall for a server in that
  state. Every other blocked state, such as suspended, still refuses it.
- The "Installing", "Restoring Backup" and "Restoring Snapshot" screens now update by themselves. They check the
  server every few seconds and move on once the work is done, with a spinning icon to show they're live; before, they
  stayed put until the page was refreshed.

### Changed

- Deleting a server and keeping its virtual machine are now separate actions. **Delete** always removes everything --
  backups (including locked ones), the virtual machine on the node, and the server's entry in Convoy -- and when the
  virtual machine is already gone from the node, it simply removes the Convoy entry. **Disconnect**, a new button next
  to it, replaces the "Do not purge VM and related files" checkbox: it removes the server from Convoy and leaves the
  virtual machine and its backups on the node. The API is unchanged; `DELETE` with `no_purge` still disconnects.

### Fixed

- Fixed reinstalling a server while its node couldn't be reached being taken as "there's no VM": the reinstall then
  skipped removing the old VM and failed later on its taken VMID. It now fails straight away with the node's error, so
  it can just be retried.
- Fixed every error from Proxmox filling the log with three copies of the same stack trace -- about 256 lines per error,
  every few seconds while a page polled a server whose VM was gone. An error is now logged once, with one trace, and its
  message is Proxmox's own ("Proxmox returned 500: Configuration file ... does not exist").
- Fixed reinstalling a server whose VM no longer exists failing every time. Reinstall stopped and deleted the old VM
  first, and Proxmox answers both with "does not exist" when a previous install died before or during the clone. It
  now skips straight to building when there is no VM.
- Fixed a failed reinstall of an already-failed server staying on "Installing" forever instead of going back to
  "Install failed". The failure handler wrote through the copy of the server captured when the reinstall started, and
  when that copy already read "install_failed" the write was skipped as a no-op.
- Fixed deleting a server failing, over and over, when its virtual machine was already gone from the node or it had a
  locked backup. A failed delete can now also be retried, or the server disconnected, straight from the "Failed to
  Delete" screen, and a server stuck on "Deleting" can be disconnected.
- Fixed a delete treating any error from Proxmox as "the virtual machine is gone". Only Proxmox's own "does not exist"
  counts now, so a node that is briefly unreachable can no longer get a server removed from Convoy while its virtual
  machine keeps running.
- Fixed a server's jobs getting permanently stuck after one slow request to Proxmox. The locks that keep two jobs of the
  same kind from running on a server at once never expired, so a job the queue killed for running past its time limit
  left its lock behind for good: every later job of that kind for the server -- including the force-stop that reinstall
  and delete start with -- failed instantly until the lock was cleared from Redis by hand. Locks now expire shortly
  after their job's time limit, a job that finds one held waits and retries, and the power and password jobs' time
  limits no longer fall below a single Proxmox request.
- Fixed failing jobs retrying with no pause. A job whose request to Proxmox failed was retried at once, again and
  again, until it ran out of time -- thousands of requests a minute against a node that was already struggling. Jobs
  now wait a few seconds, then longer, between retries.
- Fixed opening a server that has been deleted showing "Something went wrong" with "No query results for model
  [Convoy\Models\Server]". It now shows "Server not found" with a way back to the server list, and the API names a
  missing record in plain words ("This server could not be found. It may have been deleted."). Deleted nodes and users
  in the admin area, which used to break the page outright, now get the same screen.


## v4.7.0-rc.2

### Fixed

- Fixed the Create Server modal offering no templates once a node was picked. The node select holds its id as a string,
  and since v4.7.0-rc.1 the template group lookup skips anything that is not a positive integer -- which was meant to
  stop requests going out before a node is chosen, but also stopped them after. The id is now converted before the
  lookup.

## v4.7.0-rc.1

### Changed

- The admin overview's Attention card now names what needs attention instead of reporting a bare count, and every row
  links to the record itself -- a failed server to its admin page, a failed backup to its server's backups tab. Groups
  holding several records open a sheet listing them, capped at the 25 most recent with a note saying how many more
  there are. Previously the card showed only a failed-server count while its caption mixed in failed backups and
  servers mid-delete, so it could read "0" with backups broken, and its link went to the unfiltered server list either
  way. Suspended and mid-delete servers are deliberately left off it: neither is a failure, and both are already
  counted under Server State.

### Fixed

- Fixed a disk resize during server build failing without anything noticing, leaving the guest at its template's disk
  size rather than the one the plan asks for. Proxmox answers a resize by forking a worker and returning its task ID,
  which Convoy discarded, so the build reported success whatever became of the resize. It now waits for the task, and
  retries one that failed with a timeout -- Proxmox runs `qemu-img` under a fixed 10 second limit, which a resize
  issued right after a full clone can exceed on slower storage.
- Fixed modals taller than the browser window clipping their own header and submit row with no way to scroll to them.
  The panel is now bounded by the viewport and its body scrolls within it, so Create Server and Create Node stay usable
  at shorter window heights.
- Fixed opening a modal leaving keyboard focus behind it, which sent the first few Tab presses through the page
  underneath instead of the dialog.
- Fixed the create-server form requesting addresses and template groups before a node is chosen, producing a handful of
  404s every time the modal opened.
- Fixed modals going out without an accessible name, so a screen reader announced only "dialog" instead of reading the
  heading already on screen.

## v4.6.2

### Security

- PHP no longer announces its exact version in an `X-Powered-By` header on every response, and Caddy no longer sends
  its `Server` header. Anyone could read which PHP a panel ran and pick out the ones still carrying a known
  vulnerability.
- Caddy, the one container that faces the internet, is upgraded from 2.6.4 to 2.11.7. The `caddy:2.6-alpine` tag the
  image was built from stopped moving in February 2023, so panels have been terminating TLS with a web server that
  missed every security fix since, including the HTTP/2 Rapid Reset one.
- The Caddy container now mounts only `public/`, read-only, instead of the whole panel directory. It never needed
  `.env`, which holds the application key and database password, and a bug in the web server should not be able to
  reach them.
- Horizon and the scheduler now run as `www-data`, the user PHP-FPM already serves the panel as, instead of root. A
  queue job is a PHP object handed over through Redis, so anyone who reaches Redis can have Horizon run code, and
  until now that code ran as root with the whole panel directory mounted read-write: it could rewrite the panel and
  `.env`. The php and workers containers now put `storage/` and `bootstrap/cache` under `www-data` each time they
  start, so an existing install needs nothing done by hand, and the install guide's `chmod -R o+w storage/*
  bootstrap/cache` is no longer needed.

### Changed

- MySQL 8.4, the long-term support release, replaces 8.0, which stopped getting security fixes in April 2026. MySQL
  upgrades an 8.0 data directory in place the first time 8.4 starts, and there is no way back, so back up before
  updating, as the update guide already says.
- Redis 8 replaces 7.0, which is end of life. It reads 7.0's data files as they are.

- The php, workers and workspace images are built on an exact PHP version, 8.2.35, which fixes the PHP2Shell remote
  code execution bugs (CVE-2026-109618, CVE-2026-109619). They used to be built on whichever PHP 8.2 Docker had already
  downloaded, so a panel installed in September stayed on 8.2.34 through every update until its base image was pulled
  by hand. A PHP security release now becomes a Convoy patch release that pins the fixed version.
- The redis extension is installed with PIE, from Packagist and GitHub, instead of from PECL. PECL was unreachable for
  most of 21 October, which left panels unable to rebuild their images on the day the PHP fix came out, and the PHP
  project has deprecated it.
- The workspace image is built on Debian bookworm. Debian 11 (bullseye) left support in August 2026 and its security
  packages have since been removed from the mirror, so the old image no longer builds at all: `docker compose up -d
  --build` fails with "404 Not Found" for `sudo` and `unzip` on every fresh install and update. The PHP project also no
  longer publishes 8.2 images for bullseye.

### Fixed

- Fixed rebuilding the workspace image failing, seemingly at random, with "404 Not Found" for packages such as `sudo`
  and `unzip` from the Debian mirror. The Dockerfile ran `apt-get update` and `apt-get install` as two steps, so a
  rebuild could reuse a package index cached months earlier and ask the mirror for versions it had since replaced. They
  now run as one step. (Since bullseye's packages were removed from the mirror, the same error happens on every build;
  moving to bookworm is what fixes that.)
- Fixed `docker compose up -d --build` reinstalling every PHP extension whenever the extension installer published a
  new release, which was most weeks. The installer was fetched as `latest`, which Docker re-downloads on every build,
  and a new copy threw away every cached layer after it. That is how a rebuild could fail on a day nothing in Convoy
  had changed, such as when PECL was down. The installer and PIE are now pinned to exact versions, so a rebuild does
  the same thing every time.

## v4.6.1

### Security

- Fixed the client API resolving `{iso}` on its own rather than through the server it is nested under, which let a mount
  request name an ISO belonging to a node the caller has no server on. No practical exposure followed from it: an ISO is
  addressed by UUID, and the only place Convoy shows a non-administrator an ISO's UUID is the media list for a server on
  that ISO's own node, where mounting it is already allowed. Hidden ISOs were refused either way. The fix restores the
  scoped route-model binding that the rest of the client API relies on to keep one server's URL from reaching another
  server's resources.

### Fixed

- Fixed servers with no bandwidth limit being incorrectly rate limited to 1 MB/s ([#157](https://github.com/ConvoyPanel/panel/issues/157)).

## v4.6.1-rc.1

### Changes

- Fixed servers with no bandwidth limit being incorrectly rate limited to 1 MB/s ([#157](https://github.com/ConvoyPanel/panel/issues/157)).

## v4.6.0

### Changes

- Published the database port to the loopback interface in `docker-compose.yml` so you can access your database locally without exposing it to the network.
- Convoy will now skip Proxmox configuration tasks when the desired state already matches what's on the node, reducing unnecessary API calls.
- Increased `UpdatePasswordJob` retry attempts to 15 with a 30 second backoff to better survive slow disk resize operations during VM creation.
- Improved bulk IP address range validation to show a descriptive error when the ending address is less than the starting address or the range exceeds 65,536 addresses.

## v4.6.0-beta

### Changes

- Published the database port to the loopback interface in `docker-compose.yml` so you can access your database locally without exposing it to the network.
- Convoy will now skip Proxmox configuration tasks when the desired state already matches what's on the node, reducing unnecessary API calls.
- Increased `UpdatePasswordJob` retry attempts to 15 with a 30 second backoff to better survive slow disk resize operations during VM creation.
- Improved bulk IP address range validation to show a descriptive error when the ending address is less than the starting address or the range exceeds 65,536 addresses.

## v4.5.1

### TIME SENSITIVE SECURITY UPDATE

Please update immediately to this version to ensure your Convoy installation is secure.

### Changes

- Updated vulnerable dependencies
- Additional details are embargoed until a later date

## v4.5.0

### TIME SENSITIVE SECURITY UPDATE

Please update immediately to this version to ensure your Convoy installation is secure.

### Changes

- Updated to Laravel 11 from 10

## v4.5.0-rc.1

### TIME SENSITIVE SECURITY UPDATE

Please update immediately to this version to ensure your Convoy installation is secure.

### Changes

- Updated to Laravel 11 from 10

## v4.4.1

### TIME SENSITIVE SECURITY UPDATE

Please update immediately to this version to ensure your Convoy installation is secure. Details are still pending.


## v4.4.0

### Changes

- For security purposes, I disabled publication of database, Redis, and workspace ports in the `docker-compose.yml` file.

## v4.3.1

### Changes

- Tokens will be revoked when an administrator privileges are removed #132

#### From v4.3.0-rc.1

- Added guest agent support for changing Windows user passwords #120
    - This feature is still experimental. Please provide feedback on
      our [Discord community](https://discord.convoypanel.com/) and report bugs on
      our [GitHub
      repository](https://github.com/ConvoyPanel/panel/issues).
- Servers will now automatically start after unsuspension #119
- Fixed parsing of user realm types #126
- Fixed broken redirect when unauthenticated while accessing certain admin routes #123
- Fixed fetching of nameservers when there are none present #125

## v4.3.0-rc.1

> [!IMPORTANT]
> The source between v4 and v10 will begin to diverge starting here. Once v10 is complete, v4's commit history will be
> abandoned. We will not be introducing any changes to the database structure in v4 to prevent any conflicts with v10's
> database structure.

### Changes

- Added guest agent support for changing Windows user passwords #120
- Servers will now automatically start after unsuspension #119
- Fixed parsing of user realm types #126
- Fixed broken redirect when unauthenticated while accessing certain admin routes #123
- Fixed fetching of nameservers when there are none present #125

## v4.2.4

### Changes

- Fixed a bug where initiating a backup with no compression fails. #87

## v4.2.3

### Changes

- Updated code for applying rate limits to NIC. Convoy will no longer override settings other than ratelimit, NIC
  model (e.g., e1000, vmxnet3, virtio, etc.), and firewall status.

#### From v4.2.2-rc.2

- Fix US keyboard characters validation #80
- Fixed a visual bug on the bandwidth usage card where the text wasn't centered.

#### From v4.2.2-rc.1

- Fix special character support in environment file.
- Added checks in server creation to use unique VMID. #78
- Add error messages instead of generic server error messages. #49
- Scope route model binding by default to prevent unauthorized access of related resources.
- Removed a lot of dead code.
- Added more tests (getting closer to full release! 😁😩).

#### From v4.2.1-rc.1

- Potential fix for disk resize timeout?

## v4.2.2-rc.2

### Changes

- Fix US keyboard characters validation #80
- Fixed a visual bug on the bandwidth usage card where the text wasn't centered.

## v4.2.2-rc.1

### Changes

- Fix special character support in environment file.
- Added checks in server creation to use unique VMID. #78
- Add error messages instead of generic server error messages. #49
- Scope route model binding by default to prevent unauthorized access of related resources.
- Removed a lot of dead code.
- Added more tests (getting closer to full release! 😁😩).

## v4.2.1-rc.1

### Changes

- Potential fix for disk resize timeout?

## v4.2.0-beta

### Changes

- Added server UUID copy to clipboard button in the admin area server table.
- Added ability to toggle TLS verification per node basis.

## v4.1.0-beta

### Changes

- Removed the `DB_ROOT_PASSWORD` variable from the environment file. It is now automatically generated, but we still
  aren't planning on using it.
- Added health checks to the Docker compose configuration to prevent the containers from exploding when its dependencies
  don't start up in time.

## v4.0.0-beta

If you use Convoy for a production or commercial environment/purpose, please subscribe to a
license [here](https://console.convoypanel.com). It supports my work, and you are also violating the license agreement
if you don't. Your deployment of Convoy may be disabled without warning if you don't adhere to the terms of the license
agreement.

### Changes

- **BREAKING**: Overhauled the IP address management system to add IP pools that can be shared among nodes. #51
- **BREAKING**: Fixed Coterm where it doesn't support multiple nodes #50
- Fixed inability to use special characters for Redis password.
- Fixed error when trying to parse a vm's disk that has no `size` attribute #48
- Fixed typo in the input labels on the node creation modal #42
- Fixed the mobile navigation menu where it won't automatically close when you click on a link #41
- Added ability to copy node and template IDs #40
- Fixed incorrect conversion from mebibytes to bytes of a server's bandwidth limit during manual server creation through
  the admin area UI #70
- Fixed missing SSO token creation endpoint
- Fixed bulk importing of IPv6 addresses #66
- Fixed inability to create servers with IP addresses.
- Fixed minor UI bug where addresses in IPAM won't optimistically update after making a change.
- Made the IPAM address table sort by descending.
- Removed API request throttling
- Increased Coterm session token lifetime from 30 seconds to a minute.
- Fixed cloning of VM's to the wrong storage location #64

## v4.0.0-rc.5

### Changes

- Fixed missing SSO token creation endpoint

## v4.0.0-rc.4

### Changes

- Fixed bulk importing of IPv6 addresses #66

## v4.0.0-rc.3

### Changes

- Fixed inability to create servers with IP addresses.
- Fixed minor UI bug where addresses in IPAM won't optimistically update after making a change.
- Made the IPAM address table sort by descending.

## v3.10.2-beta

### Changes

- Fixed cloning of VM's to the wrong storage location #64

## v4.0.0-rc.2

### Changes

- Removed API request throttling
- Increased Coterm session token lifetime from 30 seconds to a minute.
- Fixed cloning of VM's to the wrong storage location #64

## v4.0.0-rc.1

If you use Convoy for a production or commercial environment/purpose, please subscribe to a
license [here](https://console.convoypanel.com). It supports my work, and you are also violating the license agreement
if you don't. Your deployment of Convoy may be disabled without warning if you don't adhere to the terms of the license
agreement.

### Changes

- **BREAKING**: Overhauled the IP address management system to add IP pools that can be shared among nodes. #51
- **BREAKING**: Fixed Coterm where it doesn't support multiple nodes #50
- Fixed inability to use special characters for Redis password.
- Fixed error when trying to parse a vm's disk that has no `size` attribute #48
- Fixed typo in the input labels on the node creation modal #42
- Fixed the mobile navigation menu where it won't automatically close when you click on a link #41
- Added ability to copy node and template IDs #40

## v3.10.1-beta

### Fixes

- Fixed `workspace` image failing to build because PHP Composer hash changed from a recent update.

## v3.10.0-beta

### Additions

- Added ISO imports (thanks A LOTTTT Fro!!!)
- Added new logo courtesy of Yatin Manuel from [Halvex Inc.](https://halvex.net/)
    - This changelog was forgotten, so I will add it now

### Changes

- mind-numbing frontend refactorings

## v3.9.3-beta

### Fixes

- Fixed inability to successfully build the `workspace` container because the PHP Docker image recently upgraded from
  Debian 11 to 12 while Nodesource hasn't added stable support for Debian 12.

## v3.9.2-beta

### Fixes

- Fixed inability to save new password/ssh keys on Client > Server > Settings > Security > Authentication

## v3.9.1-beta

### Fixes

- Fixed coterm fields required when trying to update node information instead of updating Coterm information.

### Changes

- Reorganized frontend React Router routes

## v3.9.0-beta

The release candidate process for non-beta v3.9.0 was discontinued. Convoy will be keeping its beta status while more
improvements to the product are made.

If you are upgrading from v3.8.1-beta, keep note of these notices:

- v3.9.0-rc.9: :warning: This release may require you to regenerate your Proxmox API token credentials for each of your
  nodes with the implementation of encryption of node credentials in Convoy from this point on.
- v3.9.0-rc.3: :warning: This release makes changes to the data in your database. Rows that have a non-null `deleted_at`
  field in
  your `servers` and `users` table will be purged. If your routine relies on soft deletes, please make changes now to
  stop
  relying on them as they are removed in this update.

### Fixed

- Servers using IP addresses that they shouldn't have access to.

### Added

- Address pools (not in use yet)

### Changed

- IPAddress internal naming to Address
- SSO to use JWT instead of generating+saving tokens to the database

## v3.9.0-rc.9

:warning: This release may require you to regenerate your Proxmox API token credentials for each of your nodes with the
implementation of encryption of node credentials in Convoy from this point on.

### Added

- Coterm support (DEV PREVIEW)
- Encryption for PVE node credentials

### Fixed

- Potential security vulnerability allowing unauthorized users to access another user's server

## v3.9.0-rc.8

### Fixed

- Inability to reimport the same IP address across different nodes.

## v3.9.0-rc.7

### Fixed

- Password updating when marked optional in a server import

## v3.9.0-rc.6

### Fixed

- Email max length on the login screen

## v3.9.0-rc.5

### Fixed

- Password setting when rebuilding/creating a new server

## v3.9.0-rc.4

### Fixed

- Browser history hijacking on client server settings page

## v3.9.0-rc.3

:warning: This release makes changes to the data in your database. Rows that have a non-null `deleted_at` field in
your `servers` and `users` table will be purged. If your routine relies on soft deletes, please make changes now to stop
relying on them as they are removed in this update.

### Fixed

- Adding both a IPv4 and IPv6 address to a server

### Added

- Base code for adding translations/localizations to Convoy

### Removed

- Soft deletes from `servers` and `users` table

### Changes

- Some automatic refactors done by PHPStorm
- Renamed Media to Iso

## v3.9.0-rc.2

### Fixed

- Server reinstallations firing wrong job chain
- can sync server usages test
- ISO download progress monitor
- Backup creation progress monitor

## v3.9.0-rc.1

### Added

- Tests

### Changed

- Internal HTTP client from Guzzle to a wrapper of it from Laravel
- VM building, deletion, and server deletion logic
    - This should improve reliability of Convoy tremendously

## v3.8.1-beta

### Fixed

- Rate limit throttling

## v3.8.0-beta

### Changed

- Made system OS password optional if create server option isn't checked when creating a new server in the administrator
  area

## v3.7.5-beta

### Fixed

- English keyboard characters validation rule in create server modal in the administrator area.

### Changed

- Some minor refactoring that changed the namespacings of some files to improve code consistency.

## v3.7.4-beta

### Fixed

- Server power commands

## v3.7.3-beta

### Fixed

- Server deletion failing when the virtual machine is running

## v3.7.2-beta

### Fixed

- Error unmounting media (or ISOs) in the server control panel in the client area

## v3.7.1-beta

### Fixed

- Server bandwidth statistic not updating #14

## v3.7.0-beta

### Fixed

- Overallocation check logic whenever an administrator tries to update a server's build #16
- Issue where you can't use IPv6 for nameservers

### Changed

- Made account_password required by default for creating new servers and server installations
- Refactored all settings pages
- Refactored menu component to reduce bundle size
- Refactored Server Usages and Rate Limit sync for better scaling
- Minor frontend styling
- Refactored disk data transfer object
- All password inputs (except for Convoy user account password) has these two validation rules:
    1. `/^[A-Za-z0-9!@#$%^&*()_+\-=[\]{}|;\':",.\/<>?\\ ]*$/` for checking if the password contains only characters on
       the U.S. English keyboard.
    2. `/^(?=.*[a-z])(?=.*[A-Z])(?=.*[0-9])(?=.*[!@#\$%\^&\*])(?=.{8,})/` for checking if the password contains 8
       characters, 1 uppercase, 1 lowercase, 1 number and 1 special character.

### Added

- Search bars in the administrator area
- Log rotation for Laravel log file
- Proxmox user pruning to prune expired temporary NoVNC users

## v3.6.2-beta

### Fixed

- IP Addresses being clipped if too long in the UI (x2)
- Hostname validation regex in frontend
- Viewport glitch when a server name or hostname is too long
- Validation rule not catching special characters from other languages for OS password validation

### Note

If you are developing automation software for Convoy, please implement these regular expressions in your code.
Otherwise, your code will error when you send invalid requests.

- server `account_password` validation
    - `/^[A-z0-9!@£$%^&*()\'~*_+\-]+$/` to detect special characters from other language
    - `/^(?=.*[a-z])(?=.*[A-Z])(?=.*[0-9])(?=.*[!@#\$%\^&\*])(?=.{8,})/u` minimum password requirements
- server `hostname` validation
    - `/^(([a-zA-Z0-9]|[a-zA-Z0-9][a-zA-Z0-9\-]*[a-zA-Z0-9])\.)*([A-Za-z0-9]|[A-Za-z0-9][A-Za-z0-9\-]*[A-Za-z0-9])$/`

## v3.6.1-beta

### Fixed

- IP Addresses being clipped if too long in the UI
- Awkward delete address modal

## v3.6.0-beta

### Fixed

- IPv6 addresses wouldn't display in client area settings
- Confusing "account password" placeholder when creating a server in the admin area

### Added

- Ability to view IP addresses of a server on the dashboard in the client area

## v3.5.1-beta

### Added

- Support for hosting Convoy without a hostname

### Changed

- Default redis configuration in .env because some people were getting confused by the documentation

## v3.5.0-beta

### Changed

- Settings layout for client side server settings

### Fixed

- possibility that `address_ids` will cause an exception when it's null when creating a new server

## v3.4.0-beta

### Changed

- Refactored routes

### Added

- Navigation Bar Context. Now switching pages are even more seamless

## v3.3.0-beta

### Fixed

- Lack of cancel button when deleting an API key

### Added

- Ability for administrators to impersonate the client view for a server and also visit the server's configuration in
  the admin area.
- Warnings when creating a new node to disable privilege separation and grant root permissions.

## v3.2.0-beta

### Fixed

- Broken network syncing when updating an address's assigned server
- Text alignment for server counter on the users table in the admin area

### Added

- Hyperlinks to the owner on the servers table

## v3.1.2-beta

### Fixed

- Scoped routing bindings in RouteServiceProvider that were breaking some routes

## v3.1.1-beta

### Fixed

- Conflicting named routes that would break route optimization/caching

## v3.1.0-beta

### Fixed

- IP Address updating
- Server build updating

### Removed

- Option to sync or not sync network settings when deleting an IP address
    - The default behavior is always to sync

## v3.0.0-beta (Tuxedo)

### Fixed

- Server installs
- a bunch of other stuff

### Changed

- from proprietary hard-coded api tokens to Bearer tokens for the application/external api
- the whole entire frontend

### Added

- Server hostnames
- Node location grouping

### Notes

- This release is so big that I can't really summarize everything

![The maxwell cat meme is the mascot for v3](https://imgur.com/mowvogE.png)

## v2.0.3-beta

### Fixed

- Inability to delete IP address from the admin user interface

## v2.0.2-beta

### Fixed

- FQDN validator for the hostname field when adding a new node

## v2.0.1-beta

### Fixed

- Problem where validation errors for the SSH key wouldn't show up
- Bug where user couldn't unset a SSH key after saving one

## v2.0.0-beta (Bombay)

### Added

- Storing of CPU, memory, disk, snapshots, backups, and bandwidth limits
- Added server suspensions
- Added real-time status updates of server installs (though it will be deprecated in v3.x.x)
- Automatic bandwidth throttler when a user exceeds the bandwidth limit

### Changed

- Internally, server details are now passed around the application using Laravel Data by Spatie. Though in v3.x.x, we
  are planning on switching to Data Transfer Objects by Spatie. We pulled the wrong package and didn't realize until one
  month in using the package LOL.
- Virtual machines are now limited to one disk. Multiple disks may be supported when a daemon is available in the
  future.
- The built-in web server is now Caddy instead of Nginx. This provides auto SSL out of the box.

### Fixed

- The commands in the node viewing page for installing the VNC Broker and templates.

### Known Bugs

- The real-time server installation communication is known to be buggy and will be resolved in v3.x.x
- Editing the server field for IP Addresses will sometime result in the first server of the node to be used. This will
  be resolved in v3.x.x

![The Bombay cat breed is the mascot for v2](https://imgur.com/fP6oxn9.png)
