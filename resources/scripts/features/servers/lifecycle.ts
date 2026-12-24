import type { PowerAction } from '@/features/servers/state/api.ts'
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
 * Whether its VM still has the network of the node it was moved from, so that
 * nothing starts it until an administrator has finished the move.
 */
export const mustStayOff = (server: {
    isNetworkPending: boolean
    isSwitchPending: boolean
}) => server.isNetworkPending || server.isSwitchPending

/**
 * Whether the API takes a power command for this server. It refuses what would get
 * in the way of an install, a restore, a move or a deletion, and what would start a
 * VM that must stay off.
 */
export const allowsPower = (
    server: {
        lifecycle: App.Enums.Server.ServerLifecycle
        isNetworkPending: boolean
        isSwitchPending: boolean
    },
    action: PowerAction | 'reset'
) => {
    switch (server.lifecycle) {
        case 'ready':
        case 'migration_failed':
            return (
                !mustStayOff(server) ||
                action === 'shutdown' ||
                action === 'kill'
            )
        case 'install_failed':
            return action === 'shutdown' || action === 'kill'
        case 'restoring_backup':
            return action === 'kill'
        default:
            return false
    }
}

/** Whether the API deletes a server at this stage. */
export const canDelete = (lifecycle: App.Enums.Server.ServerLifecycle) =>
    lifecycle !== 'deleting' &&
    lifecycle !== 'migrating' &&
    lifecycle !== 'restoring_backup'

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
