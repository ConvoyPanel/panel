# Configuration

> On the `main` branch, this page describes the next release. For the one you run
> (`convoy version`), open the page at its tag, such as
> [6.0.0-alpha.8](https://github.com/ConvoyPanel/panel/blob/v6.0.0-alpha.8/docs/configuration.md).

Convoy is configured through environment variables. Everything has a default in
`config/` except the handful of values that are specific to your install, so a
working `.env` is short.

- **`.env.example`** — the local development template. Copy it, fill in the
  blanks, done.
- **`.env.docker.example`** — the production template used by the installer.
- **`.env.reference`** — every variable Convoy reads, with its default, in the
  order they appear below. Reference material; not something to copy.

A variable you do not set takes the default shown here. Setting a variable to
its default has no effect, so prefer leaving it out — a short `.env` is easier to
review than one where the meaningful lines are buried.

### Values with a `$`

On a container install, Docker Compose reads `$name` in `/opt/convoy/.env` as a
variable and drops it when there is none by that name, so
`DB_PASSWORD=Ext$Pg9-Pass` reaches the panel as `Ext-Pass`. Put the value in
single quotes: `DB_PASSWORD='Ext$Pg9-Pass'`. `convoy up` and `convoy upgrade` warn
about values this happens to.

### Published ports

These are read by `compose.yml`, not by the panel. Run `convoy up` after changing
them.

| Variable | Default | Notes |
| --- | --- | --- |
| `CONVOY_HTTP_PORT` | `80` | The host port for HTTP, which only redirects to HTTPS and answers certificate checks. |
| `CONVOY_HTTPS_PORT` | `443` | The host port for HTTPS. |

Both take an address too: `127.0.0.1:8443` publishes the port on loopback only.
Automatic certificates need 80 and 443. Change them only behind
[your own proxy](deployment.md#your-own-proxy).

## Required

These have no useful default and must be set.

| Variable | Notes |
| --- | --- |
| `APP_KEY` | 32 random bytes, base64 encoded. Generate with `php artisan key:generate`. Every process — web, queue worker, scheduler — must share the same value: it decrypts sessions and encrypted columns, so changing it invalidates both. |
| `APP_URL` | The URL customers reach the panel on, including the scheme. Password-reset links, SSO deep links and asset URLs are all built from it. |
| `DB_*` | Connection details for Postgres. |
| `REDIS_*` | Connection details for Redis. Not optional — see below. |

### Redis is required

Horizon, the cache and the session store all run on Redis, so there is no
configuration in which Convoy runs without it. Horizon in particular has no
database-backed mode: every Proxmox action is a queued job, and the queue is
Redis. Plan for it as part of the install rather than as an add-on.

## Application

| Variable | Default | Notes |
| --- | --- | --- |
| `APP_NAME` | `Convoy` | Shown in the UI and used as the default mail sender name. |
| `APP_ENV` | `production` | Anything other than `local` disables developer conveniences. |
| `APP_DEBUG` | `false` | Never `true` on an internet-facing install: the debug page renders configuration and stack traces to whoever triggered the error. |
| `APP_TIMEZONE` | `UTC` | |
| `APP_LOCALE` | `en` | The language for someone whose browser asks for none the panel has: `en`, `de`, `es`, `zh-CN` or `zh-TW`. |
| `TRUSTED_PROXIES` | unset | Comma-separated IPs/CIDRs of proxies whose forwarded client-IP headers Convoy may trust. |

### Trusted proxies

Leave `TRUSTED_PROXIES` unset when the panel faces the internet directly. When a
load balancer or CDN sits in front of it, set it to that proxy's address —
otherwise the audit log and the rate limiter both see the proxy as the client,
which means one address for every customer.

A proxy on the panel's own host doesn't arrive from `127.0.0.1`: the container
sees the gateway of its Docker network, which is in `172.16.0.0/12` unless you
changed Docker's address pools. Trust that range only while the panel's ports are
published on loopback, as in
[Your own proxy](deployment.md#your-own-proxy).

Never use `*` on a public origin: it tells Convoy to believe whatever
`X-Forwarded-For` a request arrives with, which lets anyone forge their apparent
address and evade the rate limiter.

### Maintenance mode

| Variable | Default | Notes |
| --- | --- | --- |
| `APP_MAINTENANCE_DRIVER` | `file` | `file` or `cache`. |
| `APP_MAINTENANCE_STORE` | `redis` | Which cache store holds the flag when the driver is `cache`. |

`file` records maintenance mode on local disk, so `artisan down` only marks down
the process that ran it. That is correct for a single-process install and wrong
for a containerised one, where the web, worker and scheduler are separate
processes — those should set `APP_MAINTENANCE_DRIVER=cache` so all three go down
together.

Note that Convoy overrides Laravel's default for `APP_MAINTENANCE_STORE`.
Laravel points it at the `database` cache store, which reads a `cache` table
Convoy has no migration for; leaving it at the framework default and selecting
the `cache` driver makes every request fail with `relation "cache" does not
exist`.

## Sessions

| Variable | Default | Notes |
| --- | --- | --- |
| `SESSION_DRIVER` | `redis` | |
| `SESSION_LIFETIME` | `20160` | Minutes a session may go unused before it ends: two weeks. Every request restarts the count. Older installs have `525600` (a year) in `.env`, and keep it until you change it. |

## Logging

| Variable | Default | Notes |
| --- | --- | --- |
| `LOG_CHANNEL` | `stack` | `stack` writes files under `storage/logs`, which is what a bare-metal install wants. Containers should use `stderr` so output lands in `docker logs`. |
| `LOG_LEVEL` | `debug` | `info` is a better production default; `debug` is noisy enough to matter on a busy panel. |

## Mail

Set the SMTP server and the From address in **Settings → Mail**, which can also
send a test message. The panel says mail isn't set up until a server is saved
there.

With STARTTLS or implicit TLS, a message is encrypted or it isn't sent. None never
encrypts. For a mail server with a certificate of its own making, turn on **Accept a
self-signed certificate**: mail is still encrypted, but the panel no longer checks
that it's talking to your server.

`MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`
and `MAIL_FROM_NAME` are read once, when the panel is installed or an upgrade
creates those settings, so a panel that configured SMTP in `.env` keeps it.
Setting them later changes nothing on that page.

To send through Mailgun instead, leave the server on that page empty and set
`MAIL_MAILER=mailgun`, `MAILGUN_DOMAIN`, `MAILGUN_SECRET`, `MAIL_FROM_ADDRESS` and
`MAIL_FROM_NAME` (and `MAILGUN_ENDPOINT`, default `api.mailgun.net`, for the EU
region).

## Queue

| Variable | Default | Notes |
| --- | --- | --- |
| `HORIZON_DOMAIN` | unset | Serve Horizon from a dedicated subdomain. |
| `HORIZON_PATH` | `horizon` | Serve it from a different path. |
| `HORIZON_MAX_PROCESSES` | by memory, 8 to 60 | Most queue workers at once, for all queues together. Each takes about 60 MB, and by default they may use a third of the machine's memory. A quarter of them run the scheduled syncs. |

## Settings cache

| Variable | Default | Notes |
| --- | --- | --- |
| `SETTINGS_CACHE_ENABLED` | `true` | Caches resolved settings so reads do not hit the database. Invalidated automatically on save; leave enabled in production. |
| `SETTINGS_CACHE_MEMO` | `false` | Additionally memoize within a single request. Off by default because it makes settings written mid-request invisible to the rest of that request. |

## Retention and pruning

Consumed by the scheduled prune commands in `routes/console.php`. These only run
if the scheduler is running.

| Variable | Default | Notes |
| --- | --- | --- |
| `APP_AUDIT_PRUNE_DAYS` | `90` | Days of audit log to keep. Security events (authentication, credential and token changes) are exempt and kept forever. |
| `BACKUP_PRUNE_AGE` | `360` | Minutes after which a server backup that hasn't finished is marked as failed, unless Proxmox is still making it. `0` turns this off. |
| `DEPLOYMENT_RETENTION_PERIOD` | `90` | Days of deployment records to keep. |
| `DEPLOYMENT_STUCK_AGE` | `1440` | Minutes after which an in-progress deployment is treated as stuck. |
| `PROVISIONER_TIMEOUT_MINUTES` | `60` | Minutes a server's provisioner scripts have to report back once it is started. After that the panel removes their snippet from the node. A later report is still recorded. |

## Proxmox Backup Server

Add the backup server as a storage in Proxmox (Datacenter → Storage), then on the node's Storages page in the panel.
Convoy backs up to it, restores and deletes there like on any other storage.

- **One namespace per node or cluster.** Backups are filed under the VMID, and two nodes that aren't in one cluster can
  both have a VM 100. Give each its own namespace on the datastore, and set it in the storage's definition. The storage's
  page warns when two of them use the same one. Convoy never restores or deletes the archive of another server. In a
  shared namespace a backup fails with "unable to acquire backup group lock" when both nodes back up the same VMID at
  once, and with "backup owner check failed" when they sign in as different users.
- **One user.** The backup server lists a user's own backups only, unless it may audit the datastore. After a change of
  the storage's user or API token, Proxmox doesn't show the backups made before it, and they can't be restored or
  deleted. Make the new one their owner on the backup server.
- **Encryption.** Proxmox keeps the key of an encrypted storage on the cluster it was made on. Keep a copy somewhere
  else. To restore on another node or cluster, add the storage there with the same key.
- **Retention.** A storage with a retention rule in Proxmox deletes older backups after each new one, and so do prune
  jobs on the backup server. Neither knows about schedules in the panel, so set "Keep all backups" and let the panel's
  schedules delete old ones. A backup locked in the panel is protected in Proxmox, which both leave alone.
- **Missing backups.** Once an hour the panel looks whether its backups are still on their storages. One that isn't is
  marked Missing and can't be restored. `php artisan backups:check-archives` looks right away.
- **Compression** isn't offered, as the backup server always compresses.
- **Sizes.** Proxmox lists each backup with the size of the whole disks, though data that backups have in common is
  stored once. Toward a server's backup storage limit, a backup counts only what it added, which the panel reads from
  the end of the backup's task log. The first backup is large and later ones are small.
  - A backup whose log doesn't say it counts its full size. So do backups made before this version.
  - Deleting a backup frees less than its size while newer ones use the same data. What it counted moves to the next
    backup of the server, up to that one's full size, so the total stays at or above what the server really uses.
  - The figure is before compression, and per server. What two servers have in common counts for both.

## Whose VM a backup is of

Proxmox backs up whatever VM has the server's VMID, and a restore gives its disks to the server's owner. So before a
restore the panel reads the VM's UUID from the archive. If it isn't the server's, or can't be read, nothing is restored
and the backup says "Not recognized" in the list.

The backup can still be the server's own. Proxmox gives every new VM its own UUID, and older versions of Convoy didn't
keep it, so backups from before a rebuild back then have one that Convoy doesn't know. An administrator who restores
such a backup is told the name, addresses and UUID of the VM in it, and can confirm that it was the server's. This holds
for all of the server's backups with that UUID, so the owner can restore them too from then on.

## Rate limits

| Variable | Default | Notes |
| --- | --- | --- |
| `BACKUP_THROTTLE_LIMIT` | `2` | Backups allowed per server... |
| `BACKUP_THROTTLE_PERIOD` | `600` | ...per this many seconds. |

## Outbound HTTP

Applied to calls out to Proxmox and Anchor.

| Variable | Default | Notes |
| --- | --- | --- |
| `GUZZLE_CONNECT_TIMEOUT` | `5` | Seconds to establish a connection. |
| `GUZZLE_TIMEOUT` | `15` | Seconds for the whole request. Raise it if a hypervisor is slow to answer, but not far: a long timeout means a wedged node holds queue workers open instead of failing fast. |

## Anchor

What the [panel key](deployment.md#the-panel-key) vouches for, besides a certificate a CA issued for the panel URL.

| Variable | Default | Notes |
| --- | --- | --- |
| `ANCHOR_VOUCHED_CERTIFICATES` | unset | SHA-256 fingerprints of certificates Anchor should accept for the panel, comma-separated, in hex with or without colons. For a proxy of your own whose certificate no CA issued. The panel's own certificate on an IP install, and the one it serves for `APP_DOMAIN`, are vouched for without this. |
| `ANCHOR_SELF_TLS_ADDRESS` | `127.0.0.1:8443` | Where the panel reads the certificate its web server presents for `APP_DOMAIN`, with a TLS handshake to itself. Empty skips it. |

### Nodes with only an IPv6 address

Docker gives the panel's containers IPv4 alone, so a node with only an IPv6
address stays unreachable even when the host itself can reach it. Turn IPv6 on for
the panel's network in `compose.override.yml`, next to `compose.yml`:

```yaml
networks:
  default:
    enable_ipv6: true
```

Then recreate the network with `docker compose down` and `docker compose up -d`.
The host needs an IPv6 connection of its own and Docker Engine 27 or later, which
picks the containers' addresses and translates them to the host's.

## Update checks

| Variable | Default | Notes |
| --- | --- | --- |
| `UPDATE_CHECK_REPOSITORY` | `ConvoyPanel/panel` | The repository the admin dashboard checks for newer releases. |
| `UPDATE_CHECK_ANCHOR_REPOSITORY` | `ConvoyPanel/anchor` | The repository the Nodes page and the dashboard check for newer Anchor releases. Proxmox VE updates come from each node's own package repositories. |

## Telemetry

| Variable | Default | Notes |
| --- | --- | --- |
| `CONVOY_TELEMETRY_ENABLED` | `true` | `false` stops the anonymous daily usage report. The admin Settings switch then shows it as off and cannot turn it on. |
| `CONVOY_TELEMETRY_URL` | `https://convoypanel.com/api/v1/telemetry` | Where the report is sent. Leave it empty on an install that cannot reach the internet. [telemetry.md](telemetry.md) lists every field. |

## Metrics (optional)

| Variable | Default | Notes |
| --- | --- | --- |
| `VICTORIAMETRICS_URL` | unset | Endpoint backing the admin dashboard's metric history (deltas and sparklines). Leave unset to disable; the dashboard works without it. |

## API

See [`api.md`](api.md).

| Variable | Default | Notes |
| --- | --- | --- |
| `API_RATE_LIMIT` | `240` | Requests per minute for each API token. Application tokens restricted to an IP allowlist aren't limited. `0` turns the limit off. |
| `API_IDEMPOTENCY_TTL_HOURS` | `24` | How long a write sent with an `Idempotency-Key` is remembered. |
| `API_DOCS_PUBLIC` | `false` | Serve the API reference at `/api/docs` and its OpenAPI documents without signing in. Without it they take a signed-in account, and the documents an API token too. |

## Private destinations for webhooks and ISO links

| Variable | Default | Notes |
| --- | --- | --- |
| `OUTBOUND_ALLOWED_HOSTS` | unset | Host names, IP addresses and CIDR ranges that webhooks and ISO links may use although they aren't public, separated by commas: `billing.internal,10.20.0.0/16`. |

Convoy refuses a webhook or an ISO link that leads to a loopback, private,
link-local, carrier-NAT or Tailscale (`100.64.0.0/10`), IPv6 unique local or
cloud metadata address, because both can otherwise reach services on the panel's
and the nodes' own networks. If your billing system or ISO mirror is on a
private network, list it here and restart the panel. A name in the list is
allowed whatever address it has, so list one only if you control its DNS.

## SSO deep links (optional)

Created with `POST /api/application/v1/users/{user}/generate-sso-token`. See
[`api.md`](api.md#signing-a-customer-in).

| Variable | Default | Notes |
| --- | --- | --- |
| `SSO_LINK_TTL` | `60` | Signed-link lifetime, in seconds. |
| `SSO_AUDIT_CHANNEL` | `LOG_CHANNEL` | Log channel each consumed link is written to. |

## OAuth / OIDC (optional)

Sign-in with Google, GitHub, GitLab and a generic OpenID Connect provider is set
up in **Settings → Single sign-on**, which shows the redirect URI to register
with each provider. A provider appears on the login screen once it's turned on
there with a client ID and secret.

An identity signs in to the account it's linked to, without that account's
password or second factor. A user links one from Account → Security, which
asks for their password or a passkey first. When an
identity isn't linked to any account but its verified email matches one, the
login page asks for that account's password and second factor, or a passkey,
and links the identity once that sign-in succeeds. The identity waits 10
minutes for it. Turn on **Trust this provider's email addresses** for a
provider to skip that step: its verified email then signs in to the matching
account, admins included, without the account's password or second factor.
It's off for every provider until an admin turns it on.

The `OAUTH_*` variables below are read once, when an upgrade creates those
settings, so a panel that configured sign-in in `.env` keeps it. After that
they're ignored; change sign-in on the settings page.

| Variable | Default | Notes |
| --- | --- | --- |
| `OAUTH_REGISTRATION` | `false` | Auto-create a non-admin user for an identity matching no existing account. |
| `OAUTH_LINK_BY_VERIFIED_EMAIL` | | No longer read. Each provider's **Trust this provider's email addresses** switch replaces it, and the upgrade turns it off. |

Per provider — `GOOGLE`, `GITHUB`, `GITLAB`, `OIDC`:

- `OAUTH_<PROVIDER>_ENABLED` (default `false`)
- `OAUTH_<PROVIDER>_CLIENT_ID`
- `OAUTH_<PROVIDER>_CLIENT_SECRET`

`OAUTH_<PROVIDER>_REDIRECT_URI` (default `/api/auth/oauth/<provider>/callback`)
is still read from the environment. For OpenID Connect, `OAUTH_OIDC_BASE_URL`,
`OAUTH_OIDC_LABEL`, `OAUTH_OIDC_SCOPES`, `OAUTH_OIDC_AUTH_URL`,
`OAUTH_OIDC_TOKEN_URL` and `OAUTH_OIDC_USERINFO_URL` are imported the same way.

A provider added to `config/oauth.php` by hand is still configured there.
