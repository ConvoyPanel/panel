<?php

namespace App\Exceptions\Service\Backup;

use App\Data\Server\Backup\ArchivedGuestData;
use App\Exceptions\HasErrorDetails;
use App\Models\Server;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** The VM in a backup isn't known to be the server's, so nothing was restored. */
class BackupNotRecognizedException extends ConflictHttpException implements HasErrorDetails
{
    private readonly ?ArchivedGuestData $guest;

    /** @param  ?array<string, string>  $config  The VM's, for an administrator. It can be another customer's. */
    public function __construct(Server $server, ?string $guestUuid, ?array $config)
    {
        $this->guest = $config === null ? null : new ArchivedGuestData(
            name: isset($config['name']) ? Str::limit($config['name'], 100) : null,
            addresses: self::addressesIn($config),
            uuid: $guestUuid,
            serverUuid: $server->smbios_uuid,
        );

        parent::__construct($this->guest === null
            ? __("This backup isn't of the VM this server has now, so it wasn't restored. It may be from before a rebuild. An administrator can check it and restore it.")
            : __("Convoy doesn't know the VM in this backup: :guest. The server's VM has the UUID :uuid. If it was this server's VM before, for example before a rebuild, you can restore it. If it wasn't, the server's owner could read another VM's disks.", [
                'guest' => implode(', ', array_filter([
                    $this->guest->name,
                    ...$this->guest->addresses,
                    $guestUuid === null ? __('no UUID') : "UUID {$guestUuid}",
                ])),
                'uuid' => $server->smbios_uuid ?? __('none'),
            ]));
    }

    public function errorCode(): string
    {
        return 'backup_not_recognized';
    }

    public function errorDetails(): ?ArchivedGuestData
    {
        return $this->guest;
    }

    /**
     * @param  array<string, string>  $config
     * @return string[]
     */
    private static function addressesIn(array $config): array
    {
        $addresses = [];

        foreach ($config as $key => $value) {
            if (preg_match('/^ipconfig\d+$/', $key) === 1
                && preg_match_all('/(?:^|,)ip6?=([0-9a-f.:]+)/i', $value, $matches) > 0) {
                array_push($addresses, ...$matches[1]);
            }
        }

        return $addresses;
    }
}
