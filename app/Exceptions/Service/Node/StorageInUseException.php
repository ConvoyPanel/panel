<?php

namespace App\Exceptions\Service\Node;

use App\Exceptions\HasErrorCode;
use App\Models\Server;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Servers have their disks on the storage that was about to be removed. */
class StorageInUseException extends ConflictHttpException implements HasErrorCode
{
    private const NAMED = 5;

    /** @param  Collection<int, Server>  $servers */
    public function __construct(Collection $servers)
    {
        $names = $servers->take(self::NAMED)->pluck('name')
            ->when($servers->count() > self::NAMED, fn (Collection $names) => $names->push('…'))
            ->join(', ');

        parent::__construct(
            __('Servers have a disk on this storage: :names. Move or delete them first.', ['names' => $names]),
        );
    }

    public function errorCode(): string
    {
        return 'storage_in_use';
    }
}
