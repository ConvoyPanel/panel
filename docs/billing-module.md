# Write a billing module

This page shows how a billing system creates and manages servers with Convoy's
[application API](api.md). [`examples/convoy-billing.php`](examples/convoy-billing.php) is a working module as one PHP
class. Copy it into a module for WHMCS, FOSSBilling, Paymenter or your own shop, and call it from the module's hooks.
It needs a release newer than 6.0.0-alpha.8.

## Set up

1. Create a token on the panel's host, limited to what the module needs and to your billing system's address:

   ```bash
   php artisan tokens:create --name=billing --ability='servers:*' --ability='users:*' --allow=203.0.113.10
   ```

   In the container install, use `convoy artisan tokens:create ...`. Add `--ability=image-groups:read` and
   `--ability=nodes:read` if your order form offers a choice of images or locations.
2. Give the token and the panel's address to the module:

   ```php
   $convoy = new ConvoyBilling('https://panel.example.com', $token);
   ```

## What each step calls

| Billing event | Method | API |
| --- | --- | --- |
| New customer | `customer()` | `GET` and `POST /users`, `PUT /users/{user}` |
| Order paid | `create()` | `POST /servers` |
| Welcome email | `installation()`, `access()` | `GET /servers/{server}/deployment`, `/addresses` and `/settings/auth` |
| Open the panel | `signInLink()` | `POST /users/{user}/generate-sso-token` |
| Upgrade | `changePlan()` | `PATCH /servers/{server}/settings/build` |
| Overdue and paid | `suspend()`, `unsuspend()` | `POST /servers/{server}/settings/suspend` and `/unsuspend` |
| Canceled | `terminate()` | `DELETE /servers/{server}` |
| Daily usage | `usage()` | `GET /servers` |

## Create a server

```php
$plan = [
    'cores' => 2,
    'memory_gib' => 4,
    'disk_gib' => 80,
    'traffic_tb' => 20,      // null for unlimited
    'backups' => 3,          // 0 for none, -1 for unlimited
    'ipv4' => 1,             // how many addresses
    'ipv6' => 0,
    'node_tags' => ['fra'],  // any node with this tag; [] for any node at all
    'image' => '0197b1c4-...',
];

$user = $convoy->customer(customerId: 'customer-7', name: 'Ada Lovelace', email: 'ada@example.com');
$server = $convoy->create('service-42', $user['id'], 'web-1.example.com', $plan, $password);
```

An image's UUID comes from `GET /image-groups` and `GET /image-groups/{group}/images`. Leave out `image_uuid` and the
password, and set `deferred_os_selection` to `true`, to let the customer choose the image when they first open the server.

`create()` looks for a server with this service ID first, so an order that is sent twice gets one server. Every ID you
look something up by is compared again in the answer, and the class throws if it's another record's.

It returns when the server is saved. The installation takes a few minutes more, so check it from a scheduled job
instead of keeping the customer waiting:

```php
$status = $convoy->installation($server['uuid']);

if ($status === 'completed') {
    $access = $convoy->access($server['uuid']);
    // Send the welcome email.
} elseif ($status === 'failed') {
    // The server's page in the admin area shows what went wrong, and can try it again.
}
```

You can also subscribe a [webhook](api.md#webhooks) to `server.ready` and `server.install_failed`.
Both carry the server's `external_id`, which is your service ID.

## Suspend, change and delete

```php
$convoy->suspend($server['uuid'], 'Invoice 1042 is unpaid.');
$convoy->unsuspend($server['uuid']);
$convoy->changePlan($server['uuid'], $biggerPlan);

// From a scheduled job, until it returns true.
$convoy->terminate('service-42');
```

- A disk can only grow. A plan with a smaller one is refused with 422, so check that before you sell the change.
- `changePlan()` leaves the server's addresses as they are.
- CPU and memory change when the server next starts. The panel tells the customer to restart it.
- The customer reads the reason of a suspension in the panel. Convoy sends no email about it unless the call asks for one
  with `send_email`.
- If the node can't be reached, `suspend()` and `unsuspend()` throw and the server stays as it was. Call them again
  later.

## When a call fails

The class sends a request again when it was lost, when the panel says to wait, and when the node is busy or can't be
reached. It uses the same `Idempotency-Key` each time, so nothing is done twice. After five tries, or for any other error,
it throws a `ConvoyError`:

```php
try {
    $convoy->create('service-42', $user['id'], 'web-1.example.com', $plan, 'weak');
} catch (ConvoyError $error) {
    $error->getMessage();  // For people. It can change between releases.
    $error->status;        // 422
    $error->error;         // The `code`, such as server_locked. Null when there is none.
    $error->fields;        // ['account_password' => ['...']]
}
```

[Errors](api.md#errors) has the common codes, and the panel's reference at `/api/docs` all of them. The panel's audit log
shows what the module did, under the token's name.

## Try it

Order the smallest plan, then run every step in this list before you connect it to real orders: create, sign in, suspend,
unsuspend, change the plan and delete. Send one create twice with the same service ID. There should be one server.
