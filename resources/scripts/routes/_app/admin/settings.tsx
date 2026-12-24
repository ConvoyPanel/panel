import useTitle from '@/hooks/use-title.ts'
import { msg } from '@lingui/core/macro'
import { useLingui } from '@lingui/react/macro'
import {
    IconAdjustmentsHorizontal,
    IconAnchor,
    IconChartBar,
    IconGauge,
    IconKey,
    IconMail,
    IconRefresh,
    IconUserCog,
    IconUsersGroup,
    IconWorldSearch,
} from '@tabler/icons-react'
import { Outlet, createFileRoute } from '@tanstack/react-router'

import AppLayout from '@/components/layouts/AppLayout.tsx'

import { SidebarNav } from '@/components/ui/Navigation/Navigation.types.ts'

// One route per section, drilled in from the admin console. Only add an item
// here once its route file exists — a nav that points at nothing is how the
// client server tabs ended up declared-but-missing.
export const settingsNav: SidebarNav = {
    key: 'admin-settings',
    back: { label: msg`Admin`, to: '/admin' },
    context: {
        title: msg`Settings`,
        icon: IconAdjustmentsHorizontal,
        to: '/admin/settings',
    },
    groups: [
        {
            items: [
                {
                    icon: IconUserCog,
                    label: msg`Accounts`,
                    path: '/admin/settings/account',
                },
                {
                    icon: IconUsersGroup,
                    label: msg`Sharing`,
                    path: '/admin/settings/permissions',
                },
                {
                    icon: IconKey,
                    label: msg`Single sign-on`,
                    path: '/admin/settings/sign-in',
                },
                {
                    icon: IconMail,
                    label: msg`Mail`,
                    path: '/admin/settings/mail',
                },
                {
                    icon: IconAnchor,
                    label: msg`Anchor`,
                    path: '/admin/settings/anchor',
                },
                {
                    icon: IconGauge,
                    label: msg`Bandwidth`,
                    path: '/admin/settings/bandwidth',
                },
                {
                    icon: IconWorldSearch,
                    label: msg`Nameservers`,
                    path: '/admin/settings/nameservers',
                },
                {
                    icon: IconRefresh,
                    label: msg`Updates`,
                    path: '/admin/settings/updates',
                },
                {
                    icon: IconChartBar,
                    label: msg`Telemetry`,
                    path: '/admin/settings/telemetry',
                },
            ],
        },
    ],
}

const SettingsLayout = () => {
    const { t } = useLingui()
    useTitle(t`Settings`)

    return (
        <AppLayout routes={settingsNav}>
            <Outlet />
        </AppLayout>
    )
}

export const Route = createFileRoute('/_app/admin/settings')({
    component: SettingsLayout,
    staticData: {
        title: msg`Settings`,
        permission: 'settings.read',
    },
})
