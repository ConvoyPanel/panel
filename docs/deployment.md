# Deployment

Convoy is deployed as a container image. The supported install is a dedicated
host running Docker, with the panel, its queue worker, its scheduler and —
unless you bring your own — Postgres and Redis on it.

Like VirtFusion and SolusVM, Convoy expects to be the only application on the
host. It binds ports 80 and 443 and assumes it owns them.

## Install

```bash
curl -fsSL https://install.convoypanel.com/6 | sudo bash
```

The installer asks for the hostname customers will reach the panel on and an
email address for the first administrator, installs Docker if it is missing,
writes `/opt/convoy`, starts the stack, and prints a URL and a temporary
password. It installs the newest 6.x release. Pass `--version` for another one
(see [Versions](#versions)).

Non-interactively:

```bash
curl -fsSL https://install.convoypanel.com/6 | sudo bash -s -- \
  --domain panel.example.com --email you@example.com --yes
```

### Requirements

- Debian 12/13, Ubuntu 22.04/24.04, AlmaLinux 9/10 or Rocky Linux 9/10
- 4 GB RAM minimum. Below that the host runs out of memory when the worker starts, so the installer stops.
- 20 GB disk
- Ports 80 and 443 free and reachable
- `x86_64` or `arm64`

### TLS

If the hostname you give the installer is a domain that resolves to the host, a
certificate is obtained automatically over ACME and renewed without further
action. Certificates are stored in a volume, so they survive upgrades.

If you give it an IP address, the panel serves a self-signed certificate and
browsers will warn on first visit — certificate authorities do not issue for
bare IPs. The certificate names the address and is kept in the storage volume,
so it stays the same across upgrades. The enrollment commands for nodes and
relays carry its SHA-256 fingerprint (`--panel-tls-sha256`), and Anchor trusts
that one certificate, so an IP install can manage nodes. To check the
fingerprint on the panel host, run `convoy shell web openssl x509 -noout
-fingerprint -sha256 -in storage/tls/panel.crt`. To move to a domain later, point it at the host, set `APP_DOMAIN` and
`APP_URL` to it and `CONVOY_AUTO_HTTPS=on` in `/opt/convoy/.env`, and run
`convoy up`. Nodes enrolled while the panel was on its IP address still trust
only the old certificate, so run the enrollment command again on each of them
(the node's Settings → Anchor → Enrollment command).

To terminate TLS somewhere else instead, set `CONVOY_AUTO_HTTPS=off` and put your
proxy in front, then set `TRUSTED_PROXIES` to its address (see
[configuration.md](configuration.md#trusted-proxies)) — otherwise every client
appears to Convoy as the proxy.

## Day-to-day

`convoy` wraps the underlying `docker compose` commands:

```
convoy ps                 status of every container
convoy logs web           follow the panel's logs
convoy upgrade            back up, pull new images, restart, verify
convoy backup             dump the database to /opt/convoy/backups
convoy artisan <cmd>      run an Artisan command
convoy shell [svc] [cmd]  open a shell, or run a command, in a container (default: web)
convoy horizon            queue worker status
convoy support            send logs and diagnostics to the Convoy team
```

Nothing here is magic — if you know Docker, `cd /opt/convoy` and use
`docker compose` directly.

## Upgrading

```bash
convoy upgrade
```

This pulls the new images and replaces the `convoy` command with the new
release's copy. It updates `compose.yml` too, unless you've edited it: then the
new one is saved next to it as `compose.yml.new`. It stops the scheduler, lets
the worker finish its current jobs and takes a database backup. Then it starts
the web container, which runs the migrations, waits for the panel to report
healthy, and starts the worker and scheduler again.

### Versions

`CONVOY_VERSION` in `/opt/convoy/.env` sets which releases `convoy upgrade`
moves to:

| `CONVOY_VERSION` | `convoy upgrade` moves to |
| --- | --- |
| `6` (what the installer writes) | the newest 6.x release, never 7.0. Until 6.0.0 is out, the newest 6.x alpha or beta |
| `6.1` | the newest 6.1.x release |
| `6.0.1` | nothing: that release only |

A new major is never a routine upgrade. To move to one, read its upgrade notes,
set `CONVOY_VERSION` to its number and run `convoy upgrade`. The installer takes
the same values with `--version`.

A new major can't run the jobs an older one queued. When `convoy upgrade` moves
to a new major, it lets the worker finish every queued job before it replaces
anything, then takes the panel offline so nothing new is queued, and checks
again. A running backup or server build keeps its job queued until it's done,
so upgrade when none is in progress. If the queue doesn't empty within 10
minutes, the upgrade stops with the panel still on the old release. Run
`convoy upgrade` again once those jobs have finished. `CONVOY_UPGRADE_QUEUE_TIMEOUT`
sets the wait in seconds.

### From 5.x

5.x stays on 5.x releases until you change its `CONVOY_VERSION`. Read the
Upgrading section of the [changelog](../CHANGELOG.md) first: templates, ISOs and
Coterm don't carry over. Then, on the 5.x host:

1. Set `CONVOY_VERSION=6` in `/opt/convoy/.env`.
2. Run `convoy upgrade`.

5.x's `convoy upgrade` replaces itself with this release's command, which carries
out the rest of the upgrade as above. Like any move to a new major, it first
waits for the jobs 5.x has queued (see [Versions](#versions)). A v4 install
moves to 5.x first, with 5.x's `convoy import-v4`.

## What is actually running

| Service | What it does |
| --- | --- |
| `web` | Serves the panel. FrankenPHP (Caddy + PHP in one process), which also terminates TLS. |
| `worker` | Horizon. Every Proxmox action is a queued job, so nothing works without this. |
| `scheduler` | `schedule:work`. Runs the entries in `routes/console.php`, including the per-minute node and Anchor liveness polls that drive the status indicators. |
| `postgres` | Bundled database. |
| `redis` | Bundled Redis, used for the queue, cache and sessions. |
| `relay` | The bundled Anchor relay. Browsers open server consoles through it at `https://<panel>/relay`, so consoles work without opening a port on any node. |

The first three are the same image with different commands. All application
configuration lives in `/opt/convoy/.env` and is read by all three.

### The bundled relay

The `relay` container enrolls itself with `CONVOY_RELAY_TOKEN` from `.env`,
which the installer generates. On first start it appears on the Relays page as
"Bundled relay" and becomes the default relay, unless one is already set in
Anchor settings. Its addresses follow `APP_URL`, so there is nothing to
configure.

It reaches the panel on `http://web:8081`, a listener inside the Compose network
that is never published on the host. The public site can't serve that role: on
an IP install its certificate is self-signed, and behind your own proxy it may
not be reachable from inside the stack at all.

`convoy upgrade` adds a token to an install that doesn't have one yet. To turn
the relay off, set `CONVOY_RELAY_TOKEN=` (empty), run `convoy up`, and pick
another default relay, or none, in Anchor settings. An empty token stays empty
across upgrades.

### Node agents

Anchor on a node serves HTTPS on port 2115 with the node's own Proxmox
certificate, and the panel reaches it at the node's address on that port. The
panel checks the certificate against the cluster CA it stored when the node
enrolled, so a node reached over a VPN or tailnet address works without a
certificate for that name. Only the panel and relays connect to port 2115:
browsers go through a relay.

The panel makes every Proxmox API call through the agent. Anchor forwards each
one to the node's own API on `127.0.0.1:8006` with an API token it created at
enrollment, which stays on the node. The panel stores no Proxmox credentials
and needs no route to port 8006, so that port can be closed to everything but
the node itself. A node without Anchor, or with an older build that can't carry these calls, can't
be managed: its Settings page has the command to install or update it.

Proxmox applies server firewall rules, policies and address filtering only
while its datacenter firewall is on, and a fresh Proxmox install has it off.
The panel checks each node every 15 minutes and asks for it on the node's page
and under Needs attention. It doesn't turn the firewall on by itself: Review
on that notice lists the changes, and Turn on makes them for every node in the
cluster.

Nodes send the panel a heartbeat every minute, and the reply carries their
settings. Change a node's addresses or relay from the Connectivity card on its
page; the agent picks the change up on its next heartbeat.

Convoy is a control plane: almost every request spends its time waiting on the
Proxmox API rather than on PHP. The web tier is therefore configured for
predictability rather than raw throughput, and running more `web` replicas is
rarely the answer to a slow panel — check the hypervisors first.

## Using your own database and Redis

Point `DB_*` and `REDIS_*` at your own hosts in `/opt/convoy/.env`, then edit
`/opt/convoy/compose.yml` and delete:

- the `postgres` and `redis` services,
- the `depends_on:` block from `web`,
- the `postgres:` and `redis:` entries under `depends_on:` in `worker` and
  `scheduler` (leave `web:` there, so neither starts before the web container),
- the `postgres:` and `redis:` entries under `volumes:`.

Then apply it:

```bash
cd /opt/convoy
docker compose up -d --remove-orphans
```

The image is identical either way. Your edits to `compose.yml` survive upgrades.
When a release changes the file, `convoy upgrade` leaves yours alone and saves
the new one as `compose.yml.new` for you to compare.

Note that `convoy backup` only handles the bundled database; with an external
one, back it up with your provider's tooling.

## Backups

`convoy backup` writes a gzipped `pg_dump` to `/opt/convoy/backups`. It is
run automatically before every upgrade. It is *not* run on a schedule — put it
in cron if you want that:

```
0 3 * * * /usr/local/bin/convoy backup >/dev/null
```

Volumes hold the database, Redis data, issued certificates and the contents of
`storage/`. `docker compose down` leaves all of them in place; `down -v` destroys
them.

## Troubleshooting

**The panel container will not start.** Its startup checks fail loudly and on
purpose. `convoy logs web` will name the problem — a missing `APP_KEY`, an
`APP_URL` still pointing at localhost, or a storage volume the container cannot
write to.

**Everything looks fine but nothing happens when I act on a server.** The worker
is down. `convoy horizon` tells you; `convoy logs worker` tells you why.

**Status indicators are stale.** The scheduler is down. `convoy logs
scheduler` should show `nodes:poll` and `anchors:poll` running each minute.

**A console won't open, or a node shows a failing path.** The node's
Connectivity card checks each connection between the panel, the node and
browsers, and says which one fails and why.

**Certificate errors.** ACME needs port 80 reachable from the internet and a
domain that resolves to this host. `convoy logs web` includes Caddy's output,
which says precisely which of those failed.
