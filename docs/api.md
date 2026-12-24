# API

> On the `main` branch, this page describes the next release. For the one you run
> (`convoy version`), open the page at its tag, such as
> [6.0.0-alpha.8](https://github.com/ConvoyPanel/panel/blob/v6.0.0-alpha.8/docs/api.md).

Everything the panel does goes through its JSON API, so it can be run without a browser. There are two APIs:

| | Application API | Client API |
| --- | --- | --- |
| Base path | `/api/application/v1` | `/api/client/v1` |
| For | Billing systems, provisioning, infrastructure as code | One user's own servers: a CLI, a customer's scripts |
| Token | Application token, owned by the panel | Personal access token, owned by a user |
| Created in | Admin → Tokens, or `php artisan tokens:create` | Account → API keys |
| Reference | `/api/docs` | `/api/docs/client` |

`v1` is the version, and part of every address. A request without it is refused with `api_version_missing`.

The application API is the admin area's own API, so anything an administrator can do in the panel, an application
token can do too, including the per-server operations from the client area (rebuilds, backups, firewall, credentials,
consoles). It serves those on the same paths as the client API, under `/api/application/v1/servers/{server}/...`.

[Write a billing module](billing-module.md) has a working example that creates, suspends, resizes and deletes servers.

## Reference

`/api/docs` and `/api/docs/client` are generated from the code, so they match the running panel. Any signed-in
account can read them. The OpenAPI documents behind them are at `/api/docs/application.json` and
`/api/docs/client.json`, which also take an API token of either kind:

```bash
curl https://panel.example.com/api/docs/application.json -H "Authorization: Bearer $CONVOY_TOKEN" > convoy.json
```

To publish the reference and the documents without signing in, set `API_DOCS_PUBLIC=true`.

On the panel's host, the same documents come from:

```bash
php artisan scramble:export --stdout > convoy.json
php artisan scramble:export --api=client --stdout > convoy-client.json
```

In the container install, run them as `convoy artisan scramble:export ...`.

The panel builds the reference when it's requested, which takes a few seconds. Run `php artisan scramble:cache`
after an upgrade to build it once ahead of time.

A few endpoints only work in a signed-in browser, such as the ones that create application tokens. They answer a token
with 403, and the reference leaves them out.

## Authentication

Send the token as a bearer token:

```bash
curl https://panel.example.com/api/application/v1/servers \
  -H "Authorization: Bearer $CONVOY_TOKEN" \
  -H "Accept: application/json"
```

Send a body as JSON, with `Content-Type: application/json`. Anything else is refused with 415, except uploads, which say
in the reference what they take.

### Your first token

The panel only creates tokens for a signed-in administrator who has confirmed their identity. To get one without the
panel, for example when a provisioning tool sets up a new install, run this on the host:

```bash
php artisan tokens:create --name=terraform --plain
```

`--plain` prints only the token, so it can be captured: `TOKEN=$(php artisan tokens:create --name=ci --plain)`. In the
container install, run it as `convoy artisan tokens:create ...`.

| Option | |
| --- | --- |
| `--name` | Required. What the token is called in the panel. |
| `--ability` | An ability such as `servers:write`. Repeat for more. Leave it out for full access. |
| `--allow` | An IP address or CIDR the token can be used from. Repeat for more. Leave it out to allow any address. |
| `--expires` | A date, or a relative time such as `+90 days`. Leave it out for a token that never expires. |

`php artisan tokens:revoke terraform` revokes a token by its name. When several have the name, it lists them, and
`--id=12` chooses one.

### Abilities

A token can be limited to some resources, each with `read` or `write`: `servers:read`, `servers:write`, `servers:*`,
or `*` for everything. `write` includes `read`. The resource is the first part of the path after the API's base path,
so `servers:write` covers `/api/application/v1/servers/{server}/backups`.

Some requests act on another resource too, and take its ability as well: deleting a node with its servers, or a storage
with its backups, takes `servers:write`. Some answers leave out what belongs to a resource the token can't read. The
reference says where.

An application token without full access can give out an admin role, or change, suspend, delete, invite or sign in
as an account that holds one, only when its abilities cover everything the role can do. For each permission in the
role, it needs `write` on every resource the permission covers, or `read` for a read permission: `nodes.manage` takes
`nodes:write`, `storages:write` and `clusters:write`. Only a token with full access can make a Superadmin, act on a
Superadmin's account, give out a role with `tokens.manage`, or create and edit roles.

A module that sells servers needs `servers:*` and `users:*`. To offer a choice of presets, images or locations in your
order form, add `server-presets:read`, `image-groups:read` and `nodes:read` (for `GET /nodes/tags`).

A personal access token's only resource is `servers`. Any personal access token can call `GET /api/client/v1/user`, to
look up who it belongs to.

### Expiry

Both kinds of token can be given an expiry (`expires_at` when you create one). Once it passes, the token is refused with
401, and it's deleted a day later.

### Restricting a token to your servers

An application token can be limited to the IP addresses it's used from (`allowed_networks`, or `--allow` on the
command line). A request from anywhere else is refused with 403 and the code `token_ip_not_allowed`. `0.0.0.0/0` and
`::/0` aren't accepted: leave the list empty to allow every address.

