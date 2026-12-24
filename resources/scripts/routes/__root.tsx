import { QueryClient } from '@tanstack/react-query'
import { Outlet, createRootRouteWithContext } from '@tanstack/react-router'
import { NuqsAdapter } from 'nuqs/adapters/tanstack-router'

import ConfirmDialogProvider from '@/components/ui/AlertDialog/ConfirmDialogProvider.tsx'
import PageLine from '@/components/ui/Navigation/PageLine.tsx'
import { Toaster } from '@/components/ui/Toast'
import { TooltipProvider } from '@/components/ui/Tooltip'

export interface RouterContext {
    queryClient: QueryClient
}

export const Route = createRootRouteWithContext<RouterContext>()({
    component: RootComponent,
})

function RootComponent() {
    return (
        <NuqsAdapter>
            <TooltipProvider>
                <Toaster />
                <ConfirmDialogProvider />
                <Outlet />
                <PageLine />
            </TooltipProvider>
        </NuqsAdapter>
    )
}
