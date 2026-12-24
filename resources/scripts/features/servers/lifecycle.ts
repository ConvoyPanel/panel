import {
    type Deployment,
    DeploymentStatus,
    DeploymentType,
} from '@/features/servers/types'
import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import { differenceInHours } from 'date-fns'

/**
 * Whether a server can be used. One whose migration failed can: its guest is
 * still there, and only an admin has anything to do about the failure.
 */
export const isUsable = (lifecycle: App.Enums.Server.ServerLifecycle) =>
    lifecycle === 'ready' || lifecycle === 'migration_failed'

/**
 * Whether a list calls the server unavailable: it's ready by its record, but
 * its VM may be another one's.
 */
export const isUnavailable = (server: {
    lifecycle: App.Enums.Server.ServerLifecycle
    suspendedAt: unknown
    isGuestUnrecognized: boolean
}) =>
    server.isGuestUnrecognized &&
    !server.suspendedAt &&
    server.lifecycle === 'ready'

/**
 * Whether the server's last deployment is a rebuild that failed in the last
 * day. On a server that still runs what it ran before, an older one is no
 * longer news, and neither is one that somebody canceled.
 */
export const hasRebuildJustFailed = (
    deployment: Deployment | null | undefined
) =>
    deployment?.type === DeploymentType.Reinstall &&
    deployment.status === DeploymentStatus.Failed &&
    !deployment.steps.some(step => step.errorCode === 'canceled') &&
    deployment.completedAt !== null &&
    differenceInHours(new Date(), deployment.completedAt) < 24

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
