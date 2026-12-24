<?php

/** A billing module for Convoy, as one class. Works with PHP 8.1 or newer and its curl extension. */
final class ConvoyError extends RuntimeException
{
    /**
     * @param  ?string  $error  The `code` of the answer, such as `server_locked`.
     * @param  array<string, list<string>>  $fields  What is wrong with each field, for a 422.
     */
    public function __construct(string $message, public int $status = 0, public ?string $error = null, public array $fields = [])
    {
        parent::__construct($message, $status);
    }
}

class ConvoyBilling
{
    private const GIB = 1024 ** 3;

    /** @param  string  $url  Such as `https://panel.example.com`. */
    public function __construct(private string $url, private string $token) {}

    // Customers

    /**
     * The account of a customer, created if there is none yet. A new one gets an email to choose
     * a password; when the panel can't send email, `$invite` is the link to pass on.
     */
    public function customer(string $customerId, string $name, string $email, ?string &$invite = null): array
    {
        if ($user = $this->find('/users', 'external_id', $customerId)) {
            return $user;
        }

        // An account from before the billing system. One that is another customer's stays theirs,
        // and the create below fails because its email is taken.
        $user = $this->find('/users', 'email', strtolower(trim($email)));

        if ($user !== null && $user['external_id'] === null) {
            return $this->request('PUT', "/users/{$user['id']}", ['external_id' => $customerId])['data'];
        }

        $answer = $this->request('POST', '/users', [
            'name' => $name,
            'email' => $email,
            'external_id' => $customerId,
        ]);
        $invite = $answer['meta']['invite']['link'] ?? null;

        return $answer['data'];
    }

    /** Where to send the customer's browser. The link works once, so ask for it at every click. */
    public function signInLink(int $userId, string $page = '/'): string
    {
        return $this->request('POST', "/users/{$userId}/generate-sso-token", ['redirect' => $page])['data']['link'];
    }

    // Servers

    /** @param  array<string, mixed>  $plan  See the example below. */
    public function create(string $serviceId, int $userId, string $hostname, array $plan, string $password): array
    {
        // Looked up first, so an order that is sent twice gets one server. Its ID is unique in the
        // panel, which refuses a second one with it.
        return $this->server($serviceId) ?? $this->request('POST', '/servers', [
            'external_id' => $serviceId,
            'user_id' => $userId,
            'name' => $hostname,
            'hostname' => $hostname,
            'node_tags' => $plan['node_tags'] ?? [],
            'limits' => [
                ...$this->limits($plan),
                'addresses_ipv4_count' => $plan['ipv4'] ?? 1,
                'addresses_ipv6_count' => $plan['ipv6'] ?? 0,
            ],
            'deferred_os_selection' => false,
            'image_uuid' => $plan['image'],
            'account_password' => $password,
            'should_start_on_completion' => true,
        ])['data'];
    }

    /** The service's server, or null when it was never created or is deleted. */
    public function server(string $serviceId): ?array
    {
        return $this->find('/servers', 'external_id', $serviceId);
    }

    /** `completed`, `failed`, or null while the installation is still running. */
    public function installation(string $uuid): ?string
    {
        $status = $this->request('GET', "/servers/{$uuid}/deployment")['data']['status'] ?? 'completed';

        return in_array($status, ['completed', 'failed'], true) ? $status : null;
    }

    /** What the welcome email needs. */
    public function access(string $uuid): array
    {
        return [
            'addresses' => array_column($this->request('GET', "/servers/{$uuid}/addresses")['data'], 'ip'),
            // Null for an image that leaves the name to its distribution, such as `debian`.
            'username' => $this->request('GET', "/servers/{$uuid}/settings/auth")['data']['username'],
        ];
    }

    public function changePlan(string $uuid, array $plan): void
    {
        $this->request('PATCH', "/servers/{$uuid}/settings/build", ['limits' => $this->limits($plan)]);
    }

    private function limits(array $plan): array
    {
        return [
            'cpu' => $plan['cores'],
            'memory' => $plan['memory_gib'] * self::GIB,
            'disk' => $plan['disk_gib'] * self::GIB,
            'bandwidth' => $plan['traffic_tb'] === null ? -1 : $plan['traffic_tb'] * 1000 ** 4,
            'backups' => ['count' => $plan['backups'], 'size' => -1],
        ];
    }

