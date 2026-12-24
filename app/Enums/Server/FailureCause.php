<?php

namespace App\Enums\Server;

use App\Exceptions\Http\Node\NoQuorumException;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Exceptions\Http\Server\PowerActionRefusedException;
use App\Exceptions\Service\Server\MigrationCanceledException;
use App\Exceptions\Service\Server\MigrationRefusedException;
use App\Exceptions\Service\Server\ServerStillRunningException;
use App\Support\FailureReason;
use Illuminate\Http\Client\ConnectionException;
use Throwable;

/**
 * Why a deployment step or a restore failed, as far as the panel can tell from
 * the message Proxmox, Anchor or the panel itself gave.
 *
 * The causes are the ones seen in practice. Each has a sentence a customer can
 * be shown, which says what happened without the node's internals; the message
 * itself is for admins (see {@see FailureReason}).
 */
enum FailureCause: string
{
    case GuestMissing = 'guest_missing';
    case VolumeMissing = 'volume_missing';
    case StorageFull = 'storage_full';
    case GuestLocked = 'guest_locked';
    case ImageDownload = 'image_download';
    case IdentityMismatch = 'identity_mismatch';
    case GuestNotRecognized = 'guest_not_recognized';
    case NodeUnreachable = 'node_unreachable';
    case NoQuorum = 'no_quorum';
    case StillRunning = 'still_running';
    case Timeout = 'timeout';
    case Canceled = 'canceled';
    /** Convoy didn't start it, for the reason in the message. No node reported anything. */
    case Refused = 'refused';
    case Other = 'other';

    /**
     * Case-insensitive patterns, checked in this order. A lock timeout reads
     * as a lock rather than a timeout, and a connection that timed out as an
     * unreachable node, so those come first. A message can be the JSON Proxmox
     * answered, which escapes slashes.
     */
    private const PATTERNS = [
        '/belongs to another guest|allow-identity-mismatch/i' => self::IdentityMismatch,
        "/qemu-server\\\\?\/\d+\.conf' does not exist|unable to find configuration file for VM|\bVM \d+ does not exist|no such VM/i" => self::GuestMissing,
        "/(volume|storage) '[^']*' does not exist/i" => self::VolumeMissing,
        '/no space left|not enough (free )?space|insufficient free space|quota exceeded|storage is full/i' => self::StorageFull,
        // Ahead of the unreachable node: here it was the image's server that refused or timed out.
        "/couldn't download the image/i" => self::ImageDownload,
        "/is locked|can't lock file|cannot lock/i" => self::GuestLocked,
        '/no quorum/i' => self::NoQuorum,
        "/could not resolve host|connection refused|failed to connect|no route to host|network is unreachable|connection timed out|not reachable|anchor isn't installed|can't carry proxmox api calls|cURL error (?:6|7|28|35|52|56)\b/i" => self::NodeUnreachable,
        '/timed out|timeout|did not complete in time|attempted too many times/i' => self::Timeout,
    ];

    public static function classify(?string $message): self
    {
        if ($message === null || $message === '') {
            return self::Other;
        }

        foreach (self::PATTERNS as $pattern => $cause) {
            if (preg_match($pattern, $message) === 1) {
                return $cause;
            }
        }

        return self::Other;
    }

    /**
     * The same for an exception whose class says it better than its message, which can be
     * translated.
     */
    public static function of(?Throwable $exception, ?string $message): self
    {
        return match (true) {
            $exception instanceof GuestIdentityException && $exception->owner !== VmidOwner::NO_GUEST => self::GuestNotRecognized,
            $exception instanceof NoQuorumException => self::NoQuorum,
            $exception instanceof ServerStillRunningException => self::StillRunning,
            $exception instanceof PowerActionRefusedException => $exception->cause,
            $exception instanceof ConnectionException => self::NodeUnreachable,
            $exception instanceof MigrationCanceledException => self::Canceled,
            $exception instanceof MigrationRefusedException => self::Refused,
            default => self::classify($message),
        };
    }

    /**
     * Whether Proxmox refuses a restore for this cause before it touches the
     * server's disks. Any other failure may have come after they were replaced.
     */
    public function stopsRestoreBeforeDisks(): bool
    {
        return in_array($this, [self::IdentityMismatch, self::GuestLocked, self::VolumeMissing, self::GuestMissing], true);
    }

    /** What happened, for anyone, the server's owner included. */
    public function summary(): string
    {
        return match ($this) {
            self::GuestMissing => __("The server's virtual machine wasn't found on its node."),
            self::VolumeMissing => __('A disk, file or storage the server needs is missing on its node.'),
            self::StorageFull => __("The node's storage is full."),
            self::GuestLocked => __('The server was busy with another task on its node, such as a backup.'),
            self::ImageDownload => __("The node couldn't download the operating system's image."),
            self::IdentityMismatch => __('The backup was taken from a different virtual machine.'),
            self::GuestNotRecognized => __("Convoy didn't recognize the virtual machine on the node as this server's, so it left it alone."),
            self::NodeUnreachable => __("Convoy couldn't reach the server's node."),
            self::NoQuorum => __("The node can't change servers right now, because too many other nodes of its cluster are offline."),
            self::StillRunning => (new ServerStillRunningException)->getMessage(),
            self::Timeout => __("The node didn't finish in time."),
            self::Canceled => __('It was canceled.'),
            self::Refused => __("Convoy didn't start the move."),
            self::Other => __('The node reported an error.'),
        };
    }
}
