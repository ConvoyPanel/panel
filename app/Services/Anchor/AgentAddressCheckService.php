<?php

namespace App\Services\Anchor;

use App\Enums\Node\ConnectionErrorCode;
use App\Models\Node;
use App\Services\Proxmox\ProxmoxClient;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Finds which address reaches a node's agent, while `anchor enroll` waits for
 * the panel's reply.
 *
 * For as long as the enrollment request is open, `anchor enroll` answers
 * `/health` on port 2115 with the node's Proxmox certificate, or the service
 * already running there does. So the address is settled before the panel
 * answers, and the admin running the command reads the result in their
 * terminal instead of finding it on the node's page later.
 */
class AgentAddressCheckService
{
    /**
     * Per try. Three addresses with two trust stores each stay far inside the
     * 90 seconds `anchor enroll` waits for the reply.
     */
    public const TIMEOUT_SECONDS = 3;

    /**
     * Tries each address, best first, with the system trust store (a public
     * certificate) and then with the cluster CA (Proxmox's own). The first
     * that answers is the node's address.
     *
     * @param  list<string>  $addresses
     */
    public function find(array $addresses, ?string $ca): AgentAddressCheck
    {
        $attempts = [];

        foreach ($addresses as $address) {
            foreach (array_values(array_unique([null, $ca])) as $trust) {
                $failed = $this->attempt($this->probe($address, $trust));

                if ($failed === null) {
                    $attempts[] = new AgentAddressAttempt($address);

                    return new AgentAddressCheck($address, $trust, $attempts);
                }

                // Only a certificate failure is worth trying again with the CA.
                if (! $failed->code?->isAboutTheCertificate()) {
                    break;
                }
            }

            $attempts[] = $failed;
        }

        return new AgentAddressCheck(null, $ca, $attempts);
    }

    /** Checks an enrolled node at the address and TLS settings it already has. */
    public function check(Node $node): AgentAddressCheck
    {
        if ($node->should_verify_tls) {
            return $this->find([$node->fqdn], $node->tls_ca);
        }

        $failed = $this->attempt($node);

        return new AgentAddressCheck(
            address: $failed === null ? $node->fqdn : null,
            ca: $node->tls_ca,
            attempts: [$failed ?? new AgentAddressAttempt($node->fqdn)],
        );
    }

    /** A node that exists only to be tried at `$address`, verified against `$ca`. */
    private function probe(string $address, ?string $ca): Node
    {
        return (new Node)->forceFill([
            'fqdn' => $address,
            'should_verify_tls' => true,
            'tls_ca' => $ca,
        ]);
    }

    /** Null when the agent at `$node`'s address answered. */
    private function attempt(Node $node): ?AgentAddressAttempt
    {
        try {
            $response = Http::withOptions([
                ...ProxmoxClient::tlsOptions($node),
                'timeout' => self::TIMEOUT_SECONDS,
                'connect_timeout' => self::TIMEOUT_SECONDS,
            ])->get('https://'.$node->urlHost().':'.Node::AGENT_PORT.'/health');
        } catch (ConnectionException|TransferException $exception) {
            $code = ConnectionErrorCode::classify($exception->getMessage());

            return new AgentAddressAttempt($node->fqdn, self::describe($code, $exception->getMessage()), $code);
        }

        if (! $response->successful()) {
            return new AgentAddressAttempt($node->fqdn, "answered with HTTP {$response->status()}", ConnectionErrorCode::OTHER);
        }

        return null;
    }

    /** Why an address failed, written to follow it. */
    private static function describe(ConnectionErrorCode $code, string $message): string
    {
        $port = Node::AGENT_PORT;

        return match ($code) {
            ConnectionErrorCode::DNS_ERROR => "didn't resolve",
            ConnectionErrorCode::CONNECTION_REFUSED => "refused the connection on port {$port}",
            ConnectionErrorCode::TIMEOUT => "didn't answer on port {$port}",
            ConnectionErrorCode::TLS_ERROR => "served a certificate Convoy doesn't trust",
            ConnectionErrorCode::CERTIFICATE_EXPIRED => 'served a certificate that has expired',
            // cURL's own words, without its error number and documentation link.
            default => 'failed: '.Str::of($message)
                ->replaceMatches('/^cURL error \d+:\s*/', '')
                ->replaceMatches('/\s*\(see https?:\/\/\S+\).*$/s', '')
                ->trim()
                ->toString(),
        };
    }
}
