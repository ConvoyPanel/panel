# API

Everything the panel does goes through its JSON API, so it can be run without a browser. There are two APIs:

| | Application API | Client API |
| --- | --- | --- |
| Base path | `/api/application` | `/api/client` |
| For | Billing systems, provisioning, infrastructure as code | One user's own servers: a CLI, a customer's scripts |
| Token | Application token, owned by the panel | Personal access token, owned by a user |
| Created in | Admin → Tokens, or `php artisan tokens:create` | Account → API keys |
| Reference | `/api/docs` | `/api/docs/client` |

The application API is the admin area's own API, so anything an administrator can do in the panel, an application
token can do too, including the per-server operations from the client area (rebuilds, backups, firewall, credentials,
consoles). It serves those on the same paths as the client API, under `/api/application/servers/{server}/...`.

## Reference

`/api/docs` and `/api/docs/client` are generated from the code, so they match the running panel. Any signed-in
account can read them. To publish them without signing in, set `API_DOCS_PUBLIC=true`.

The raw OpenAPI documents are at `/api/docs/application.json` and `/api/docs/client.json`. To write them to a file
instead:

```bash
php artisan scramble:export
php artisan scramble:export --api=client
```

The panel builds the reference when it's requested, which takes a few seconds. Run `php artisan scramble:cache`
after an upgrade to build it once ahead of time.

## Authentication

Send the token as a bearer token:

```bash
curl https://panel.example.com/api/application/servers \
  -H "Authorization: Bearer $CONVOY_TOKEN" \
  -H "Accept: application/json"
```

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

### Abilities

A token can be limited to some resources, each with `read` or `write`: `servers:read`, `servers:write`, `servers:*`,
or `*` for everything. `write` includes `read`. The resource is the first part of the path after the API's base path,
so `servers:write` covers `/api/application/servers/{server}/backups`.

An application token without full access can give out an admin role, or change, suspend, delete, invite or sign in
as an account that holds one, only when its abilities cover everything the role can do. For each permission in the
role, it needs `write` on every resource the permission covers, or `read` for a read permission: `nodes.manage` takes
`nodes:write`, `storages:write` and `clusters:write`. Only a token with full access can make a Superadmin, act on a
Superadmin's account, give out a role with `tokens.manage`, or create and edit roles.

A personal access token's only resource is `servers`. Any personal access token can call `GET /api/client/user`, to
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
`GET /api/application/audit-logs?filter[api_token_id]=<id>` lists everything one token did. Revoking a token keeps its
name on the entries but sets `id` to null.

## Rate limits

Each token can make 240 requests a minute, counted per token across both APIs. Responses carry `X-RateLimit-Limit`
and `X-RateLimit-Remaining`, and a request over the limit gets 429 with `Retry-After`.

An application token restricted to an IP allowlist has no limit. Set `API_RATE_LIMIT` to change the limit, or `0` to
turn it off. The panel's own browser session isn't limited.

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

## External IDs

Servers and users take an `external_id`, a string of up to 191 characters that holds the ID your own system uses for
them. It's unique, so a retried create that already succeeded fails validation instead of creating a duplicate. Look
records up by it with `GET /api/application/servers?filter[external_id]=...` or
`GET /api/application/users?filter[external_id]=...`. Customers can't see a server's external ID.

## Server tags

Tags let a policy cover particular servers instead of whole nodes. Send `tags` when you create or update a server, such
as `["nomail", "managed"]`. An update replaces the whole list. A tag holds lowercase letters, digits and hyphens, up
to 63 characters, and capital letters are saved as lowercase. Customers can't see a server's tags.

- `PATCH /api/application/servers/tags` changes several servers at once, and leaves their other tags alone:
  `{"servers": ["<uuid>", "<uuid>"], "add": ["nomail"], "remove": ["trial"]}`.
- `GET /api/application/servers/tags` lists the tags in use, with how many servers have each.
- `GET /api/application/servers?filter[tags]=nomail,managed` returns the servers that have every tag in the list.

A firewall or backup policy covers all nodes, tagged nodes (`node_tags`) or tagged servers (`server_tags`). It covers the
servers or nodes that have every tag in its list, and can't set both lists. To create one, send `applies_to_all_nodes`
too: `true` for all nodes, or `false` with one of the lists. When a server's tags change, its firewall rules are updated
in the background.

Firewall policies are checked in the order `GET /api/application/firewall-policies` lists them: tagged servers, then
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

`unappliedNodes` on a policy lists the nodes that don't have its latest version, with what Proxmox answered as `error`,
or `null` when the node didn't answer. The panel tries again when the node is back and every 15 minutes.

The panel copies the tags to the VM in Proxmox and keeps any tags added there by hand, until a rebuild replaces the VM.
It doesn't read tags back from Proxmox.

## Creating servers

`POST /api/application/servers` can choose where a server goes for you:

- **`node_tags`** instead of `node_id`, such as `["fra"]`. The panel looks at the nodes that have every tag in the
  list, or every node if the list is empty. It picks the one with the most free memory that has room for the server's
  CPU and memory, a storage with room for the disk, and a bridge with enough free addresses. If no node fits, the
  error is on `node_tags`. `GET /api/application/nodes/tags` lists the tags in use.
