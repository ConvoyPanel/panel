import {
    type ServerPermission,
    permissionGroups,
} from '@/features/subusers/types.ts'
import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'

export type AccessLevel = 'full' | 'power' | 'view' | 'custom'

/** What each level grants. Custom is the boxes themselves. */
export const accessLevelPermissions: Record<
    Exclude<AccessLevel, 'custom'>,
    ServerPermission[]
> = {
    full: permissionGroups.flatMap(group => group.permissions),
    power: [
        'power.start',
        'power.stop',
        'power.restart',
        'power.kill',
        'console.session',
        'statistics.read',
        'activity.read',
    ],
    view: ['statistics.read', 'activity.read', 'backup.read', 'firewall.read'],
}

export const accessLevels: Record<
    AccessLevel,
    { label: MessageDescriptor; description: MessageDescriptor }
> = {
    full: {
        label: msg`Full access`,
        description: msg`Everything you can do, except sharing the server`,
    },
    power: {
        label: msg`Power and console`,
        description: msg`Start, restart, shut down, the console, graphs and activity`,
    },
    view: {
        label: msg`View only`,
        description: msg`Graphs, activity, the list of backups and firewall rules`,
    },
    custom: {
        label: msg({ message: 'Custom', context: 'access to a server' }),
        description: msg`Pick each permission yourself`,
    },
}

/** The level whose permissions these are, or custom. */
export const accessLevelOf = (permissions: ServerPermission[]): AccessLevel => {
    const levels = Object.entries(accessLevelPermissions) as [
        keyof typeof accessLevelPermissions,
        ServerPermission[],
    ][]

    return (
        levels.find(
            ([, granted]) =>
                granted.length === permissions.length &&
                granted.every(permission => permissions.includes(permission))
        )?.[0] ?? 'custom'
    )
}
