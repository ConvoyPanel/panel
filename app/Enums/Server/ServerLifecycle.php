<?php

namespace App\Enums\Server;

/**
 * Where a server sits in its provisioning lifecycle, as recorded by Convoy.
 *
 * Owned by us: nothing outside Convoy writes it, and it never changes on its own. Distinct
 * from {@see PowerState}, which is the guest's live power state as reported by Proxmox.
 *
 * Suspension is deliberately *not* a case here. It is an administrative decision that
 * coexists with any lifecycle stage rather than replacing one -- it lives on
 * `servers.suspended_at`, and neither axis is derived from the other.
 */
enum ServerLifecycle: string
{
    case READY = 'ready';
    case DEFERRED_OS_SELECTION = 'deferred_os_selection';
    case INSTALLING = 'installing';
    case INSTALL_FAILED = 'install_failed';
    case RESTORING_BACKUP = 'restoring_backup';
    case MIGRATING = 'migrating';
    case MIGRATION_FAILED = 'migration_failed';
    case DELETING = 'deleting';
    case DELETION_FAILED = 'deletion_failed';

    /**
     * The stages the admin dashboard counts as failed servers. The admin server list's
     * `failed` filter uses the same list, so the count and the rows it links to match.
     *
     * @return list<self>
     */
    public static function failed(): array
    {
        return [self::INSTALL_FAILED, self::DELETION_FAILED, self::MIGRATION_FAILED];
    }

    /**
     * The stages a server can be used in. A migration that failed is one: the
     * guest is still there, on one node or the other, and only an admin has
     * anything to do about it.
     *
     * @return list<self>
     */
    public static function usable(): array
    {
        return [self::READY, self::MIGRATION_FAILED];
    }

    public function isReady(): bool
    {
        return in_array($this, self::usable(), true);
    }

    public function isInstalling(): bool
    {
        return $this === self::INSTALLING;
    }

    public function isInstalled(): bool
    {
        return ! in_array($this, [
            self::INSTALLING,
            self::DEFERRED_OS_SELECTION,
        ]);
    }

    /** Being deleted, or left over from a deletion that failed. */
    public function isBeingDeleted(): bool
    {
        return in_array($this, [self::DELETING, self::DELETION_FAILED], true);
    }

    public function isBusy(): bool
    {
        return match ($this) {
            self::INSTALLING,
            self::RESTORING_BACKUP,
            self::MIGRATING,
            self::DELETING => true,
            default => false,
        };
    }
}
