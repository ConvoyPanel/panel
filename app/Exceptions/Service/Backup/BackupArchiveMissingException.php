<?php

namespace App\Exceptions\Service\Backup;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** The backup's archive isn't where a restore would read it from. */
class BackupArchiveMissingException extends ConflictHttpException implements HasErrorCode
{
    private function __construct(string $message, private readonly string $errorCode)
    {
        parent::__construct($message);
    }

    /** It is on a node the server isn't on. */
    public static function elsewhere(): self
    {
        return new self(
            __("This backup's file isn't on the server's node, so it can't be restored. That happens when the server has moved to another node since the backup."),
            'backup_elsewhere',
        );
    }

    /** It was deleted outside Convoy, by a retention rule of the storage for example. */
    public static function gone(): self
    {
        return new self(
            __("This backup's file isn't on its storage any more, so it can't be restored. It was deleted outside Convoy."),
            'backup_missing',
        );
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
