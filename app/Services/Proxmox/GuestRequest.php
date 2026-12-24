<?php

namespace App\Services\Proxmox;

use App\Support\Anchor\AnchorProtocol;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;

/**
 * Which VM a request to Proxmox is about, and what it does with it. Taken from the request as it
 * is sent, so a client method can't forget to say so.
 */
final readonly class GuestRequest
{
    /** Holds the UUID that a VM is recognized by, so the answer itself is compared. */
    private const CONFIG = ['config', 'pending'];

    /**
     * Not compared. The state is read every few seconds and says no more than whether a VM runs
     * and what it uses. The migration check answers only the panel.
     */
    private const UNCOMPARED = ['status', 'migrate'];

    private function __construct(
        /** Null when the request names no node, as for permissions. */
        public ?string $node,
        /** Null when the request names no single VM. */
        public ?int $vmid,
        public bool $isWrite,
        private string $resource = '',
    ) {}

    /** Null for a request that isn't about a VM. */
    public static function from(RequestInterface $request): ?self
    {
        $path = Str::after($request->getUri()->getPath(), AnchorProtocol::PVE_PROXY_PATH.'/api2/json/');
        $segments = array_map(rawurldecode(...), explode('/', trim($path, '/')));
        $isWrite = ! in_array(strtoupper($request->getMethod()), ['GET', 'HEAD'], true);

        if ($isWrite && array_slice($segments, 0, 2) === ['access', 'acl']) {
            $target = Str::match('#^/vms/(\d+)$#', (string) (self::parameters($request)['path'] ?? ''));

            return $target === '' ? null : new self(null, (int) $target, true);
        }

        if ($segments[0] !== 'nodes' || ! in_array($segments[2] ?? null, ['qemu', 'vzdump'], true)) {
            return null;
        }

        if ($segments[2] === 'qemu' && isset($segments[3])) {
            return new self($segments[1], (int) $segments[3], $isWrite, $segments[4] ?? '');
        }

        // A create, a restore or a backup names the VM in its parameters.
        if ($isWrite) {
            $vmid = self::parameters($request)['vmid'] ?? null;

            return new self($segments[1], is_numeric($vmid) ? (int) $vmid : null, true);
        }

        return null;
    }

    public function readsConfig(): bool
    {
        return ! $this->isWrite && in_array($this->resource, self::CONFIG, true);
    }

    /** Whether it has to be known whose VM it is before the request is sent. */
    public function needsCheck(): bool
    {
        return $this->isWrite || ! in_array($this->resource, [...self::CONFIG, ...self::UNCOMPARED], true);
    }

    /** @return array<string, mixed> */
    private static function parameters(RequestInterface $request): array
    {
        $body = $request->getBody();
        $parameters = json_decode((string) $body, true);

        if ($body->isSeekable()) {
            $body->rewind();
        }

        return is_array($parameters) ? $parameters : [];
    }
}
