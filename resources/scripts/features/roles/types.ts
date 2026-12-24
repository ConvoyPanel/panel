import type { I18n, MessageDescriptor } from '@lingui/core'
import { msg, t } from '@lingui/core/macro'
import { z } from 'zod'

/** A named set of admin permissions. An account holds zero or one. */
export type AdminRole = App.Data.Admin.AdminRoleData

export type AdminPermission = App.Enums.Admin.AdminPermission

/**
 * Every admin permission, worded.
 *
 * Typed `Record<AdminPermission, …>` so adding a case to the PHP enum without wording it
 * here fails the typecheck rather than rendering a raw `address-block-groups.manage` at somebody.
 */
export const adminPermissionLabels: Record<AdminPermission, MessageDescriptor> =
    {
        'overview.read': msg`Dashboard and updates`,
        'audit-logs.read': msg`Audit log`,
        'nodes.read': msg`View nodes and storage`,
        'nodes.manage': msg`Manage nodes and storage`,
        'servers.read': msg`View servers`,
        'servers.manage': msg`Manage servers`,
        'servers.power': msg`Power servers on and off`,
        'address-block-groups.read': msg`View IP address blocks`,
        'address-block-groups.manage': msg`Manage IP address blocks`,
        'image-groups.read': msg`View images`,
        'image-groups.manage': msg`Manage images`,
        'isos.read': msg`View ISOs`,
        'isos.manage': msg`Manage ISOs`,
        'users.read': msg`View accounts`,
        'users.manage': msg`Manage accounts and roles`,
        'users.impersonate': msg`Sign in as an account`,
        'anchors.read': msg`View anchors and relays`,
        'anchors.manage': msg`Manage anchors and relays`,
        'tokens.manage': msg`Manage panel API tokens`,
        'settings.read': msg`View settings`,
        'settings.manage': msg`Change settings`,
    }

/** Only where the label leaves a real question about what it opens up. */
export const adminPermissionDescriptions: Partial<
    Record<AdminPermission, MessageDescriptor>
> = {
    'servers.read': msg`Includes presets, and backup and firewall policies.`,
    'servers.power': msg`Without being able to change or delete them.`,
    'servers.manage': msg`Includes presets, and backup and firewall policies.`,
    'image-groups.read': msg`Includes provisioners.`,
    'image-groups.manage': msg`Includes provisioners.`,
    'users.impersonate': msg`Opens the panel as that customer.`,
    'tokens.manage': msg`A panel token can do everything this panel can.`,
    'settings.read': msg`Includes webhooks.`,
    'settings.manage': msg`Includes mail, accounts, guest access and webhooks.`,
}

export interface AdminPermissionGroup {
    label: MessageDescriptor
    permissions: AdminPermission[]
}

export const adminPermissionGroups: AdminPermissionGroup[] = [
    {
        label: msg`Overview`,
        permissions: ['overview.read', 'audit-logs.read'],
    },
    {
        label: msg`Servers`,
        permissions: ['servers.read', 'servers.power', 'servers.manage'],
    },
    {
        label: msg`Infrastructure`,
        permissions: [
            'nodes.read',
            'nodes.manage',
            'anchors.read',
            'anchors.manage',
            'address-block-groups.read',
            'address-block-groups.manage',
        ],
    },
    {
        label: msg`Provisioning`,
        permissions: [
            'image-groups.read',
            'image-groups.manage',
            'isos.read',
            'isos.manage',
        ],
    },
    {
        label: msg`Accounts`,
        permissions: ['users.read', 'users.manage', 'users.impersonate'],
    },
    {
        label: msg`Panel`,
        permissions: ['settings.read', 'settings.manage', 'tokens.manage'],
    },
]

/**
 * The built-in roles' descriptions, which a migration writes to the database in English. One that
 * an admin has reworded isn't here and shows as it is.
 */
const builtInDescriptions: Record<string, MessageDescriptor> = {
    'Full access to every part of the admin area.': msg`Full access to every part of the admin area.`,
    'Reads the fleet and restarts a customer server, without changing anything.': msg`Reads the fleet and restarts a customer server, without changing anything.`,
    'Manages accounts and reads what they own.': msg`Manages accounts and reads what they own.`,
    'Owns nodes and address space.': msg`Owns nodes and address space.`,
}

export const roleDescription = (i18n: I18n, role: AdminRole) => {
    const builtIn = role.isSystem
        ? builtInDescriptions[role.description ?? '']
        : undefined

    return builtIn ? i18n._(builtIn) : role.description
}

export const adminRoleSchema = z.object({
    name: z
        .string()
        .min(1, { error: () => t`A name is required` })
        .max(191),
    description: z.string().max(191).nullable(),
    // Membership is the backend's to police; this validates the shape.
    permissions: z.array(
        z.custom<AdminPermission>(value => typeof value === 'string')
    ),
})

export type AdminRoleInput = z.infer<typeof adminRoleSchema>
