<?php

return [
    /*
|--------------------------------------------------------------------------
| Guzzle Connections
|--------------------------------------------------------------------------
|
| Configure the timeout to be used for Guzzle connections here.
*/
    'guzzle' => [
        'timeout' => env('GUZZLE_TIMEOUT', 15),
        'connect_timeout' => env('GUZZLE_CONNECT_TIMEOUT', 5),
    ],

    /*
|--------------------------------------------------------------------------
| Update Checker
|--------------------------------------------------------------------------
|
| The GitHub repository whose published releases the panel compares itself
| against. Only forks that cut their own releases need to change this.
*/
    /*
    | Where an uploaded file the panel hosts lives -- a disk image or an ISO --
    | and how long the URL a node fetches it with stays valid. The link only has to survive one download, so it is
    | minted per fetch and expires soon after -- a node never holds a credential
    | for the panel's storage, and a leaked URL is worthless by the time anyone
    | finds it.
    */
    'artifacts' => [
        'disk' => env('ARTIFACTS_DISK', 'artifacts'),
        'url_ttl_minutes' => env('ARTIFACTS_URL_TTL_MINUTES', 120),

        /*
        | How much of a disk image travels in one request.
        |
        | 16 MiB rather than something larger because the ceiling is not PHP's:
        | Cloudflare rejects a request body over 100 MB on most plans, and a
        | panel behind it would fail on every image worth uploading. A chunk
        | this size also caps what a dropped connection costs to re-send.
        |
        | Whatever sits in front of the panel has to accept a body this large:
        | `client_max_body_size 20m;` on nginx, and the equivalent elsewhere.
        */
        'upload_chunk_bytes' => env('ARTIFACTS_UPLOAD_CHUNK_BYTES', 16 * 1024 * 1024),

        /*
        | Where a half-arrived upload is assembled. Local even when `disk` is
        | remote: chunks are appended, and an object store has no append. The
        | finished file is streamed onto `disk` once, at the end.
        */
        'upload_disk' => env('ARTIFACTS_UPLOAD_DISK', 'local'),

        /*
        | How long an unfinished upload keeps its bytes before it is swept.
        | Long enough to survive a laptop closing overnight, short enough that
        | an abandoned 10 GB image does not live on the disk forever.
        */
        'upload_ttl_hours' => env('ARTIFACTS_UPLOAD_TTL_HOURS', 24),
    ],

    /*
    | The image catalog the admin area can import from.
    |
    | A registry is a catalog, not a concept: the panel reads this URL, shows
    | what it lists, and copies an entry into an image definition on request.
    | Nothing is subscribed to and nothing syncs on a schedule. Point it at your
    | own published registry.json to replace the default catalog.
    */
    'registry' => [
        'url' => env('IMAGE_REGISTRY_URL', 'https://cofoundry.cdn.convoypanel.com/registry.json'),
        'cache_minutes' => env('IMAGE_REGISTRY_CACHE_MINUTES', 30),
    ],

    /*
    | Where uploaded profile pictures live. Not the `artifacts` disk: those are
    | multi-gigabyte files a node fetches once over an expiring link, while an
    | avatar is a 30KB file the panel serves on every page. Point this at `s3`
    | to move them off the box.
    */
    'avatars' => [
        'disk' => env('AVATARS_DISK', 'local'),
    ],

    'updates' => [
        'repository' => env('UPDATE_CHECK_REPOSITORY', 'ConvoyPanel/panel'),
        'anchor_repository' => env('UPDATE_CHECK_ANCHOR_REPOSITORY', 'ConvoyPanel/anchor'),
    ],

    /*
    | How long a server's provisioner scripts have to report back once it has
    | been started, in minutes. After that the panel stops waiting: it removes
    | `cicustom` from the guest and has Anchor delete the snippet. A report that
    | arrives later is still recorded.
    */
    'provisioners' => [
        'timeout_minutes' => env('PROVISIONER_TIMEOUT_MINUTES', 60),
    ],

    /*
    | The anonymous daily usage report (docs/telemetry.md lists every field).
    | An empty URL turns it off for an install that cannot reach the internet;
    | `enabled` turns it off without one. Either way the admin Settings switch
    | shows it as off and cannot turn it back on.
    */
    'telemetry' => [
        'enabled' => (bool) env('CONVOY_TELEMETRY_ENABLED', true),
        'url' => env('CONVOY_TELEMETRY_URL', 'https://convoypanel.com/api/v1/telemetry'),
    ],

    /*
    | The token APIs: /api/application and token requests to /api/client.
    |
    | `rate_limit` is requests per minute for each token, counted separately per
    | token. An application token restricted to an IP allowlist is not limited, and
    | neither is the panel's own browser session. 0 turns the limit off.
    |
    | `idempotency_ttl_hours` is how long a write sent with an Idempotency-Key is
    | remembered, so a retry within that window replays the first answer instead of
    | doing the work twice.
    |
    | `docs_public` serves the API reference at /api/docs without signing in. Off,
    | any signed-in account can read it.
    */
    'api' => [
        'rate_limit' => (int) env('API_RATE_LIMIT', 240),
        'idempotency_ttl_hours' => (int) env('API_IDEMPOTENCY_TTL_HOURS', 24),
        'docs_public' => (bool) env('API_DOCS_PUBLIC', false),
    ],

    /*
    | URLs an admin or an integration gives the panel (webhooks, ISO links) may
    | only lead to public addresses. `allowed_hosts` lists what else they may:
    | host names, addresses and CIDR ranges, separated by commas.
    */
    'outbound' => [
        'allowed_hosts' => env('OUTBOUND_ALLOWED_HOSTS', ''),
    ],

    /*
    | The relay that ships in compose.yml. It carries browser consoles for every
    | node that names no relay of its own, under `path` on the panel's domain.
    |
    | `token` is what the relay container enrolls with. Empty, and the relay
    | container stays idle. `panel_url` is where the relay reaches the panel from
    | inside the stack: the web container's unpublished internal listener.
    */
    'relay' => [
        'token' => env('CONVOY_RELAY_TOKEN'),
        'panel_url' => env('CONVOY_RELAY_PANEL_URL', 'http://web:8081'),
        'path' => '/relay',
    ],

    /*
    | The panel's identity, which Anchor pins at enrollment (--panel-key) and
    | checks every response from /api/anchor against. `directory` holds the
    | Ed25519 key, created on first use.
    |
    | Anchor accepts the panel's TLS certificate when a CA issued it for the
    | panel URL, or when it is one of the certificates the key vouches for:
    |
    | - `certificate`, which the panel serves itself when automatic HTTPS is
    |   off (`self_served`), as on an install on an IP address;
    | - the leaf the web server at `self_address` presents for `domain`
    |   (APP_DOMAIN), read with a handshake. Empty `self_address` skips it;
    | - each SHA-256 fingerprint in `vouched` (ANCHOR_VOUCHED_CERTIFICATES,
    |   comma-separated), for a proxy of your own with a certificate no CA
    |   issued.
    */
    'panel_identity' => [
        'directory' => storage_path('anchor'),
        'self_served' => env('CONVOY_AUTO_HTTPS', 'on') === 'off',
        'certificate' => env('SSL_CERTIFICATE_FILE', storage_path('tls/panel.crt')),
        'self_address' => env('ANCHOR_SELF_TLS_ADDRESS', '127.0.0.1:8443'),
        'domain' => env('APP_DOMAIN', ''),
        'vouched' => env('ANCHOR_VOUCHED_CERTIFICATES', ''),
    ],
];