### When the admin who created it leaves

An application token acts as the panel, not as the admin who created it. While that admin is suspended, or their role
no longer has `tokens.manage`, the token is refused with 403 and the code `token_creator_blocked`. It works again if
they get the access back. Deleting an admin who could still manage tokens keeps their tokens. Deleting one who couldn't
deletes them too. A token created on the command line belongs to nobody, so none of this applies to it.

### Identity confirmation

Creating, changing or revoking an application token in the panel asks you to confirm who you are first. Rebuilding a
server and setting its password ask the same of the user, but tokens skip those, because creating one already
required it.

### Seeing what a token did

The audit log names the token behind every change made over the API. Application tokens all act as `System`, so the
token's name is what tells one integration's changes from another's. Entries carry it as `token: { id, name }`, and
`GET /api/application/v1/audit-logs?filter[api_token_id]=<id>` lists everything one token did. Revoking a token keeps its
name on the entries but sets `id` to null.

## Rate limits

Each token can make 240 requests a minute, counted per token across both APIs. Responses carry `X-RateLimit-Limit`
and `X-RateLimit-Remaining`, and a request over the limit gets 429 with `Retry-After`.

An application token restricted to an IP allowlist has no limit. Set `API_RATE_LIMIT` to change the limit, or `0` to
turn it off. The panel's own browser session isn't limited.

A server can have two backups in ten minutes, whoever asks for them, an application token included. One more is refused
with 429, the code `backup_rate_limited` and a `Retry-After`. Scheduled backups count, but are never refused for it.
`BACKUP_THROTTLE_LIMIT` and `BACKUP_THROTTLE_PERIOD` change the limit.

## Lists

Every answer has its content under `data`, and every name in it is in `snake_case`. A long list comes in pages, with
`pagination` beside it:

```json
{
  "data": [],
  "pagination": { "total": 132, "count": 50, "per_page": 50, "current_page": 1, "total_pages": 3 }
}
```

`page` starts at 1. `per_page` is 50 unless you send it, and 100 at most. A list that is always short, such as a
server's addresses, comes whole. What isn't part of the list itself is under `meta`, such as the room a server's
backups take.

- **Filters** are `filter[<name>]=<value>`. The reference lists each endpoint's. `filter[name]` and other text filters
  find entries that contain the value, while `filter[external_id]`, `filter[email]` and IDs have to match exactly.
  `filter[*]` searches several fields at once: for servers, the name, hostname, IP addresses, UUID, VMID and the owner's
  name and email.
- **Several values** are separated by commas, as in `filter[id]=4,7`, for the panel's IDs, tags and states. In a name, an
  email address or an external ID, a comma is part of the value. To look up several external IDs at once, repeat
  `filter[external_id][]=<value>`.
- **Sorting** is `sort=name`, or `sort=-name` for the reverse. The reference lists each endpoint's.

A filter without a value is refused, and so is one with a value it can't have, such as `filter[user_id]=abc`, and a filter
or sort the endpoint doesn't have. So a misspelled filter never returns the whole list, and an empty list means that
nothing matches. Lists that come in pages refuse any other parameter they don't know, too.

## Units

- Sizes (`limits.memory`, `limits.disk`, `limits.bandwidth`, `bandwidth_usage` and so on) are in bytes. 1 GiB is
  `1073741824`.
- A disk's size is a whole number of GiB.
- `cpu` is a number of cores, and `speed_limit` is in bytes a second.
- What a server may use has the same names everywhere, under `limits`: when you create a server, change its plan, save a
  preset or read a server.
- `-1` is no limit for traffic and backups. `speed_limit` is `null` for no limit.
- A backup's `size` is that of its archive, which is compressed and leaves out empty space. On a Proxmox Backup Server
  it's the size of the server's disks, and `added_size` is what the backup added, which counts toward the limit instead.
  `added_size` is `null` on other storages, and when Proxmox didn't say. Then `size` counts.
