import type { MessageDescriptor } from '@lingui/core'
import { msg, t } from '@lingui/core/macro'
import { z } from 'zod'

/** One person's access to a server, as the owner sees it. */
export type Subuser = App.Data.Server.ServerSubuserData

export type ServerPermission = App.Enums.Server.ServerPermission

/**
 * Every permission, grouped the way the server's own sidebar is.
 *
 * The record is typed `Record<ServerPermission, …>` so adding a case to the PHP enum without
 * wording it here fails the typecheck rather than rendering a raw `settings.boot-order` at
 * somebody. Same contract the audit-event copy map has.
 */
export const permissionLabels: Record<ServerPermission, MessageDescriptor> = {
    'power.start': msg`Start`,
    'power.stop': msg`Shut down`,
    'power.restart': msg`Restart`,
    'power.kill': msg`Force off`,
    'console.session': msg`Open a console`,
    'console.configure': msg`Add a console device`,
    'statistics.read': msg`Graphs`,
    'activity.read': msg`Activity log`,
    'backup.read': msg`List backups`,
    'backup.create': msg`Take backups`,
    'backup.restore': msg`Restore backups`,
    'backup.delete': msg`Delete backups`,
    'backup.schedule': msg`Manage backup schedules`,
    'firewall.read': msg`View firewall rules`,
    'firewall.update': msg`Change firewall rules`,
    'settings.rename': msg`Rename`,
    'settings.boot-order': msg`Boot order`,
    'settings.media': msg`Mount ISOs`,
    'settings.network': msg`Nameservers`,
    'settings.auth': msg`Password and SSH keys`,
    'settings.reinstall': msg`Reinstall`,
}

/** What each permission actually lets them do, where the label alone leaves a real question. */
export const permissionDescriptions: Partial<
    Record<ServerPermission, MessageDescriptor>
> = {
    'power.kill': msg`Cuts power without letting the OS shut down.`,
    'backup.restore': msg`Overwrites the disk with an earlier backup.`,
    'backup.schedule': msg`Adds schedules, and changes policies as far as your administrator allows.`,
    'settings.auth': msg`Sets the credentials for signing in to the OS.`,
    'settings.reinstall': msg`Erases the disk and installs a fresh OS.`,
}

export interface PermissionGroup {
    label: MessageDescriptor
    permissions: ServerPermission[]
}

export const permissionGroups: PermissionGroup[] = [
    {
        label: msg`Power`,
        permissions: [
            'power.start',
            'power.stop',
            'power.restart',
            'power.kill',
        ],
    },
    {
        label: msg`Console`,
        permissions: ['console.session', 'console.configure'],
    },
    {
        label: msg`Monitoring`,
        permissions: ['statistics.read', 'activity.read'],
    },
    {
        label: msg`Backups`,
        permissions: [
            'backup.read',
            'backup.create',
            'backup.restore',
            'backup.delete',
            'backup.schedule',
        ],
    },
    {
        label: msg`Firewall`,
        permissions: ['firewall.read', 'firewall.update'],
    },
    {
        label: msg`Settings`,
        permissions: [
            'settings.rename',
            'settings.boot-order',
            'settings.media',
            'settings.network',
            'settings.auth',
            'settings.reinstall',
        ],
    },
]

/**
 * The catalog is the backend's, so this validates the shape rather than the membership: an
 * unknown value is refused there, with the message that belongs to it.
 */
const permissionList = z.array(
    z.custom<ServerPermission>(value => typeof value === 'string')
)

export const subuserPermissionsSchema = z.object({
    // Only for the dialog: the permissions are what's sent.
    level: z.enum(['full', 'power', 'view', 'custom'], {
        error: () => t`Choose what they can do`,
    }),
    permissions: permissionList,
})

export const shareServerSchema = subuserPermissionsSchema.extend({
    email: z.email({ error: () => t`Enter a valid email address` }).max(191),
})

export type ShareServerInput = z.infer<typeof shareServerSchema>
export type SubuserPermissionsInput = z.infer<typeof subuserPermissionsSchema>
