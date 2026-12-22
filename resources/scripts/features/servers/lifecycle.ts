import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'

/**
 * Whether a server can be used. One whose migration failed can: its guest is
 * still there, and only an admin has anything to do about the failure.
 */
export const isUsable = (lifecycle: App.Enums.Server.ServerLifecycle) =>
    lifecycle === 'ready' || lifecycle === 'migration_failed'

/** What each lifecycle stage is called in the server lists. */
export const lifecycleLabels: Record<
    App.Enums.Server.ServerLifecycle,
    MessageDescriptor
> = {
    ready: msg`Ready`,
    deferred_os_selection: msg`Waiting for an OS`,
    installing: msg`Installing`,
    install_failed: msg`Install failed`,
    restoring_backup: msg`Restoring backup`,
    migrating: msg`Migrating`,
    migration_failed: msg`Migration failed`,
    deleting: msg`Deleting`,
    deletion_failed: msg`Deletion failed`,
}
