import { useUser } from '@/features/auth/api.ts'
import useTitle from '@/hooks/use-title.ts'
import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import {
    IconAdjustmentsHorizontal,
    IconArrowsRightLeft,
    IconBolt,
    IconBox,
    IconCirclePlus,
    IconCopy,
    IconDatabase,
    IconDisc,
    IconKey,
    IconLayoutGrid,
    IconList,
    IconServer,
    IconShield,
    IconShieldCheck,
    IconTerminal2,
    IconUsers,
    IconWorld,
} from '@tabler/icons-react'
import { Outlet, createFileRoute } from '@tanstack/react-router'

import AppLayout from '@/components/layouts/AppLayout.tsx'

import {
    NavGroup,
    type Route as NavRoute,
    SidebarNav,
} from '@/components/ui/Navigation/Navigation.types.ts'

type Permission = App.Enums.Admin.AdminPermission

/**
 * Every admin section, with the permission that opens it, in the order and with
 * the icons of the redesign's admin nav (the Servers and Dashboard boards).
 *
 * Kept beside the item rather than resolved in the component, so the two cannot drift: a section
 * listed without a permission would be offered to a role that gets a 403 on it, which is worse
 * than not offering it at all.
 */
interface GatedItem extends NavRoute {
    permission: Permission
}

interface GatedGroup {
    label?: MessageDescriptor
    items: GatedItem[]
}

const sections: GatedGroup[] = [
    {
        items: [
            {
                icon: IconLayoutGrid,
                label: msg`Dashboard`,
                path: '/admin',
                activeOptions: { exact: true },
                permission: 'overview.read',
            },
        ],
    },
    {
        label: msg`Infrastructure`,
        items: [
            {
                icon: IconBox,
                label: msg`Nodes`,
                path: '/admin/nodes',
                permission: 'nodes.read',
            },
            {
                icon: IconArrowsRightLeft,
                label: msg`Relays`,
                path: '/admin/relays',
                permission: 'anchors.read',
            },
            {
                icon: IconServer,
                label: msg`Servers`,
                path: '/admin/servers',
                permission: 'servers.read',
            },
        ],
    },
    {
        label: msg`Provisioning`,
        items: [
            {
                icon: IconWorld,
                label: msg`IPAM`,
                path: '/admin/ipam',
                permission: 'address-block-groups.read',
            },
            {
                icon: IconDatabase,
                label: msg`Storage`,
                path: '/admin/storage',
                permission: 'nodes.read',
            },
            {
                icon: IconDisc,
                label: msg`Images`,
                path: '/admin/images',
                permission: 'image-groups.read',
            },
            {
                icon: IconTerminal2,
                label: msg`Provisioners`,
                path: '/admin/provisioners',
                permission: 'image-groups.read',
            },
            {
                icon: IconCirclePlus,
                label: msg`ISOs`,
                path: '/admin/isos',
                permission: 'isos.read',
            },
            {
                icon: IconCopy,
                label: msg`Server presets`,
                path: '/admin/server-presets',
                permission: 'servers.read',
            },
            {
                icon: IconShieldCheck,
                label: msg`Policies`,
                path: '/admin/policies',
                permission: 'servers.read',
            },
        ],
    },
    {
        label: msg`Administration`,
        items: [
            {
                icon: IconUsers,
                label: msg`Users`,
                path: '/admin/users',
                permission: 'users.read',
            },
            {
                icon: IconShield,
                label: msg`Roles`,
                path: '/admin/roles',
                permission: 'users.read',
            },
            {
                icon: IconKey,
                label: msg`API tokens`,
                path: '/admin/tokens',
                permission: 'tokens.manage',
            },
            {
                icon: IconBolt,
                label: msg`Webhooks`,
                path: '/admin/webhooks',
                // Webhooks are panel configuration: the API gates them on the
                // `settings` resource, reads on `.read` and changes on `.manage`.
                permission: 'settings.read',
            },
            {
                icon: IconList,
                label: msg`Audit log`,
                path: '/admin/audit-log',
                permission: 'audit-logs.read',
            },
            {
                icon: IconAdjustmentsHorizontal,
                label: msg`Settings`,
                path: '/admin/settings',
                permission: 'settings.read',
            },
        ],
    },
]

/**
 * `manage` implies `read` on the same resource, matching the server-side rule, so a role granted
 * only `nodes.manage` still gets the Nodes item.
 */
const grants = (held: Permission[], required: Permission): boolean => {
    if (held.includes(required)) return true

    const [resource, action] = required.split('.')

    return (
        action === 'read' && held.includes(`${resource}.manage` as Permission)
    )
}

export const adminNav = (held: Permission[]): SidebarNav => ({
    key: 'admin',
    groups: sections
        .map(
            (group): NavGroup => ({
                label: group.label,
                items: group.items
                    .filter(item => grants(held, item.permission))
                    .map(({ permission: _permission, ...item }) => item),
            })
        )
        .filter(group => group.items.length > 0),
})

const AdminDashboardLayout = () => {
    useTitle()

    const { data: user } = useUser()

    return (
        <AppLayout routes={adminNav(user?.adminPermissions ?? [])}>
            <Outlet />
        </AppLayout>
    )
}

export const Route = createFileRoute('/_app/admin/_dashboard')({
    component: AdminDashboardLayout,
    staticData: {
        title: msg`Dashboard`,
    },
})
