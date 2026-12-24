import useTitle from '@/hooks/use-title.ts'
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

import { SidebarNav } from '@/components/ui/Navigation/Navigation.types.ts'

/**
 * Every admin section, in the order and with the icons of the redesign's admin
 * nav (the Servers and Dashboard boards). A role sees the ones it can open,
 * which their routes say (`features/auth/page-access.ts`).
 */
export const adminNav: SidebarNav = {
    key: 'admin',
    groups: [
        {
            items: [
                {
                    icon: IconLayoutGrid,
                    label: msg`Dashboard`,
                    path: '/admin',
                    activeOptions: { exact: true },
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
                },
                {
                    icon: IconArrowsRightLeft,
                    label: msg`Relays`,
                    path: '/admin/relays',
                },
                {
                    icon: IconServer,
                    label: msg`Servers`,
                    path: '/admin/servers',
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
                },
                {
                    icon: IconDatabase,
                    label: msg`Storage`,
                    path: '/admin/storage',
                },
                {
                    icon: IconDisc,
                    label: msg`Images`,
                    path: '/admin/images',
                },
                {
                    icon: IconTerminal2,
                    label: msg`Provisioners`,
                    path: '/admin/provisioners',
                },
                {
                    icon: IconCirclePlus,
                    label: msg`ISOs`,
                    path: '/admin/isos',
                },
                {
                    icon: IconCopy,
                    label: msg`Server presets`,
                    path: '/admin/server-presets',
                },
                {
                    icon: IconShieldCheck,
                    label: msg`Policies`,
                    path: '/admin/policies',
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
                },
                {
                    icon: IconShield,
                    label: msg`Roles`,
                    path: '/admin/roles',
                },
                {
                    icon: IconKey,
                    label: msg`API tokens`,
                    path: '/admin/tokens',
                },
                {
                    icon: IconBolt,
                    label: msg`Webhooks`,
                    path: '/admin/webhooks',
                },
                {
                    icon: IconList,
                    label: msg`Audit log`,
                    path: '/admin/audit-log',
                },
                {
                    icon: IconAdjustmentsHorizontal,
                    label: msg`Settings`,
                    path: '/admin/settings',
                },
            ],
        },
    ],
}

const AdminDashboardLayout = () => {
    useTitle()

    return (
        <AppLayout routes={adminNav}>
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
