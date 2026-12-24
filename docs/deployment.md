# Deployment

> On the `main` branch, this page describes the next release. For the one you run
> (`convoy version`), open the page at its tag, such as
> [6.0.0-alpha.8](https://github.com/ConvoyPanel/panel/blob/v6.0.0-alpha.8/docs/deployment.md).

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

Give the hostname alone, without `https://`. If the installer is interrupted, or
stops because something is missing, run it again: it goes on with the same
settings. On a machine whose ports 80 and 443 belong to a proxy, add
`--behind-proxy` (see [Your own proxy](#your-own-proxy)).

One machine runs one install. To
start over on a machine that had one, delete its containers and volumes along
with its directory: `cd /opt/convoy && docker compose down -v && rm -rf /opt/convoy`.
The installer stops when it finds an earlier install's volumes, because their
database opens only with the password in that install's `.env`.

### Requirements

- Debian 12/13, Ubuntu 22.04/24.04, AlmaLinux 9/10 or Rocky Linux 9/10
- 4 GB RAM minimum. Below that the host runs out of memory when the worker starts, so the installer stops.
- 20 GB disk
- Ports 80 and 443 free and reachable. Docker publishes them itself, past ufw and firewalld, so they are open even when those don't list them.
- Docker Engine with its Compose plugin. The installer installs both when Docker is missing. Podman doesn't work.
- `x86_64` or `arm64`
- Outbound HTTPS over IPv4 to `ghcr.io`, `registry-1.docker.io`, `get.docker.com`, `download.docker.com` and `github.com`. A machine with only IPv6 can't install Convoy, because not all of those have IPv6 addresses.

If the machine reaches the internet through an HTTP proxy, Docker needs to know
it too: `curl` working isn't enough. Install Docker first, put this in
`/etc/docker/daemon.json`, run `systemctl restart docker`, and then run the
installer with `https_proxy` set:

```json
{
  "proxies": {
    "http-proxy": "http://proxy.example.com:3128",
    "https-proxy": "http://proxy.example.com:3128",
    "no-proxy": "localhost,127.0.0.0/8"
  }
}
```

### TLS

If the hostname you give the installer is a domain that resolves to the host, a
certificate is obtained automatically over ACME and renewed without further
action. Certificates are stored in a volume, so they survive upgrades. If there
is no certificate a minute after the panel starts, the installer says so: until
the domain points at this machine and ports 80 and 443 are open, the URL gives a
TLS error.

If you give it an IP address, the panel serves a self-signed certificate and
browsers will warn on first visit — certificate authorities do not issue for
bare IPs. The certificate names the address and is kept in the storage volume,
so it stays the same across upgrades. Anchor accepts it because the
[panel key](#the-panel-key) vouches for it, so an IP install can manage nodes.
Each node shows "Panel certificate not CA-verified" on its page, and Needs
attention has one entry for all of them.

To move to a domain later, see [Moving to another
domain](#moving-to-another-domain).

### Your own certificate

To use a certificate from your own CA, or a wildcard one, turn the automatic
certificate off and put yours next to `.env`. 6.0.0-alpha.8 and older don't read it.

```bash
cd /opt/convoy
mkdir -p tls
cp /path/to/fullchain.pem tls/panel.crt
cp /path/to/privkey.pem tls/panel.key
chmod 600 tls/panel.key
sed -i 's/^CONVOY_AUTO_HTTPS=.*/CONVOY_AUTO_HTTPS=off/' .env
convoy up
```

`panel.crt` holds the certificate and then any intermediate ones. `convoy up`
checks that the key belongs to it and that it covers `APP_DOMAIN`, and says so if
not. Convoy only reads the two files. Anchor accepts the certificate whoever
issued it, because the [panel key](#the-panel-key) vouches for it.

Convoy doesn't renew this certificate. Fourteen days before it expires, Needs
attention says so. Replace the files and run `convoy up` again, or have your ACME
client do both after a renewal. To go back to a certificate from Convoy, move the
two files out of the directory and run `convoy up`.

### Moving to another domain

1. Point the new domain at the panel's machine. Leave the old one pointing there
   too.
2. Set `APP_DOMAIN` and `APP_URL` to the new one in `/opt/convoy/.env`. When you
   move from an IP address, set `CONVOY_AUTO_HTTPS=on` as well.
3. Run `convoy up`.

Requests from people to the old address are redirected to the new one, after a
certificate warning if it's a domain.

Nodes don't need to enroll again. A node still calls the old address at first,
the [panel key](#the-panel-key) vouches for the new certificate there, and the
panel's signed reply tells it the new address. It moves within a few minutes, or
up to seven after two moves in a row. When the old address no longer leads to the
panel, the panel tells the node itself. That needs the Anchor released with this
version of the panel, or a newer one. With an older one, keep the old domain until
no node's Connectivity card says that the agent hasn't picked up the latest
settings.

A node that can't reach the new address, such as before its DNS has the new
domain, keeps the old one and tries again every 15 minutes. **Try again** under
Connectivity on the node's page does it at once. If a node can't be told, that
page shows which address it still calls, when it was last heard from, and a
command to run on it. That command sets `panel_url` in `/etc/anchor/anchor.toml`
and restarts Anchor.

Some things belong to the old address and don't move by themselves:

- Passkeys. Browsers offer one only at the domain it was made at, so everyone adds
  a new one. Until then they sign in with their password and, unless they have an
  authenticator app, a recovery code. `convoy up` says how many accounts that is
  before it moves the panel. For someone without a recovery code, an administrator
  turns two-factor off on the user's Security page. For an administrator, use
  `convoy reset-access <email> --keep-password --disable-2fa`.
- Single sign-on. Add the new callback URL at each provider.
- The From address in Settings → Mail, and the panel URL in Settings → Anchor if
  you entered one there.
- Links in emails that were already sent.

### Your own proxy

The installer's `--behind-proxy` sets this up for a proxy on the panel's own host.
The panel then listens on `127.0.0.1`, with HTTP on port 8080 and HTTPS on 8443, or
on the ports you name with `--behind-proxy=9080:9443`. On an existing install, set
these in `/opt/convoy/.env` and run `convoy up`:

```dotenv
CONVOY_AUTO_HTTPS=off
CONVOY_HTTP_PORT=127.0.0.1:8080
CONVOY_HTTPS_PORT=127.0.0.1:8443
TRUSTED_PROXIES=172.16.0.0/12
```

- `CONVOY_HTTP_PORT` and `CONVOY_HTTPS_PORT` free ports 80 and 443 for the proxy.
  With only a port number, such as `8443`, Docker publishes it on every address
  and clients can go around the proxy.
- `TRUSTED_PROXIES` is where the proxy's requests come from, as the container
  sees them. For a proxy on the same host that is the gateway of the container's
  network and not `127.0.0.1`. Docker picks that network from `172.16.0.0/12`
  unless you changed its address pools. To see the one in use, run
  `docker network inspect convoy_default -f '{{(index .IPAM.Config 0).Gateway}}'`.
  Without this setting, every client appears to Convoy as the proxy, and Needs
  attention says so.

For a proxy on another machine, set `TRUSTED_PROXIES` to that machine's address,
publish the ports on an address it can reach, and let only the proxy through to
them.

Point the proxy at the **HTTPS** port. The HTTP port answers every request with a
redirect to HTTPS, whatever `X-Forwarded-Proto` says, so a proxy that forwards to
it loops. That includes Cloudflare's "Flexible" mode: use "Full". The panel's
certificate is self-signed, so don't have the proxy verify it. The proxy also has
to pass the `Host` header and WebSocket upgrades, which consoles use. For nginx:

```nginx
map $http_upgrade $connection_upgrade {
    default upgrade;
    ""      close;
}

server {
    listen 443 ssl;
    server_name panel.example.com;
    ssl_certificate     /etc/ssl/panel.example.com.crt;
    ssl_certificate_key /etc/ssl/panel.example.com.key;

    location / {
        proxy_pass https://127.0.0.1:8443;
        proxy_http_version 1.1;
        proxy_ssl_server_name on;
        proxy_ssl_name $host;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $connection_upgrade;
        proxy_read_timeout 1h;
        client_max_body_size 0;
    }
}
```

For Caddy, `header_up Host {host}` is needed. Without it Caddy sends the address
of the panel's port as the host, and the panel redirects that to its own domain
in a loop:

```caddyfile
panel.example.com {
    reverse_proxy https://127.0.0.1:8443 {
        header_up Host {host}
        transport http {
            tls_insecure_skip_verify
        }
    }
}
```

For Traefik, in a file provider:

```yaml
http:
  routers:
    convoy:
      rule: Host(`panel.example.com`)
      entryPoints: [websecure]
      service: convoy
      tls:
        certResolver: letsencrypt
  services:
    convoy:
      loadBalancer:
        serversTransport: convoy
        servers:
          - url: https://127.0.0.1:8443
  serversTransports:
    convoy:
      insecureSkipVerify: true
```

To check WebSocket upgrades, open a node's page: the console path on its
Connectivity card fails when the proxy blocks them.

If no certificate authority issued the proxy's certificate, list its SHA-256 in
`ANCHOR_VOUCHED_CERTIFICATES` (see [configuration.md](configuration.md#anchor)) so
Anchor accepts it.

### The panel key

The panel has an Ed25519 identity key, created on first start in
`storage/anchor/identity.key`. Every enrollment command pins it
(`--panel-key sha256:…`), and Anchor checks every reply from the panel against
it. A reply the key didn't sign, or that was signed for another request or
more than five minutes ago, counts as no reply. The panel also signs the list
of certificates it serves, and that list is what Anchor accepts a certificate
from when no certificate authority issued it for the panel URL.

The installer prints the key's fingerprint at the end, and `convoy panel-key`
prints it again. On an install whose certificate no CA issued, the page that
shows an enrollment command came through a certificate warning, so it says to
compare the command's `--panel-key` with `convoy panel-key` over SSH. Or take
the command from the panel's host: `convoy enrollment-command <node>` prints a
node's, `convoy enrollment-command --relay <relay>` a relay's, and
`convoy enrollment-command --new <name>` a single-use command for a new node,
good for 15 minutes.

Nodes enrolled before the panel had a key keep working. Anchor 0.1.0-alpha.4
and later pins the key from a heartbeat reply by itself when its connection to
the panel is verified. Otherwise the node's page shows the command that pins
it, `anchor pin-panel-key sha256:…`, to run as root on the node.

#### Rotating the key

`convoy panel-key rotate` creates a new key. New enrollment commands carry it,
and each node and relay moves to it on its next heartbeat, once it has checked
that the old key signed the new one over. `convoy panel-key` and Settings →
Anchor list the ones still on the old key. When there are none,
`convoy panel-key retire` deletes the old key. With `--force` it retires the
key anyway and lists the nodes and relays that then have to enroll again.

Rotating doesn't help if the key leaked, because whoever holds it can sign a
rotation too. Run `convoy panel-key replace --force` instead. It creates a new
key the old one doesn't vouch for, and every node and relay has to enroll again
or pin the new key with the command `convoy panel-key` prints.

## Day-to-day

`convoy` wraps the underlying `docker compose` commands:

```
convoy up                    start the stack, and apply changes to .env
convoy down                  stop the stack and keep its data
convoy restart [service]     restart everything, or one service
convoy ps                    every service, and whether it's running
convoy logs web              follow the panel's logs
convoy logs web --errors     only the errors
convoy upgrade               back up, pull new images, restart, verify
convoy backup                dump the database and the panel key to /opt/convoy/backups
convoy restore <backup>      replace the database with a backup
convoy reset-access <email>  let someone who is locked out sign in again
convoy artisan <cmd>         run an Artisan command
convoy panel-key             show the panel key, or rotate, retire or replace it
convoy enrollment-command    print the command that enrolls a node or relay
convoy shell [svc] [cmd]     open a shell, or run a command, in a container (default: web)
convoy horizon               queue worker status
convoy support               send logs and diagnostics to the Convoy team
```

`convoy help <command>` says more about each. `convoy up` waits until the panel
answers and prints its URL, or the reason it doesn't start. After a change to
`.env`, run it or `convoy restart`, which restarts containers that didn't change
too. Only one command that changes the install runs at a time.

`convoy reset-access` prints a new temporary password, signs the account out
everywhere and deletes its API keys. `--disable-2fa` also turns off two-factor sign-in,
and `--admin` makes the account a superadmin. It's recorded in the audit log.

Before you reboot the machine, run `convoy down`, and `convoy up` afterwards: the
panel doesn't start by itself then. `convoy down` gives the worker up to a minute
to finish the steps it's on, and stops the database and Redis last. Installs,
backups and migrations that aren't done go on after `convoy up`. If you reboot
without it, Docker stops everything at once. The worker can't finish, which can
hold up the reboot for a minute, and its steps are picked up again afterwards.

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
healthy, and starts the worker and scheduler again. It stops before changing
anything when less than 1 GB of disk is free. Once the new release runs, it
deletes the images of releases older than the one before it.

If an upgrade is interrupted, or the terminal closes, run `convoy upgrade` again.
What it did is in `/opt/convoy/backups/upgrade-<time>.log`.

The version of the bundled relay is part of `compose.yml`. When you've edited
that file, `convoy upgrade` still moves the relay to the version the release was
made for, and changes nothing else in it. A relay image you chose yourself is
left alone.

### Versions

`CONVOY_VERSION` in `/opt/convoy/.env` sets which releases `convoy upgrade`
moves to:

| `CONVOY_VERSION`                | `convoy upgrade` moves to                                                           |
| ------------------------------- | ----------------------------------------------------------------------------------- |
| `6` (what the installer writes) | the newest 6.x release, never 7.0. Until 6.0.0 is out, the newest 6.x alpha or beta |
| `6.1`                           | the newest 6.1.x release                                                            |
| `6.0.1`                         | nothing: that release only                                                          |

Changing `CONVOY_VERSION` doesn't move the panel by itself, and `convoy up` stops
until you run `convoy upgrade`, which makes a backup first. It refuses a release
older than the one that's running, whose code doesn't know the database any more.
To go back, set `CONVOY_VERSION` to the old release and
[restore](#restoring-a-backup) the backup from before the upgrade. 6.0.0-alpha.8 and
older [can't pause changes to nodes](#an-older-release) then.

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

The panel stays online during the first wait, so customers can still queue work.
Pick a quiet time. While it waits, and when it stops, `convoy upgrade` lists the
jobs that are left. A job for a node that's gone never finishes. To delete
everything that's queued, run

```bash
for queue in default sync webhooks; do convoy artisan horizon:clear --queue=$queue --force; done
```

A build or backup one of those jobs was following then stays unfinished in the panel.

After an upgrade that stopped this way, the `convoy` command is already the new
release's, and it works with the old panel. To go back to the old one, set
`CONVOY_VERSION` back and run `convoy upgrade`.

### From 5.x

5.x stays on 5.x releases until you change its `CONVOY_VERSION`. Read the
Upgrading section of the [changelog](../CHANGELOG.md) first: templates, ISOs and
Coterm don't carry over. Then, on the 5.x host:

1. Set `CONVOY_VERSION=6` in `/opt/convoy/.env`.
2. Run `convoy upgrade`.

5.x's `convoy upgrade` replaces itself with this release's command, which carries
out the rest of the upgrade as above. Like any move to a new major, it first
waits for the jobs 5.x has queued (see [Versions](#versions)), and it takes a
backup of the bundled database. To make one yourself before that, run
`convoy backup`. Up to 5.0.2 that command often says the bundled database is an
external one, by mistake: run it again until it prints the backup's path. A v4 install
moves to 5.x first, with 5.x's `convoy import-v4`.

## What is actually running

| Service     | What it does                                                                                                                                         |
| ----------- | ---------------------------------------------------------------------------------------------------------------------------------------------------- |
| `web`       | Serves the panel. FrankenPHP (Caddy + PHP in one process), which also terminates TLS.                                                                |
| `worker`    | Horizon. Every Proxmox action is a queued job, so nothing works without this.                                                                        |
| `scheduler` | `schedule:work`. Runs the entries in `routes/console.php`, including the per-minute node and Anchor liveness polls that drive the status indicators. |
| `postgres`  | Bundled database.                                                                                                                                    |
| `redis`     | Bundled Redis, used for the queue, cache and sessions.                                                                                               |
| `relay`     | The bundled Anchor relay. Browsers open server consoles through it at `https://<panel>/relay`, so consoles work without opening a port on any node.  |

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
not be reachable from inside the stack at all. `CONVOY_RELAY_TOKEN` is accepted
only on that listener, so it's no use to anyone outside the stack. That link never leaves the host,
so the relay pins the [panel key](#the-panel-key) the first time it sees it, and
checks every reply against it from then on. A bundled relay enrolled before the
panel had a key pins it the next time it starts. It needs Anchor 0.1.0-alpha.4,
which `compose.yml` names.

`convoy upgrade` adds a token to an install that doesn't have one yet. To turn
the relay off, set `CONVOY_RELAY_TOKEN=` (empty), run `convoy up`, and pick
another default relay, or none, in Anchor settings. An empty token stays empty
across upgrades.

### Install Anchor on a node

Each Proxmox VE node (version 8 or 9, amd64 or arm64) runs Anchor, from
Convoy's apt repository. Run this on the node as root. It also updates an
Anchor that's already there:

```bash
install -d -m 0755 /etc/apt/keyrings
curl -fsSL https://apt.convoypanel.com/convoy.asc -o /etc/apt/keyrings/convoy.asc
cat >/etc/apt/sources.list.d/convoy.sources <<'EOF'
Types: deb
URIs: https://apt.convoypanel.com
Suites: testing
Components: main
Signed-By: /etc/apt/keyrings/convoy.asc
EOF
apt update
apt install -y anchor
```

The `testing` suite has every release, prereleases included. `stable` has
nothing until Anchor has a stable release. The repository's signing key is
`9904 1AF0 5D59 8C0E FD8C  1734 7011 1B76 57E2 2048`, and `gpg --show-keys
/etc/apt/keyrings/convoy.asc` prints the one you downloaded. If `apt update`
reports `401 Unauthorized` for `enterprise.proxmox.com`, the node has no
Proxmox subscription. Anchor still installs.

Then enroll the node:

1. In the panel, open **Nodes** and select **Add node**. For a node that's
   already in the panel, such as one from 5.x, open its **Settings** and select
   **Install and enroll Anchor** instead.
2. Copy the enrollment command and run it on the node as root. It works once,
   and expires after 15 minutes.

The command creates a Proxmox API token for Anchor, starts Anchor and adds the
node to the panel. The panel, and any relay that serves the node's consoles,
has to reach port 2115 on the node, and the node has to reach the panel's
address. If the panel can't reach the node, the command lists the addresses it
tried and why each one failed.

Anchor updates arrive with the node's other packages. To update only Anchor,
run `apt update && apt install --only-upgrade anchor`. [Anchor's own
guide](https://github.com/ConvoyPanel/anchor/blob/main/docs/DEPLOYMENT.md)
covers its configuration and external relays.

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
be managed: see [Install Anchor on a node](#install-anchor-on-a-node).

Proxmox applies server firewall rules, policies and address filtering only
while its datacenter firewall is on, and a fresh Proxmox install has it off.
The panel checks each node every 15 minutes and asks for it on the node's page
and under Needs attention. It doesn't turn the firewall on by itself: Review
on that notice lists the changes, and Turn on makes them for every node in the
cluster.

#### Firewall on the node

Two things on a node are worth closing off:

- **Port 2115.** The agent listens on every address of the node. It has to be
  reachable from the panel, from external relays, and from the other nodes servers
  migrate to, and from nowhere else. On a node the panel reaches over a VPN, Anchor
  0.1.0-alpha.6 or later can listen on the VPN address alone: pass
  `--bind-address <address>` to `anchor enroll`, or set `bind_address` under
  `[agent]` in `/etc/anchor/anchor.toml` and restart Anchor. Don't edit
  `listen_addr` there, because the panel sets it. In other cases, and with an older
  Anchor, limit the port with a firewall.
- **The node's own services, from its guests.** A guest on a NAT or routed network
  uses the node as its gateway, so it can reach SSH, the Proxmox web UI on 8006,
  Anchor and anything else listening on the node, at any of the node's addresses.
  Server firewalls don't cover it, and the next section says how to block it.

##### Blocking access from guests

With Anchor 0.1.0-alpha.7 or later, Convoy does this. Networks made with Create NAT
network are blocked by default. For a bridge of your own, open the node's Network page
and pick Block access to the node in the bridge's menu. The page and the node's
overview say when guests can reach the node.

The block covers every TCP and UDP port of the node, on all of its addresses, and the
tailnet of a node with Tailscale. It also covers other tunnels, such as WireGuard and
ZeroTier, that a NAT rule on the node lets guests into by accident. To let them in on
purpose, add a rule that names the tunnel, such as `-o wg0 -j MASQUERADE`. Ping, DHCP, router advertisements and neighbor
discovery keep working, and so does the guests' internet access.

- **DNS.** A guest that has the node as its nameserver can't look up names behind the
  block. Convoy lists these servers and can give them the nameservers of their pool,
  the node or Settings first. A server uses them once it has restarted, and the block
  starts within 15 minutes of the last restart. Convoy only notices a restart
  from inside a server if that has the QEMU guest agent. On a node with Tailscale, lookups
  that guests send to 100.100.100.100 go to a public nameserver instead.
- **A bridge the node is managed through.** Anchor keeps the address the panel connects
  from open, and refuses to block the bridge that has the node's default route. Enter
  any other address you manage the node from in the dialog.
- **A bridge the cluster uses.** The cluster's other nodes keep their access. If the
  cluster uses the bridge for migrations, replication, Ceph or a storage this node
  serves, Anchor refuses the block unless it knows every other node's address there. It
  also refuses while it can't read the cluster's configuration in `/etc/pve`.

Guests on a network from Create NAT network can't reach each other either, unless you
tick Servers can reach each other. Proxmox keeps them apart on the bridge (Proxmox VE
8.3 or later), and Anchor on the way through the node.

On the node, the rules are in the nftables table `inet convoy_guest_networks`. With an
older Anchor, add a line for each guest network to the rules below.

##### Rules of your own

Rules in an nftables table of their own work whether or not the Proxmox firewall
is on, and Proxmox and Anchor leave them alone. Save this as
`/etc/convoy-node.nft`, with your own interfaces:

```
table inet convoy_node
delete table inet convoy_node
table inet convoy_node {
    chain input {
        type filter hook input priority filter - 10; policy accept;
        ct state established,related accept

        # Only with an older Anchor: guests can ping their gateway and use it
        # as one, and nothing more. One line per NAT or routed guest network.
        # iifname "vmbr1" meta l4proto { tcp, udp } drop

        # Anchor over the VPN only.
        iifname != { "lo", "tailscale0" } tcp dport 2115 drop
    }
}
```

The guest interface is the one that has the guests' gateway address in
`ip -br addr`: a bridge, a VLAN on one such as `vmbr1.10`, or the VNet of a NAT
network created in Convoy. Don't list a bridge the node itself is managed
through. If the panel reaches the node at its public address, replace the last
rule with one that names who may connect:

```
        iifname != "lo" ip saddr != { 203.0.113.10, 203.0.113.20 } tcp dport 2115 drop
```

Load it at boot with `/etc/systemd/system/convoy-node-firewall.service`:

```ini
[Unit]
Description=Firewall for Anchor and guest networks
Before=anchor.service

[Service]
Type=oneshot
RemainAfterExit=yes
ExecStart=/usr/sbin/nft -f /etc/convoy-node.nft
ExecStop=/usr/sbin/nft delete table inet convoy_node

[Install]
WantedBy=multi-user.target
```

Then run `systemctl daemon-reload && systemctl enable --now convoy-node-firewall`,
and use Test connection on the node's Settings page to check that the panel still
reaches it. After changing the rules, run `systemctl restart convoy-node-firewall`.
Guests that take DNS or DHCP from the node need UDP ports 53 and 67 accepted above
the drop.

#### Nodes on a VPN

To reach a node over a VPN such as Tailscale, set Address on its Settings page to the
node's **IP address** on the VPN, not to a name such as a MagicDNS one. A name can work
and then stop at the next reboot: Docker gives a container the DNS servers the
machine has when the container starts, and if that's before the VPN is up, the
container can't resolve the VPN's names until it's restarted. `convoy restart`
fixes it.

If you need the name, have Docker wait for the VPN. For Tailscale, save this as
`/etc/systemd/system/docker.service.d/tailscale.conf` on the panel's machine and run
`systemctl daemon-reload`:

```ini
[Unit]
After=tailscaled.service
Wants=tailscaled.service

[Service]
ExecStartPre=/usr/bin/tailscale wait
```

An older Tailscale has no `tailscale wait`, so update it first. Leave the agent address on the Connectivity card blank: it's for a proxy
in front of Anchor, and the panel then checks the certificate against public
certificate authorities instead of the cluster's.

#### Nodes that only have IPv6

Docker gives containers IPv4 alone unless told otherwise, so the panel can't reach a
node at an IPv6 address, even when its machine can. To turn IPv6 on for the panel's
network, save this as `/opt/convoy/compose.override.yml`, which upgrades leave alone:

```yaml
networks:
  default:
    enable_ipv6: true
```

Then run `convoy down` and `convoy up`, which create the network again. It needs
Docker Engine 27 or later, or a subnet of your own under `ipam`. The agent has to
listen on IPv6 too: pass `--bind-address <address>` to `anchor enroll`, or set
`bind_address` under `[agent]` in `/etc/anchor/anchor.toml` and restart Anchor.

#### Settings the agent gets from the panel

Nodes send the panel a heartbeat every minute, and the reply, signed with the
[panel key](#the-panel-key), carries their settings. Change a node's addresses or relay from the Connectivity card on its
page; the agent picks the change up on its next heartbeat.

Convoy is a control plane: almost every request spends its time waiting on the
Proxmox API rather than on PHP. The web tier is therefore configured for
predictability rather than raw throughput, and running more `web` replicas is
rarely the answer to a slow panel — check the hypervisors first.

## Using your own database and Redis

Convoy is developed on PostgreSQL 17 and Redis 8, the versions it bundles.
PostgreSQL 16 and Redis 7.0 have been tested too. The containers reach your
servers from Docker's network, so let `172.16.0.0/12` in (`listen_addresses` and
`pg_hba.conf` for PostgreSQL, `bind` for Redis). `localhost` in `.env` means the
container itself: use the host's own address for a server on the same machine.

To move an existing install, run `convoy backup` first, while `compose.yml` still
has the bundled database.

Point `DB_*` and `REDIS_*` at your own hosts in `/opt/convoy/.env`, then edit
`/opt/convoy/compose.yml` and delete:

- the `postgres` and `redis` services,
- the `depends_on:` block from `web`,
- the `postgres:` and `redis:` entries under `depends_on:` in `worker` and
  `scheduler` (leave `web:` there, so neither starts before the web container),
- the `postgres:` and `redis:` entries under `volumes:`.

Put a password with a `$` in it in single quotes (see
[configuration.md](configuration.md#values-with-a-)).

For an existing install, load the dump into the new, empty database before
starting the panel on it:

```bash
cd /opt/convoy
docker compose stop web worker scheduler
gunzip -c backups/convoy-<time>.sql.gz | psql -h <host> -U <user> -d <database>
```

An older PostgreSQL than 17 reports `unrecognized configuration parameter
"transaction_timeout"`, which does no harm. The queue and sessions in Redis don't
move: let running builds and backups finish first, and expect everyone to sign in
again.

Then apply it:

```bash
convoy up
```

The image is identical either way. Your edits to `compose.yml` survive upgrades.
When a release changes the file, `convoy upgrade` moves the relay's version in
yours and otherwise leaves it alone, and saves the new one as `compose.yml.new`.
Compare the two after each upgrade that says so, and bring over changes to `web`,
`worker`, `scheduler` and `relay`.

The bundled database's volumes stay. Once the panel works on the new one, delete
them with `docker volume rm convoy_postgres convoy_redis`.

With your own database, `convoy backup` saves only the panel's key and says so. Back
the database up with your provider's tooling. `convoy upgrade` doesn't make a backup
of it either, so make one before you upgrade.

## Backups

`convoy backup` writes a gzipped `pg_dump` to `/opt/convoy/backups`, and next
to it the [panel key](#the-panel-key) as `convoy-<time>.identity.key` (and
`convoy-<time>.identity.next.key` during a rotation). It is run automatically
before every upgrade. It is _not_ run on a schedule — put it in cron if you
want that:

```
0 3 * * * /usr/local/bin/convoy backup >/dev/null
```

Each dump is checked before `convoy backup` reports it, and one that was cut off is
deleted. The rest are kept until you delete them. To keep a month of them, add:

```
30 3 * * * find /opt/convoy/backups -maxdepth 1 -name 'convoy-*' -mtime +30 -delete
```

Copy three things to another machine, and keep them private:

- the dump, `convoy-<time>.sql.gz`;
- the key files next to it. A panel restored without its key creates a new one,
  and every node and relay then has to enroll again;
- `/opt/convoy/.env`. The dump holds values encrypted with its `APP_KEY`, such as
  node secrets, the SMTP password and single sign-on secrets, and nothing else
  can read them.

### Restoring a backup

```bash
convoy restore convoy-<time>.sql.gz
```

The command came after 6.0.0-alpha.8. If `convoy help` doesn't list it, follow [the
steps for older releases](https://github.com/ConvoyPanel/panel/blob/v6.0.0-alpha.8/docs/deployment.md#restoring-a-backup).

This replaces everything in the panel's database with the backup, from
`/opt/convoy/backups` or any path. The file is checked and loaded next to the
current database first. A damaged one, one made by a newer release, or one that
was made with another `APP_KEY` is refused, and nothing has changed then. The panel is
only offline while the databases change places. Everyone has to sign in again, and
queued jobs are dropped.

The database from before is kept. `convoy restore --undo` puts it back, and the
command prints how to delete it.

A dump restores into the release that made it or a newer one, which migrates it when
it starts. An older release can't use it, so `convoy restore` refuses that, with
`--undo` too. If you restored a backup to go back to an older release, `--undo` needs
the newer one again: first set `CONVOY_VERSION` to it, then run `convoy restore --undo`.

Restoring doesn't change any server on the nodes, so anything created or deleted since
the backup differs between the panel and Proxmox afterwards. The panel therefore starts
with changes to nodes paused. Everyone can sign in and look, but creating, starting,
stopping, deleting and moving servers is refused, and so is everything else that reaches
a node. The panel doesn't act by itself either: no backup schedules, no suspensions, no
port forwards.

Sign in to the admin area and open **Compare servers**. Within a minute or two of the
start it lists:

1. **Missing on the node**: servers whose VM was deleted after the backup, or whose VMID
   belongs to another VM now. **Delete** takes such a server out of Convoy and leaves
   the node alone. Its backups stay on their storage, but Convoy no longer lists them.
   If a VM with the server's UUID is somewhere else, the row says where and has
   **Import** too. That's its VM if the server was moved after the backup, but it can
   also be an old copy, so check it in Proxmox first. The import takes over the old
   server's addresses. Then delete the old server.
2. **Not in Convoy**: VMs created after the backup. **Import** makes a server of one.
   It comes back without its backups, port forwards and external ID, and its VM is
   changed only after the pause.
3. **Changes when you continue**: servers that run although they're suspended in the
   backup, which would be stopped, and servers that were being migrated when it was made.
   If the VM is only on the new node, the row says where and has **Import**.

Then press **Continue**. The panel sends the nodes the port forwards, firewall policies
and speed limits it has, and backup schedules run again.

Convoy doesn't give a new server an address that a VM outside Convoy has in its
cloud-init settings. It can't see an address that was only set inside the VM.

#### An older release

6.0.0-alpha.8 and older can't pause changes to nodes and have no Compare servers page.
If `CONVOY_VERSION` is set to one of them, `convoy restore` says so before it asks. The
panel then acts on the nodes as soon as it starts, with what the backup says: it runs
backup schedules and rewrites port forwards, for example. Before you restore, look in
Proxmox for servers that were created, deleted or moved since the backup.

#### With your own database

1. Stop the panel: `docker compose stop web worker scheduler`.
2. Restore the database with your provider's tooling, and run `redis-cli FLUSHDB` on
   your Redis.
3. Pause changes to nodes, with the time the backup was made:
   `docker compose run --rm --entrypoint php web artisan nodes:pause-changes --backup-time=2026-12-23T07:44:00Z`.
   6.0.0-alpha.8 and older don't have this command.
4. Start it with `convoy up`, then compare the servers.

#### On a new machine

1. Run the installer with the old panel's address, and with its release in
   `--version`.
2. Copy `APP_KEY` from the old `.env` into the new `/opt/convoy/.env`, along with
   any other setting you had changed. Leave `DB_PASSWORD` and
   `CONVOY_RELAY_TOKEN` as the installer wrote them.
3. Copy the dump and its key files into `/opt/convoy/backups`.
4. Run `convoy restore convoy-<time>.sql.gz`. It puts the panel's key back too, and
   has the bundled relay enroll again.

The panel refuses to start when `APP_KEY` isn't the one the database was encrypted
with. In that case, copy it from the old `.env`.

Volumes hold the database, Redis data, issued certificates and the contents of
`storage/`. `docker compose down` leaves all of them in place; `down -v` destroys
them.

## Troubleshooting

**The panel container will not start.** Its startup checks fail loudly and on
purpose. `convoy up` prints the problem: a missing `APP_KEY` or one that isn't the
database's, a database password that was changed only in `.env`, an `APP_URL` still
pointing at localhost, or a storage volume the container cannot write to.

**The panel says it can't reach its database or Redis.** `convoy ps` shows which one
isn't running, and `convoy logs postgres` or `convoy logs redis` why. The panel comes
back by itself once it runs. `/up` fails meanwhile, for an uptime monitor to ask.

**The panel is down after a reboot, or `convoy up` says a port is in use.** Another
service took port 80 or 443 before Docker started, often an apache2 or nginx that
came with another package. `convoy up` names it. Stop it and keep it from starting
at boot (`systemctl disable --now apache2`), then run `convoy up`.

**Everything looks fine but nothing happens when I act on a server.** The worker
is down. `convoy horizon` tells you; `convoy logs worker` tells you why.

**A server stays busy although nothing happens on its node.** Its background job
was lost, such as when Redis lost its data or the panel was restored from a
backup. A migration is undone after about 15 minutes, or at once with **Cancel
migration** on the server's page. One that was already deleting the old VM is
finished on the new node instead. A backup is followed again within 5 minutes.
For any other operation, give up on what has been running for more than an hour:

```bash
convoy artisan maintenance:prune-deployments --stuck-age=60
```

Convoy does this by itself after 24 hours (`DEPLOYMENT_STUCK_AGE`).

**Status indicators are stale.** The scheduler is down. `convoy logs
scheduler` should show `nodes:poll` and `anchors:poll` running each minute.

**A console won't open, or a node shows a failing path.** The node's
Connectivity card checks each connection between the panel, the node and
browsers, and says which one fails and why.

**Certificate errors.** ACME needs port 80 reachable from the internet and a
domain that resolves to this host. `convoy up` prints the reason the last attempt
failed, and `convoy logs web` has Caddy's own output.

**Nobody can sign in.** `convoy reset-access <email>` prints a new password. Add
`--disable-2fa` for a lost second factor.

### The disk is full

When the disk is full, Redis can't save and the panel stops answering. Needs attention
says so from 90%, and the `convoy` command warns below 2 GB.

1. See what takes the space: `df -h /`, `du -sh /opt/convoy/backups`, `docker system df`.
2. Make some. Old backups are the usual reason: copy them elsewhere and delete them.
   `docker image prune -a` deletes images nothing runs.
3. Run `convoy up`.

The full disk can cut off the end of Redis's file, and Redis then refuses to start.
`convoy up` sees that, cuts out only the damaged bytes and starts it again.
