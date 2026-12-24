<?php

namespace App\Services\Nodes;

use App\Data\Node\Updates\PackageUpdateData;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Node;
use App\Services\Proxmox\Node\ProxmoxVersionClient;
use Illuminate\Http\Client\ConnectionException;

/**
 * Records which Proxmox VE a node runs and whether its own repositories offer
 * a newer one, or a newer kernel or QEMU.
 *
 * Proxmox doesn't say which of its updates are for security, and has a few
 * waiting most of the time, so the panel names only these. The kernel and QEMU
 * are what keep guests apart from the node and from each other. The rest are
 * counted.
 *
 * In the background, like the status poll: the nodes list reads only what this
 * wrote. Anchor's version is not read here, because every heartbeat carries it.
 */
class NodeVersionService
{
    /** The package whose version Proxmox shows as its own. */
    private const PVE_PACKAGE = 'pve-manager';

    private const QEMU_PACKAGE = 'pve-qemu-kvm';

    /**
     * A kernel series, such as `proxmox-kernel-7.0`, whose version is that of
     * the newest kernel in it. Not `proxmox-kernel-helper`, nor the package of
     * one kernel, which the series installs. Proxmox VE 7 named them `pve-kernel`.
     */
    private const KERNEL_PACKAGE = '/^(proxmox|pve)-kernel-\d+\.\d+$/';

    public function __construct(private ProxmoxVersionClient $client) {}

    /** Keeps what was recorded when the node can't be asked. */
    public function refresh(Node $node): void
    {
        $this->client->setNode($node);

        try {
            $version = $this->client->getVersion();
        } catch (RequestException|ConnectionException) {
            return;
        }

        // An update recorded for the version it ran before is no longer one.
        if ($version !== $node->pve_version) {
            $node->forceFill([
                'pve_version' => $version,
                'pve_update_version' => null,
                'pve_kernel_update_version' => null,
                'pve_qemu_update_version' => null,
                'pve_updates_count' => null,
            ]);
        }

        try {
            $packages = $this->client->getPackageUpdates();

            $node->forceFill([
                'pve_update_version' => $packages->firstWhere('name', self::PVE_PACKAGE)?->newVersion,
                // A host can have more than one series, and boots the newest.
                'pve_kernel_update_version' => $packages
                    ->filter(fn (PackageUpdateData $package) => preg_match(self::KERNEL_PACKAGE, $package->name) === 1)
                    ->pluck('newVersion')
                    ->sort(version_compare(...))
                    ->last(),
                'pve_qemu_update_version' => $packages->firstWhere('name', self::QEMU_PACKAGE)?->newVersion,
                'pve_updates_count' => $packages->count(),
            ]);
        } catch (RequestException|ConnectionException) {
            // A token without Sys.Modify reads the version and not the updates.
        }

        $node->save();
    }
}
