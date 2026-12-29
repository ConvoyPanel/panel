<?php

namespace App\Services\Servers;

use App\Data\Server\Migration\MigrationSpaceData;
use App\Data\Server\Proxmox\GuestAgent\GuestAgentFsInfoData;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Exceptions\Http\Server\Proxmox\GuestAgentUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Anchor\AnchorRequestException;
use App\Models\Node;
use App\Models\Server;
use App\Services\Anchor\AnchorMigrationClient;
use App\Services\Proxmox\Server\ProxmoxGuestAgentClient;
use Illuminate\Http\Client\ConnectionException;

/**
 * Whether both nodes have room for the archive an Anchor migration makes.
 *
 * The source writes it to its system disk and the destination downloads it to
 * its own, whatever storage the server's disks are on. Filling that disk hurts
 * every guest on the node, and is found out after the server was stopped.
 *
 * The archive is compressed, so the space in use in the server is the most it
 * can take, give or take deleted files that were never trimmed.
 */
class MigrationSpaceService
{
    private const GIB = 1024 ** 3;

    public function __construct(
        private AnchorMigrationClient $anchor,
        private ProxmoxGuestAgentClient $agent,
    ) {}

    public function check(Server $server, Node $target): MigrationSpaceData
    {
        $used = $this->used($server);
        $needed = $used ?? (int) $server->disks()->sum('size');
        $isUnsure = false;

        foreach ([[$server->node, 'exports'], [$target, 'downloads']] as [$node, $folder]) {
            $free = $this->free($node, $folder);

            if ($free === null) {
                $isUnsure = true;
            } elseif ($needed > $free && $used !== null) {
                return new MigrationSpaceData(refusal: __("Moving this server needs up to :needed on :node's system disk, which has :free free.", [
                    'needed' => self::format($needed),
                    'node' => $node->display_name,
                    'free' => self::format($free),
                ]), warning: null);
            } elseif ($needed > $free) {
                return new MigrationSpaceData(refusal: null, warning: __("Convoy can't tell how full this server's disks are. The move is undone if they hold more than the :free that :node has free on its system disk.", [
                    'node' => $node->display_name,
                    'free' => self::format($free),
                ]));
            }
        }

        return new MigrationSpaceData(refusal: null, warning: $isUnsure
            ? __("The server is copied through the system disks of both nodes, and Convoy can't tell whether they have room for it. The move is undone if one of them fills up.")
            : null);
    }

    /** Bytes in use in the server, or null when it's stopped or its guest agent doesn't answer. */
    private function used(Server $server): ?int
    {
        try {
            $filesystems = $this->agent->setServer($server)->getFsInfo();
        } catch (GuestIdentityException|GuestAgentUnavailableException|RequestException|ConnectionException) {
            return null;
        }

        return $filesystems->isEmpty() ? null : (int) $filesystems
            // One that is mounted in several places is listed for each.
            ->unique(fn (GuestAgentFsInfoData $filesystem): string => $filesystem->name)
            ->sum(fn (GuestAgentFsInfoData $filesystem): int => $filesystem->usedBytes);
    }

    private function free(Node $node, string $folder): ?int
    {
        try {
            return $this->anchor->freeSpace($node, $folder);
        } catch (AnchorRequestException) {
            return null;
        }
    }

    public static function format(int $bytes): string
    {
        return round($bytes / self::GIB, 1).' GiB';
    }
}