- Times are ISO 8601 in UTC, such as `2026-11-21T12:00:00+00:00`.

## Retrying writes safely

Send an `Idempotency-Key` header with any write, using a value that's unique to that operation, such as your order ID
or a UUID. If the response gets lost and you send the same request again with the same key, the panel returns the first
response instead of doing the work twice. Replayed responses have `Idempotent-Replayed: true`.

- Keys are kept for 24 hours (`API_IDEMPOTENCY_TTL_HOURS`) and are separate for each token.
- Only successful responses are kept. If the first request failed validation, fix it and send it again with the same
  key.
- Reusing a key for a different request (another path or body) returns 422 with the code `idempotency_key_reused`.
- If the first request is still running, a retry gets 409 with the code `idempotency_key_in_progress`. Wait for the
  time in `Retry-After`, then try again.
- A kept response isn't checked against what happened since. If you create a server for order 42, delete it, and create
  it again with the same key within 24 hours, you get the deleted server back. Use a new key for each attempt that is
  meant to do the work again, such as `order-42-create-2`.
- Sign-in links are never replayed, because each works once.

## External IDs

Servers and users take an `external_id`, a string of up to 191 characters that holds the ID your own system uses for
them. It's unique, so a retried create that already succeeded fails validation instead of creating a duplicate. Look
records up by it with `GET /api/application/v1/servers?filter[external_id]=...` or
`GET /api/application/v1/users?filter[external_id]=...`. Customers can't see a server's external ID.

## Server tags

Tags let a policy cover particular servers instead of whole nodes. Send `tags` when you create or update a server, such
as `["nomail", "managed"]`. An update replaces the whole list. A tag holds lowercase letters, digits and hyphens, up
to 63 characters, and capital letters are saved as lowercase. Customers can't see a server's tags.

- `PATCH /api/application/v1/servers/tags` changes several servers at once, and leaves their other tags alone:
  `{"servers": ["<uuid>", "<uuid>"], "add": ["nomail"], "remove": ["trial"]}`.
- `GET /api/application/v1/servers/tags` lists the tags in use, with how many servers have each.
- `GET /api/application/v1/servers?filter[tags]=nomail,managed` returns the servers that have every tag in the list.

A firewall or backup policy covers all nodes, tagged nodes (`node_tags`) or tagged servers (`server_tags`). It covers the
servers or nodes that have every tag in its list, and can't set both lists. To create one, send `applies_to_all_nodes`
too: `true` for all nodes, or `false` with one of the lists. When a server's tags change, its firewall rules are updated
in the background.

Firewall policies are checked in the order `GET /api/application/v1/firewall-policies` lists them: tagged servers, then
tagged nodes, then all nodes, and the oldest first within each. The first rule that matches a connection decides, and
the customer's own rules come after all of them. So a policy for a few tagged servers can allow what a policy for all
nodes blocks.

For example, to block outbound mail for some servers, create a policy that customers can't turn off, then give each of
those servers the tag:

```json
{
  "name": "No outbound mail",
  "applies_to_all_nodes": false,
  "server_tags": ["nomail"],
  "clients_can_disable": false,
  "rules": [{ "direction": "out", "action": "DROP", "protocol": "tcp", "destination_port": "25,465,587" }]
}
```

`unapplied_nodes` on a policy lists the nodes that don't have its latest version, with what Proxmox answered as `error`,
or `null` when the node didn't answer. The panel tries again when the node is back and every 15 minutes.

The panel copies the tags to the VM in Proxmox and keeps any tags added there by hand, until a rebuild replaces the VM.
It doesn't read tags back from Proxmox.

## Creating servers

`POST /api/application/v1/servers` can choose where a server goes for you:

- **`node_tags`** instead of `node_id`, such as `["fra"]`. The panel looks at the nodes that have every tag in the
  list, or every node if the list is empty. It picks the one with the most free memory that has room for the server's
  CPU and memory, a storage with room for the disk, and a network with enough free addresses. If no node fits, the
  error is on `node_tags` and says what each node is missing. `GET /api/application/v1/nodes/tags` lists the tags in use.
- **`node_id` alone.** If you leave out `storage_id` or `limits.network_interface_id`, the panel picks them on that
  node.
- **`limits.vlan_tag`.** Left out, the server goes on the bridge's own network (untagged, or its default VLAN). If
  that has too few free addresses and only one VLAN has enough, it goes on that VLAN. If several have enough, the
  request fails with an error on `limits.vlan_tag` that lists them, and you choose one. To keep a server on the
  bridge's own network, send `null` along with `limits.network_interface_id`.
