<?php

namespace App\Exceptions\Service\Backup;

use App\Exceptions\HasErrorCode;
use App\Models\Server;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** The VM in a backup isn't known to be the server's, so nothing was restored. */
class BackupNotRecognizedException extends ConflictHttpException implements HasErrorCode
{
    /** @param  ?array<string, string>  $config  The VM's, for an administrator. It can be another customer's. */
    public function __construct(Server $server, ?string $guestUuid, ?array $config)
    {
        parent::__construct(match (true) {
            $config === null => __("This backup isn't of the VM this server has now, so it wasn't restored. It may be from before a rebuild. An administrator can check it and restore it."),
            default => __("Convoy doesn't know the VM in this backup: :guest. The server's VM has the UUID :uuid. If it was this server's VM before, for example before a rebuild, you can restore it. If it wasn't, the server's owner could read another VM's disks.", [
                'guest' => self::describe($config, $guestUuid),
                'uuid' => $server->smbios_uuid ?? __('none'),
            ]),
        });
    }

    public function errorCode(): string
    {
        return 'backup_not_recognized';
    }

    /** @param  array<string, string>  $config */
    private static function describe(array $config, ?string $uuid): string
    {
        $addresses = [];

        foreach ($config as $key => $value) {
            if (preg_match('/^ipconfig\d+$/', $key) === 1
                && preg_match_all('/(?:^|,)ip6?=([0-9a-f.:]+)/i', $value, $matches) > 0) {
                array_push($addresses, ...$matches[1]);
            }
        }

        return implode(', ', array_filter([
            isset($config['name']) ? Str::limit($config['name'], 100) : null,
            ...$addresses,
            $uuid === null ? __('no UUID') : "UUID {$uuid}",
        ]));
    }
}