    /** The customer reads the reason in the panel. */
    public function suspend(string $uuid, ?string $reason = null): void
    {
        $this->request('POST', "/servers/{$uuid}/settings/suspend", ['reason' => $reason]);
    }

    public function unsuspend(string $uuid): void
    {
        $this->request('POST', "/servers/{$uuid}/settings/unsuspend");
    }

    /** True once the server is gone. The deletion runs in the background, so call it until then. */
    public function terminate(string $serviceId): bool
    {
        $server = $this->server($serviceId);

        if ($server === null) {
            return true;
        }

        if ($server['lifecycle'] !== 'deleting') {
            $this->request('DELETE', "/servers/{$server['uuid']}");
        }

        return false;
    }

    /**
     * Traffic since each server's quota last started over, for a daily job.
     *
     * @return iterable<string, array{used: int, limit: ?int}> By service ID, in bytes.
     */
    public function usage(): iterable
    {
        for ($page = 1, $pages = 1; $page <= $pages; $page++) {
            $answer = $this->request('GET', '/servers?'.http_build_query(['per_page' => 100, 'page' => $page, 'sort' => 'id']));
            $pages = $answer['pagination']['total_pages'];

            foreach ($answer['data'] as $server) {
                if ($server['external_id'] !== null) {
                    yield $server['external_id'] => [
                        'used' => $server['bandwidth_usage'],
                        'limit' => $server['limits']['bandwidth'] === -1 ? null : $server['limits']['bandwidth'],
                    ];
                }
            }
        }
    }

    // Requests

    /** The one user or server with this value, or null when there is none. */
    private function find(string $path, string $field, string $value): ?array
    {
        $found = $this->request('GET', $path.'?'.http_build_query(['filter' => [$field => $value]]))['data'];

        // Compared here too: with someone else's record, the wrong server would be deleted.
        foreach ($found as $record) {
            if ($record[$field] !== $value) {
                throw new ConvoyError("The panel was asked for {$field} {$value} and returned {$record[$field]}.");
            }
        }

        return $found[0] ?? null;
    }

    /** Sends a request, and sends it again when it was lost or the panel says to try later. */
    private function request(string $method, string $path, ?array $body = null): ?array
    {
        // The same key every time, so a request that did arrive isn't done twice.
        $key = bin2hex(random_bytes(16));

        for ($attempt = 1; ; $attempt++) {
            [$status, $headers, $answer] = $this->send($method, $path, $body, $key);
            $code = $answer['code'] ?? null;

            if ($status === 204 || ($status >= 200 && $status < 300 && $answer !== null)) {
                return $answer;
            }

            $isTemporary = in_array($status, [0, 429, 502, 503, 504], true)
                || in_array($code, ['idempotency_key_in_progress', 'server_locked', 'conflict'], true);

            if (! $isTemporary || $attempt === 5) {
                throw new ConvoyError($answer['message'] ?? "The panel answered {$status}, without JSON.", $status, $code, $answer['errors'] ?? []);
            }

            $this->wait((int) ($headers['retry-after'] ?? 2 ** $attempt));
        }
    }

    /** @return array{int, array<string, string>, ?array}  Status 0 when there was no answer. */
    protected function send(string $method, string $path, ?array $body, string $key): array
    {
        $headers = [];
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => [
                "Authorization: Bearer {$this->token}",
                'Accept: application/json',
                'Content-Type: application/json',
                ...($method === 'GET' ? [] : ["Idempotency-Key: {$key}"]),
            ],
            CURLOPT_HEADERFUNCTION => function ($curl, string $line) use (&$headers): int {
                [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
                $headers[strtolower($name)] = trim($value);

                return strlen($line);
            },
        ];

        // Not with `...` above, which gives the option another number.
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR);
        }

        $curl = curl_init(rtrim($this->url, '/')."/api/application/v1{$path}");
        curl_setopt_array($curl, $options);
        $content = curl_exec($curl);

        if ($content === false) {
            return [0, [], ['message' => curl_error($curl)]];
        }

        return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $headers, json_decode($content, true)];
    }

    protected function wait(int $seconds): void
    {
        sleep($seconds);
    }
}
