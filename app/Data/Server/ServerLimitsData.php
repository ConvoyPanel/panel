<?php

namespace App\Data\Server;

use App\Models\Server;
use Spatie\LaravelData\Data;

/**
 * What a server may use, by the names and in the units that creating one takes. A preset and a
 * change of plan have the same.
 */
class ServerLimitsData extends Data
{
    /** Where the servers table keeps each. */
    public const COLUMNS = [
        'cpu' => 'cpu',
        'memory' => 'memory',
        'disk' => 'disk',
        'bandwidth' => 'bandwidth_limit',
        'speed_limit' => 'speed_limit',
        'backups.count' => 'backup_count_limit',
        'backups.size' => 'backup_size_limit',
        'network_interface_id' => 'network_interface_id',
        'vlan_tag' => 'vlan_tag',
    ];

    public function __construct(
        public int $cpu,
        /** Bytes. */
        public int $memory,
        /** Bytes. The system disk. */
        public int $disk,
        /** Bytes a month; -1 for unlimited. */
        public int $bandwidth,
        /** Bytes a second; null for unlimited. */
        public ?int $speedLimit,
        public ServerBackupLimitsData $backups,
        public ?int $networkInterfaceId,
        public ?int $vlanTag,
    ) {}

    public static function fromModel(Server $server): self
    {
        return new self(
            cpu: $server->cpu,
            memory: (int) $server->memory,
            disk: (int) $server->disk,
            bandwidth: (int) $server->bandwidth_limit,
            speedLimit: $server->speed_limit,
            backups: new ServerBackupLimitsData($server->backup_count_limit, $server->backup_size_limit),
            networkInterfaceId: $server->network_interface_id,
            vlanTag: $server->vlan_tag,
        );
    }

    /**
     * A list of changed columns by the names the API has for them.
     *
     * @param  list<string>  $columns
     * @return list<string>
     */
    public static function namesOf(array $columns): array
    {
        $names = array_flip(self::COLUMNS);

        return array_map(fn (string $column): string => isset($names[$column]) ? "limits.{$names[$column]}" : $column, $columns);
    }
}