- **`GET /servers/placement`** answers with where a server would go, before you create it. It takes `node_id` or
  `node_tags`, and `cpu`, `memory`, `disk`, `addresses_ipv4_count` and `addresses_ipv6_count` in the same units, and
  lists the node's networks with their free addresses.
- **`server_preset_uuid`.** Fills in everything a saved preset holds, the server's `tags` too. Anything you also send
  overrides the preset. A preset places a server on one node (`settings.node_id`) or by tag (`settings.node_tags`,
  where an empty list is any node). A `node_id` in the request overrides either. Presets are edited with
  `PUT /api/application/v1/server-presets/{uuid}`, which keeps the uuid. Its `settings` have the names and units of this
  request.

`ssh_keys` takes a list of public keys, which are installed with the OS. When you send keys, `account_password` is
optional. Rebuilds (`POST /servers/{server}/settings/reinstall`) take `ssh_keys` too. Leave it out of a rebuild to keep
the keys the server has, or send an empty list to clear them.

The password and the keys go to the account the image sets, which is `effective_hardware.ciuser` on the image, or
Administrator on Windows. An image that sets none gives them to its distribution's default user, such as `debian`. On a
built server, `username` in `GET /servers/{server}/settings/auth` is that account.

`address` on a server is where people reach it: an IP address, or an address and a port for a server behind its node's
address. `addresses` lists them all, the first one the same as `address`. `kind` is `public`, `private`, or `forward`
for a forwarded port, where `port` is the server's own.

A create returns once the server is saved. The OS installs in the background. To follow it, poll
`GET /api/application/v1/servers/{server}/deployment`, or subscribe a webhook to `server.ready` and
`server.install_failed`.

## Following an installation

`GET /api/application/v1/servers/{server}/deployment` returns the server's latest installation, rebuild or restore. Its
`status` starts as `pending` or `running` and ends as `completed` or `failed`. It answers 204 with no body when nothing
was ever installed, such as on a server that waits for its owner to choose an image.

A restore names its backup in `backup_name`. One asked for with `shut_down` also shuts the server down and starts it
again. If the server doesn't shut down within five minutes, the restore fails with `still_running` and nothing is
changed. If only the start at the end fails, the restore is `completed` and its `start-vm` step `failed`.

The server's own `lifecycle` says whether it can be used:

