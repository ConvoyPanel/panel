import { useUser } from '@/features/auth/api.ts'
import useTitle from '@/hooks/use-title.ts'
import {
    IconAdjustmentsHorizontal,
    IconArrowsRightLeft,
    IconBolt,
    IconBox,
    IconCirclePlus,
    IconCopy,
    IconDatabase,
    IconDisc,
    IconHistory,
    IconKey,
    IconLayoutGrid,
    IconList,
    IconScan,
    IconServer,
    IconShield,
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
    label?: string
    items: GatedItem[]
}

const sections: GatedGroup[] = [
    {
        items: [
            {
                icon: IconLayoutGrid,
                label: 'Dashboard',
                path: '/admin',
                activeOptions: { exact: true },
                permission: 'overview.read',
            },
        ],
    },
    {
        label: 'Infrastructure',
        items: [
            {
                icon: IconBox,
                label: 'Nodes',
                path: '/admin/nodes',
                permission: 'nodes.read',
            },
            {
                icon: IconArrowsRightLeft,
                label: 'Relays',
                path: '/admin/relays',
                permission: 'anchors.read',
            },
            {
                icon: IconServer,
                label: 'Servers',
                path: '/admin/servers',
                permission: 'servers.read',
            },
            {
                icon: IconScan,
                label: 'Unmanaged guests',
                path: '/admin/adoptable-guests',
                // Adoption is the only thing this screen does, so it is gated on
                // the permission that can act rather than the one that can look.
                permission: 'servers.manage',
            },
        ],
    },
    {
        label: 'Provisioning',
        items: [
            {
                icon: IconWorld,
                label: 'IPAM',
                path: '/admin/ipam',
                permission: 'address-block-groups.read',
            },
            {
                icon: IconDatabase,
                label: 'Storage',
                path: '/admin/storage',
                permission: 'nodes.read',
            },
            {
                icon: IconDisc,
                label: 'Images',
                path: '/admin/images',
                permission: 'image-groups.read',
            },
            {
                icon: IconTerminal2,
                label: 'Provisioners',
                path: '/admin/provisioners',
                permission: 'image-groups.read',
            },
            {
                icon: IconCirclePlus,
                label: 'ISOs',
                path: '/admin/isos',
                permission: 'isos.read',
            },
            {
                icon: IconCopy,
                label: 'Server presets',
                path: '/admin/server-presets',
                permission: 'servers.read',
            },
            {
                icon: IconHistory,
                label: 'Backup policies',
                path: '/admin/backup-policies',
                permission: 'servers.read',
            },
        ],
    },
    {
        label: 'Administration',
        items: [
            {
                icon: IconUsers,
                label: 'Users',
                path: '/admin/users',
                permission: 'users.read',
            },
            {
                icon: IconShield,
                label: 'Roles',
                path: '/admin/roles',
                permission: 'users.read',
            },
            {
                icon: IconKey,
                label: 'API tokens',
                path: '/admin/tokens',
                permission: 'tokens.manage',
            },
            {
                icon: IconBolt,
                label: 'Webhooks',
                path: '/admin/webhooks',
                // Webhooks are panel configuration: the API gates them on the
                // `settings` resource, reads on `.read` and changes on `.manage`.
                permission: 'settings.read',
            },
            {
                icon: IconList,
                label: 'Audit log',
                path: '/admin/audit-log',
                permission: 'audit-logs.read',
            },
            {
                icon: IconAdjustmentsHorizontal,
                label: 'Settings',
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

const navFor = (held: Permission[]): SidebarNav => ({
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
        <AppLayout routes={navFor(user?.adminPermissions ?? [])}>
            <Outlet />
        </AppLayout>
    )
}

export const Route = createFileRoute('/_app/admin/_dashboard')({
    component: AdminDashboardLayout,
    staticData: {
        title: 'Dashboard',
    },
})
