/// <reference types="vite/client" />
import '@/app.css'
import type { AdminPermission } from '@/features/roles/types.ts'
import trackPageViews from '@/features/telemetry/page-views.ts'
import { ThemeProvider } from '@/providers/theme-provider.tsx'
import '@fontsource/geist-sans/400.css'
import '@fontsource/geist-sans/500.css'
import '@fontsource/geist-sans/600.css'
import { type MessageDescriptor, i18n } from '@lingui/core'
import { I18nProvider } from '@lingui/react'
import { QueryClientProvider } from '@tanstack/react-query'
import { ReactQueryDevtools } from '@tanstack/react-query-devtools'
import { RouterProvider, createRouter } from '@tanstack/react-router'
import React from 'react'
import ReactDOM from 'react-dom/client'

import { activateLocale } from '@/lib/i18n.ts'
import { installOverlayBack } from '@/lib/overlay-back.ts'
import { guardPageChunks } from '@/lib/page-chunks.ts'
import { installPageFocus } from '@/lib/page-focus.ts'
import { queryClient } from '@/lib/query-client.ts'
import { parseSearch, stringifySearch } from '@/lib/search-params.ts'
import { installRouteTransitions } from '@/lib/view-transitions.ts'

// Not loaded on demand like the pages: they are what shows when that fails.
import ErrorComponent from '@/components/ui/Navigation/ErrorPages/ErrorComponent.tsx'
import NotFoundComponent from '@/components/ui/Navigation/ErrorPages/NotFoundComponent.tsx'

import { routeTree } from './routeTree.gen'

const router = createRouter({
    routeTree,
    context: { queryClient },
    parseSearch,
    stringifySearch,
    // Hovering, focusing or touching a link loads the route's code and runs
    // its loaders, which is where the pages start their first queries
    // (lib/prefetch.ts). React Query decides what is fresh, not the router.
    defaultPreload: 'intent',
    defaultPreloadStaleTime: 0,
    // Back returns to where the page was scrolled to. The lists come from
    // React Query's cache, so their rows are there to scroll to.
    scrollRestoration: true,
    defaultNotFoundComponent: NotFoundComponent,
    defaultErrorComponent: ErrorComponent,
})

guardPageChunks(router)
trackPageViews(router)
installRouteTransitions(router, queryClient)
installPageFocus(router)
installOverlayBack(router)

declare module '@tanstack/react-router' {
    interface Register {
        router: typeof router
    }

    interface StaticDataRouteOption {
        title?: MessageDescriptor
        /** What an admin page's data needs (`features/auth/page-access.ts`). */
        permission?: AdminPermission
    }
}

// The server picks the language (App\Http\Middleware\SetLocale) and serves it as <html lang>.
void activateLocale(document.documentElement.lang).then(() =>
    ReactDOM.createRoot(document.getElementById('root') as HTMLElement).render(
        <React.StrictMode>
            <I18nProvider i18n={i18n}>
                <QueryClientProvider client={queryClient}>
                    <ThemeProvider storageKey='theme'>
                        <RouterProvider router={router} />
                    </ThemeProvider>
                    {import.meta.env.DEV && (
                        <ReactQueryDevtools buttonPosition='bottom-left' />
                    )}
                </QueryClientProvider>
            </I18nProvider>
        </React.StrictMode>
    )
)
