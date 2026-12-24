<?php

namespace App\Enums\Server\Backup;

use Illuminate\Support\Str;

enum BackupErrorCode: string
{
    case STORAGE_EXCEEDED = 'storage_exceeded';
    case TIMEOUT = 'timeout';
    // A schedule came due on a server already holding as many backups as it
    // may, none of them the schedule's own to rotate out.
    case LIMIT_REACHED = 'limit_reached';
    // Proxmox reported a finished backup, but its storage has no archive of it.
    case ARCHIVE_MISSING = 'archive_missing';
    // Another node or cluster backs up a guest with the same VMID to the same namespace of a
    // backup server: at the same moment, or as another user.
    case NAMESPACE_SHARED = 'namespace_shared';
    // The node couldn't connect to the storage: a backup server or a network share that's down.
    case STORAGE_UNREACHABLE = 'storage_unreachable';
    case OTHER = 'other';

    /**
     * Substring => code mappings, checked in order. Matched against the raw
     * failure text pulled from the Proxmox task log. Deliberately loose: a
     * miss just falls through to OTHER, which is always safe to show.
     */
    private const MAPPINGS = [
        /** Storage / quota exhaustion */
        'no space left' => self::STORAGE_EXCEEDED,
        'not enough space' => self::STORAGE_EXCEEDED,
        'quota exceeded' => self::STORAGE_EXCEEDED,
        'storage is full' => self::STORAGE_EXCEEDED,

        /** Two nodes in one namespace of a backup server */
        'unable to acquire backup group lock' => self::NAMESPACE_SHARED,
        'backup owner check failed' => self::NAMESPACE_SHARED,

        /**
         * A storage that doesn't answer, before the timeouts: this is often one too. The words are
         * the ones Proxmox and its backup client use for a storage, not cURL's for a node.
         */
        "can't connect to" => self::STORAGE_UNREACHABLE,
        'error trying to connect' => self::STORAGE_UNREACHABLE,
        'is not online' => self::STORAGE_UNREACHABLE,

        /** Timeouts (incl. the orphan-prune message) */
        'timed out' => self::TIMEOUT,
        'timeout' => self::TIMEOUT,
        'did not complete in time' => self::TIMEOUT,
    ];

    /**
     * Classify a raw backup failure message into a stable, client-safe code.
     */
    public static function classify(string $message): self
    {
        foreach (self::MAPPINGS as $needle => $code) {
            if (Str::contains($message, $needle, ignoreCase: true)) {
                return $code;
            }
        }

        return self::OTHER;
    }
}
