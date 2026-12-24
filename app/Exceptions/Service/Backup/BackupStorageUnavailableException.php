<?php

namespace App\Exceptions\Service\Backup;

use App\Exceptions\HasCustomerMessage;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/** The storage that holds a backup can't be read right now, so nobody can say whether it is there. */
class BackupStorageUnavailableException extends ConflictHttpException implements HasCustomerMessage
{
    /** Whether the storage did answer, but with no backups at all. */
    public readonly bool $listsNothing;

    public function __construct(string $storage, ?Throwable $previous = null, bool $listsNothing = false)
    {
        $this->listsNothing = $listsNothing;

        parent::__construct(
            $listsNothing
                ? __('Proxmox lists no backups on :storage. They were all deleted there, or it signs in as another user than the one that made them. An administrator can check this in Proxmox.', ['storage' => $storage])
                : __("Convoy can't read the storage this backup is on (:storage). Try again when its node and the storage are online.", ['storage' => $storage]),
            $previous,
        );
    }

    /** What a backup server answers to a user who may not see the backups. */
    public static function listsNothing(string $storage): self
    {
        return new self($storage, listsNothing: true);
    }

    public function customerMessage(): string
    {
        return __("Convoy can't read the storage this backup is on. Try again later.");
    }

    public function errorCode(): string
    {
        return 'backup_storage_unavailable';
    }
}
