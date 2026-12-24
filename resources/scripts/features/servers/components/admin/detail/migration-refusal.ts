import { describeMigrationBlock } from '@/features/servers/flag-copy.ts'
import { type Server, ServerLifecycle } from '@/types/server.ts'
import { t } from '@lingui/core/macro'

/**
 * An install, a restore or another migration owns the guest's config while it
 * runs, and before the first install there is no guest to move. The API
 * refuses all of them.
 */
const BUSY = [
    ServerLifecycle.DeferredOsSelection,
    ServerLifecycle.InstallFailed,
    ServerLifecycle.Installing,
    ServerLifecycle.RestoringBackup,
    ServerLifecycle.Migrating,
    ServerLifecycle.Deleting,
]

export const isTooBusyToMigrate = (server: Server): boolean =>
    BUSY.includes(server.lifecycle)

/** What keeps the server on its node until somebody fixes it, or null. */
export const migrationBlock = (server: Server): string | null =>
    server.isNodeUnreachable
        ? t`The server's node can't be reached, so nothing can be moved off it.`
        : (describeMigrationBlock(server.flagReason) ?? null)

/** Whether a menu that has no room for a reason offers to migrate it. */
export const canMigrate = (server: Server): boolean =>
    !isTooBusyToMigrate(server) && migrationBlock(server) === null