| `lifecycle` | |
| --- | --- |
| `ready` | It can be used. |
| `deferred_os_selection` | Its owner still has to choose an image. |
| `installing`, `restoring_backup`, `migrating`, `deleting` | Work is in progress. |
| `install_failed`, `deletion_failed` | An administrator has to look at it. A rebuild (`POST /servers/{server}/settings/reinstall`) installs again, and `DELETE /servers/{server}` tries the deletion again. |
| `migration_failed` | The server still works, unless the migration failed on its new node. [Failed migrations](#failed-migrations) says what to do then. |

After a failed installation, `POST /servers/{server}/retry-installation` lets the owner choose an image again. It doesn't
install anything itself, because the panel doesn't keep the password: the server goes back to `deferred_os_selection`.
For a server whose installation didn't fail it answers 409 with `no_failed_installation`.

A suspended server keeps its `lifecycle` and has `suspended_at` set.

`power_state` on a server is the last one the panel saw, up to a minute ago. After a power command or a suspension it
follows within a few seconds. `GET /servers/{server}/state` asks the node, and is the one to use for a paused server,
whose `power_state` can still say `running`.

## Changing a server

- **Plan:** `PATCH /servers/{server}/settings/build` takes `limits` with the names and units of a create: `cpu`,
  `memory`, `disk`, `bandwidth`, `speed_limit`, and `count` and `size` in `backups`. Send only what changes. With
  `server_preset_uuid`, a preset fills in those of them that you leave out, and the rest of the preset is ignored. CPU
  and memory apply when the server next starts, and `pending_changes` of the server lists what still waits for that. The
  disk can only grow: for a smaller plan, send `limits.disk` with the size the server has. While the server is installing
  this is refused with `server_busy`, and so are CPU, memory, disk and network while it's restored or moved.
- **Name, hostname, owner, external ID and tags:** `PATCH /servers/{server}`.
- **Password:** `PUT /servers/{server}/settings/auth` with `{"type": "password", "password": "..."}`. It needs at least
  8 characters from a US keyboard, with an uppercase letter, a lowercase letter, a number and a symbol. `is_applied` in
  the answer says whether the server already has it. A running server gets it at once if its guest agent answers. If
  not, it applies when the server next starts, and `pending_changes` has `password` until then.
- **Rebuild:** `POST /servers/{server}/settings/reinstall` erases every disk of the server, extra disks included, and
  installs an image. It answers 202 with the disks in `erased_disks`. `GET` on the same path lists them beforehand:

  ```json
  {
    "data": {
      "erased_disks": [
        { "size": 10737418240, "is_primary": true },
        { "size": 21474836480, "is_primary": false }
      ]
    }
  }
  ```

  The old system keeps running until the node has the image. Until then `is_cancelable` is `true` in
  `GET /servers/{server}/deployment`, and `DELETE` on the same path cancels the rebuild. The server is `ready` again and
  keeps its old system. The rebuild ends as `failed`, with `canceled` as the `error_code` of its step.

## Failed migrations

A migration that fails before the server is on its new node is undone, and the server goes on where it was. After that
there is no way back, so Convoy finishes the migration on the new node. While that node doesn't answer it keeps trying
for an hour, and the server stays `migrating`. Then the server is `migration_failed`, and `is_resumable` is `true` in
`GET /servers/{server}/deployment`.

- **Going on:** `POST /servers/{server}/migration/resume` tries the steps that are left again. It answers with the
  migration, which `GET /servers/{server}/deployment` follows from there. A server with nothing left to try is refused
  with `nothing_to_resume`.
- **Starting:** While `is_network_pending` is `true`, the VM still has the network settings of the old node. Anything
  that would start it is refused with `network_pending`: power commands, lifting a suspension, and another migration. The
  VM doesn't start with its node either. This ends once Convoy has written the new settings.
- **Dismissing:** `DELETE /servers/{server}/migration/failure` makes the server `ready`. That changes nothing about its
  network: while `is_network_pending` is `true` it still can't start, and the migration can still be resumed. When Convoy
  couldn't switch the server over to its new node at all, `is_switch_pending` is `true`. The server can't start then
  either, and dismissing and restoring a backup are refused with `migration_unfinished`.
- **Deleting:** `DELETE /servers/{server}` also deletes the VM and the exports that a migration left on another node. The
  deletion doesn't wait for a node that is away: Convoy tries again for a day, and leaves the VM alone after that. A
  server whose `is_switch_pending` is `true` has its only VM there, so it ends as `deletion_failed` then. Send the
  deletion again once the node is back.
- **A VM left on another node that is running** may be in use, so Convoy doesn't stop or delete it. The server ends as
  `deletion_failed`, and the deployment's error names the node and the VMID. Import that VM or stop it in Proxmox, then
  send the deletion again.

## Power commands

`POST /servers/{server}/power` answers once Proxmox has taken the command. `GET /servers/{server}/state` follows it:
`pending_power_action` while it runs, with its `waited_seconds`, then `last_power_action` for 30 seconds.

A command is refused with `server_busy` while the server is installing, restored, moved or deleted, and with
`server_locked` while a backup runs. Try both again when that has finished. A server that's off can be started during
its backup. While a backup is restored, `kill` is accepted. After a failed installation only `shutdown` and `kill` are.
A server whose migration failed before its network was written can't be started either, see
[Failed migrations](#failed-migrations).

The next command is accepted once the one before has ended. Until then it's refused with `power_action_in_progress`, so
send it again after a second.

`shutdown` and `restart` ask the operating system and give it five minutes. Meanwhile every other command is refused,
except the two that cut the power: `kill` turns the server off, and `reset` turns it off and starts it again. Changes to
the virtual machine, such as its boot order, are refused with `server_locked`.

`suspend` pauses the server and keeps its memory, and `resume` lets it go on. `GET /servers/{server}/state` says `paused`
in between. It also does when Proxmox paused the server itself, because a storage its disks are on is full. Free some
space there before you send `resume`, which answers `server_paused` when the server pauses again at once.
`shutdown` and `restart` are refused with that code while a server is paused, and `kill` turns it off.

If a command fails, `last_power_action` has `ok: false`, and its `error_reason` says why.

After five minutes `last_power_action` has `ok: false` and `timed_out: true`, and the server may still be running. Nothing
is forced. A server that was told to restart is started again if it shuts down within the next hour, unless another
power command was sent.

### Changes that wait for a restart

`pending_changes` of a server lists what was changed while it ran and only counts after a restart, each with `change` and
`changed_at`. `change` is `password`, `ssh_keys`, `hostname`, `nameservers`, `addresses`, `memory`, `cpu`, `boot_order` or
`hardware`. A restart from inside the server counts for the first five. The list is empty again within five minutes of the
restart, or right after it while somebody has the server open in the panel.

## Suspending and deleting servers

`POST /servers/{server}/settings/suspend` stops the server and keeps its owner out of it. `.../unsuspend` lifts that, and
starts the server if it was running before. Both can be sent again without harm. If the node can't be reached, the call
fails and the server stays as it was, so send it again later. To suspend a customer with all their servers, use
`POST /users/{user}/suspend`, which takes a `reason` too.

Both fields of a suspension are optional. `reason` is shown to the owner and to your admins, such as "Invoice 1042 is
unpaid." With `"send_email": true` the owner also gets an email with it. No email is sent otherwise.

`DELETE /servers/{server}` deletes the virtual machine and its disks in the background. The server's `lifecycle` is
`deleting` until then, and afterward the server answers 404. If the deletion fails, it's `deletion_failed`. A server that
is being installed can be deleted, which ends the installation. One that is being restored or moved can't, and answers
`server_busy`. A user can only be deleted once they have no servers.

## Bandwidth

A server's usage counts what it sent and received since its reset day, `bandwidth_reset_day`. On that day the month's
total is kept and the usage starts over. All numbers are in bytes, and a `limit` of -1 is unlimited.

- `GET /servers/bandwidth` lists every server with its external ID, what it used so far this month (`current`) and in
  the last month that ended (`previous`). One call a day is enough to bill for traffic.
- `GET /servers/{server}/bandwidth` has one server's `current` month and its `past` ones. Months are kept for two years,
  and deleted with the server. `server.deleted` still carries the last one.
- The `bandwidth.reset` [webhook](#webhooks) has the total as soon as a month ends.

```json
{
  "id": 12, "uuid": "…", "external_id": "service-42", "name": "web-1", "user_id": 7,
  "current": { "usage": 81604378624, "limit": 1099511627776, "from": "2026-12-14T00:05:01+00:00", "to": "2027-01-14T00:00:00+00:00" },
  "previous": { "usage": 912680550400, "limit": 1099511627776, "from": "2026-11-14T00:05:00+00:00", "to": "2026-12-14T00:05:01+00:00" }
}
```

A server's first month starts when it's created, and one whose reset day was changed can be shorter or longer. `from`
and `to` say what a total covers. The client API has `GET /servers/{server}/bandwidth` too, for a customer's own servers.

In a server's own data, `bandwidth_resets_at` is when its quota starts over, and `effective_overage_penalty` is what happens
at the limit: `throttle` with a `rate` in bytes a second, or `disconnect`.

Convoy emails the owner when a server has used 80% of its bandwidth and when it has used all of it, once each until the
quota starts over. If your own system sends these emails, turn them off under **Settings > Bandwidth**.

## Signing a customer in

`POST /users/{user}/generate-sso-token` returns a `link` that signs the user in. Send their browser to it. It works once,
within a minute ([`SSO_LINK_TTL`](configuration.md#sso-deep-links-optional)), so create one for each click. `redirect` is
the page it opens, such as `{"redirect": "/servers/<uuid>"}`, and has to be a path on the panel.

A link that was used, has expired or isn't valid leads to the sign-in page, which says so. If the user is already signed
in to the same account in that browser, it opens the page anyway.

The customer is signed in as themselves. "Sign in as" in the admin area is different: the audit log says which staff
member was in the account, in `actor`, and whose it was, in `acted_as`.

## Webhooks

A webhook is a URL the panel POSTs events to. Create webhooks under Admin → Webhooks, or with
`POST /api/application/v1/webhooks`.

### Events

These are the ones an integration usually needs. Each carries the server and its owner with their external IDs:

| Event | Sent when | Also carries |
| --- | --- | --- |
| `server.created` | A server exists in the panel. Its install starts next. | |
| `server.ready` | An install, rebuild or import finished. | `deployment` |
| `server.install_failed` | An install, rebuild or import failed. | `deployment` |
| `server.reinstall_canceled` | A rebuild was canceled while it downloaded its image. The server is what it was before. | `deployment` |
| `server.updated` | Its name, hostname, owner, external ID, tags or limits changed. | `changed`, a list of fields such as `limits.memory` |
| `server.addresses_changed` | A move changed its addresses or public ports. | `addresses`, `ports` |
| `server.suspended` | It was suspended, alone or with its owner's account. | `reason`, or `null` without one |
| `server.unsuspended` | Its suspension was lifted. | |
| `server.moved` | It runs on another node now, after a migration or because Proxmox moved it. | `node` |
| `server.move_failed` | A migration failed. | `node`, the one it's on, and `deployment` |
| `server.deleted` | It was deleted from the panel. | `bandwidth`, what it used since its last reset |
| `server.delete_failed` | Its deletion failed, and it still exists. | `deployment` |
| `bandwidth.warning` | It used 80% of its bandwidth. Once per month. | `bandwidth`, this month so far, and `penalty`, what happens at the limit |
| `bandwidth.exceeded` | It used all of its bandwidth. Once per month. | The same |
| `bandwidth.reset` | Its month ended and its usage starts over. | `bandwidth`, with the month's total |
| `backup.completed` | A backup finished. | `backup` |
| `backup.failed` | A backup failed, or a scheduled one couldn't start. | `backup` |
| `backup.restored` | A backup was restored. | `backup`, `deployment` |
| `backup.restore_failed` | A backup couldn't be restored. | `backup`, `deployment` |
| `node.unreachable` | A node stopped answering. | `node`, `code` and `message`, no server or owner |
| `node.recovered` | It answers again. | `node`, no server or owner |

A webhook can also subscribe to everything the audit log records, under its audit name: `admin.server.created`,
`server.backup.created`, `auth.login.succeeded` and so on. `GET /api/application/v1/webhooks/events` lists every event.

A subscription can be a pattern ending in `*`: `server.*`, `admin.user.*`, or `*` for everything. A pattern can match
two events for the same thing. `*` sends both `server.created` and `admin.server.created`, for example, so handle one of
them.

`server.installation.completed`, `server.installation.failed`, `server.migration.completed`, `server.migration.failed`,
`server.backup.completed` and `server.backup.failed` are the earlier names of `server.ready`, `server.install_failed`,
`server.moved`, `server.move_failed`, `backup.completed` and `backup.failed`. They're still sent, without the owner.

### Payload

```json
{
  "id": "019aa665-f500-7c3e-9d55-0f3c2b1a7e21",
  "event": "server.ready",
  "occurred_at": "2026-11-21T12:00:00.125+00:00",
  "data": {
    "server": { "id": 12, "uuid": "…", "external_id": "whmcs-42", "name": "web-1", "lifecycle": "ready", "…": "…" },
    "user": { "id": 7, "uuid": "…", "external_id": "client-9", "name": "Wanda Weber", "email": "wanda@example.com" },
    "deployment": {
      "id": 31, "type": "install", "status": "completed",
      "failed_step": null, "error_code": null, "error_message": null
    }
  }
}
```

After a failure, `failed_step`, `error_code` and `error_message` say what went wrong, as in
`GET /servers/{server}/deployment`, and `server.lifecycle` what the server is now. A rebuild that fails before it deletes
the old system leaves the server `ready`. A migration that was canceled has `canceled` as its `error_code`. A `backup`
that failed has its own `error_code` and `error_message`.

For an audit event, `data` is the audit entry, shaped as `GET /api/application/v1/audit-logs` returns it, including the
token that made the change. An entry about a server also has the `server` and `user` above, and one about an account the
`user`. `id` is the delivery's ID. It stays the same when a delivery is retried or sent again, so
use it to ignore duplicates.

### Verifying a delivery

Every delivery is signed with the webhook's secret, which you get once, when you create the webhook or rotate its
secret. The headers are:

| Header | |
| --- | --- |
| `Convoy-Event` | The event name. |
| `Convoy-Delivery` | The delivery ID, the same as `id` in the body. |
| `Convoy-Signature` | `t=<unix time>,v1=<signature>`, with a second `v1` for 24 hours after the secret is rotated |

The signature is the hex HMAC-SHA256 of `<t>.<raw request body>`, keyed with the secret. To check a delivery,
compute it over the body exactly as you received it, compare it with each `v1` in constant time, and reject
deliveries whose `t` is more than a few minutes away from your clock.

```php
$header = $_SERVER['HTTP_CONVOY_SIGNATURE'] ?? '';
$body = file_get_contents('php://input');

$t = preg_match('/^t=(\d+)/', $header, $match) ? (int) $match[1] : 0;
preg_match_all('/v1=([0-9a-f]{64})/', $header, $signatures);
$expected = hash_hmac('sha256', $t.'.'.$body, $secret);

$valid = abs(time() - $t) < 300
    && array_filter($signatures[1], fn ($signature) => hash_equals($expected, $signature)) !== [];
```

To rotate a secret without missing a delivery, rotate it and give the new one to your endpoint within 24 hours. Until
then every delivery is signed with both.

### Where a webhook can point

The URL has to lead to a public address. A private, loopback, link-local or Tailscale one is refused when you save the
webhook, and again at every delivery, unless the panel's operator lists it in
[`OUTBOUND_ALLOWED_HOSTS`](configuration.md#private-destinations-for-webhooks-and-iso-links). Redirects aren't followed:
use the final URL.

Use https. Over plain http anyone between the panel and your endpoint can read the deliveries, and audit events include
the IP address and browser of whoever made the change. A password in the URL (`https://user:password@example.com/`) is
sent as basic authentication and is never shown again.

### Retries

A delivery counts as successful when your endpoint answers with a 2xx within 10 seconds. Otherwise the panel tries
again 10 seconds, 1 minute, 5 minutes, 30 minutes and 2 hours later, then marks the delivery failed. If your endpoint
answers with a `Retry-After` header, the panel waits at least that long, up to a day. Each delivery shows how many
attempts it took, the last response and, in `next_attempt_at`, when it's tried again. To send one again at once, use
`POST /api/application/v1/webhooks/{webhook}/deliveries/{delivery}/redeliver`. Disabling a webhook also stops the retries
that are waiting.

The panel sends at most two deliveries to a webhook at the same time, and doesn't keep them in order. If the order
matters, go by `occurred_at`, which has milliseconds, and by `id` for two of the same time. After three failed attempts
in a row, the webhook's `failing_since` is set and the dashboard says so. The panel never disables a webhook itself.

To check that your endpoint works, send a `webhook.ping` with `POST /api/application/v1/webhooks/{webhook}/test`.
Deliveries are kept for 30 days.

## Errors

Errors are JSON with a `message`, for people, and a `code`, for programs. The message can change between releases; the
code stays the same. Validation errors (422) add `errors`, keyed by field. A few have `details`, such as whose virtual
machine is in a backup:

```json
{
  "message": "The external_id has already been taken.",
  "code": "validation_failed",
  "errors": { "external_id": ["The external_id has already been taken."] }
}
```

These are the ones most requests can get. The [reference](#reference) lists all of them.

| Status | `code` | |
| --- | --- | --- |
| 400 | `invalid_json` | The body isn't valid JSON. |
| 401 | `unauthenticated` | The token is missing, revoked or expired. |
| 403 | `application_token_required` | The application API got a personal access token. |
| 403 | `token_ip_not_allowed` | The token can't be used from this address. |
| 403 | `token_creator_blocked` | The administrator who created the token lost their access. |
| 403 | `token_ability_missing` | The token doesn't have the ability for this endpoint. |
| 404 | `not_found` | There's no such record. |
| 404 | `api_version_missing` | The address has no `/v1`. The message has the new address. |
| 409 | `server_locked` | Another task on the node has the server, such as a backup or a shutdown. Try again when it finishes. |
| 409 | `guest_missing` | The server has no virtual machine: no image was chosen for it, it isn't created yet, or it was deleted in Proxmox. In the last case, `guest_locations` in `GET /servers/{server}` of the application API lists the ones with its UUID elsewhere. |
| 409 | `guest_not_recognized` | The virtual machine with the server's VMID may be another one's. An administrator has to settle it. |
| 409 | `server_suspended` | The server is suspended. |
| 409 | `power_action_in_progress` | The last power command is still running. See [Power commands](#power-commands). |
| 409 | `conflict` | Another request changed the same thing at the same time. Try again. |
| 409 | `idempotency_key_in_progress` | The first request with this key is still running. Try again after `Retry-After`. |
| 409 | `server_busy` | The server is being installed, restored, moved or deleted. Try again when that has finished. Also after an installation or a deletion that failed, which its `lifecycle` says. |
| 415 | `unsupported_media_type` | The body isn't sent as JSON. |
| 422 | `validation_failed` | A field isn't valid. `errors` has a message for each. |
| 422 | `unknown_parameter` | The request has a field, sort or filter this endpoint doesn't take. `errors` names it. |
| 422 | `idempotency_key_reused` | The key was used for a different request. |
| 429 | `too_many_requests` | Try again after `Retry-After`. |
| 429 | `backup_rate_limited` | The server had two backups in the last 10 minutes. See [Rate limits](#rate-limits). |
| 502 | `node_error` | Proxmox refused what the panel asked for. |
| 503 | `node_unreachable` | The node didn't answer. Try again later. |
| 503 | `server_build_not_saved` | The node didn't take the server's new limits, such as a larger disk during a backup. Nothing changed. Try again later. |

Unknown fields and parameters are only refused for requests with a token.

Try 429, 502, 503 and the 409s above that say so again, waiting longer each time. Send the same `Idempotency-Key`, so a
request that did go through isn't done twice.