- **`node_id` alone.** If you leave out `storage_id` or `limits.network_interface_id`, the panel picks them on that
  node.
- **`server_preset_uuid`.** Fills in everything a saved preset holds, the server's `tags` too. Anything you also send
  overrides the preset. A preset places a server on one node (`settings.node_id`) or by tag (`settings.node_tags`,
  where an empty list is any node). A `node_id` in the request overrides either. Presets are edited with
  `PUT /api/application/server-presets/{uuid}`, which keeps the uuid.

`ssh_keys` takes a list of public keys, which are installed with the OS. When you send keys, `account_password` is
optional. Rebuilds (`POST /servers/{server}/settings/reinstall`) take `ssh_keys` too. Leave it out of a rebuild to keep
the keys the server has, or send an empty list to clear them.

The password and the keys go to the account the image sets, which is `effectiveHardware.ciuser` on the image, or
Administrator on Windows. An image that sets none gives them to its distribution's default user, such as `debian`. On a
built server, `username` in `GET /servers/{server}/settings/auth` is that account.

A create returns once the server is saved. The OS installs in the background. To follow it, poll
`GET /api/application/servers/{server}/deployment`, or subscribe a webhook to `server.installation.completed` and
`server.installation.failed`.

## Webhooks

A webhook is a URL the panel POSTs events to. Create webhooks under Admin → Webhooks, or with
`POST /api/application/webhooks`.

### Events

A webhook can subscribe to any of these:

- **Audit events.** Everything the audit log records, under its audit name: `admin.server.created`,
  `server.backup.created`, `auth.login.succeeded` and so on. `GET /api/application/webhooks/events` lists them all.
- **Results of background work.** These don't appear in the audit log because nobody performed them:
  - `server.installation.completed` and `server.installation.failed`, for installs, rebuilds and imports
  - `server.migration.completed` and `server.migration.failed`
  - `server.backup.completed` and `server.backup.failed`

A subscription can also use a pattern ending in `*`: `server.*`, `admin.user.*`, or `*` for everything.

### Payload

```json
{
  "id": "9a1c0e4e-8d0c-4b8e-9d55-0f3c2b1a7e21",
  "event": "server.installation.completed",
  "occurredAt": "2026-11-21T12:00:00Z",
  "data": {
    "server": { "id": 12, "uuid": "…", "externalId": "whmcs-42", "name": "web-1", "lifecycle": "ready", "…": "…" },
    "deployment": {
      "id": 31, "type": "install", "status": "completed",
      "failedStep": null, "errorCode": null, "errorMessage": null
    }
  }
}
```

After a failed installation or migration, `failedStep`, `errorCode` and `errorMessage` say what went wrong, and
`server.lifecycle` what the server is now. A rebuild that fails before it deletes the old system leaves the server
`ready`.

For an audit event, `data` is the audit entry, shaped as `GET /api/application/audit-logs` returns it, including the
token that made the change. `id` is the delivery's ID. It stays the same when a delivery is retried or sent again, so
use it to ignore duplicates.

### Verifying a delivery

Every delivery is signed with the webhook's secret, which you get once, when you create the webhook or rotate its
secret. The headers are:

| Header | |
| --- | --- |
| `Convoy-Event` | The event name. |
| `Convoy-Delivery` | The delivery ID, the same as `id` in the body. |
| `Convoy-Signature` | `t=<unix time>,v1=<signature>` |

The signature is the hex HMAC-SHA256 of `<t>.<raw request body>`, keyed with the secret. To check a delivery,
compute it over the body exactly as you received it, compare the two with a constant-time comparison, and reject
deliveries whose `t` is more than a few minutes away from your clock.

```php
[$t, $v1] = sscanf($_SERVER['HTTP_CONVOY_SIGNATURE'], 't=%d,v1=%s');
$body = file_get_contents('php://input');

$valid = hash_equals(hash_hmac('sha256', $t.'.'.$body, $secret), $v1)
    && abs(time() - $t) < 300;
```

### Where a webhook can point

The URL has to lead to a public address. A private, loopback, link-local or Tailscale one is refused when you save the
webhook, and again at every delivery, unless the panel's operator lists it in
[`OUTBOUND_ALLOWED_HOSTS`](configuration.md#private-destinations-for-webhooks-and-iso-links). Redirects aren't followed:
use the final URL.

### Retries

A delivery counts as successful when your endpoint answers with a 2xx within 10 seconds. Otherwise the panel tries
again 10 seconds, 1 minute, 5 minutes, 30 minutes and 2 hours later, then marks the delivery failed. Each delivery
shows how many attempts it took and the last response. To send one again, use
`POST /api/application/webhooks/{webhook}/deliveries/{delivery}/redeliver`. To check that your endpoint works, send a
`webhook.ping` with `POST /api/application/webhooks/{webhook}/test`. Deliveries are kept for 30 days.

## Errors

Errors are JSON with a `message`. Validation errors (422) add `errors`, keyed by field. Errors a client might need to
tell apart also carry a stable `code`, such as `token_ip_not_allowed` or `relay_in_use`. The message is for people and can
change; the code names the reason and stays the same.
