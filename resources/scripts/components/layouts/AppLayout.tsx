import { openPages, usePageAccess } from '@/features/auth/page-access.ts'
import RestoreNotice from '@/features/node-changes/components/RestoreNotice.tsx'
import { useLocation } from '@tanstack/react-router'
import type { ReactNode } from 'react'

import { PAGE_FOOTER_ID } from '@/components/layouts/page-footer.ts'

import ContentContainer from '@/components/ui/ContentContainer.tsx'
import Header from '@/components/ui/Navigation/Header.tsx'
import {
    SidebarNavInput,
    normalizeNav,
} from '@/components/ui/Navigation/Navigation.types.ts'
import Sidebar from '@/components/ui/Navigation/Sidebar/Sidebar.tsx'
import SkipLink from '@/components/ui/Navigation/SkipLink.tsx'

interface Props {
    /**
     * A grouped `SidebarNav`, or a flat `Route[]` for simple screens. Pages
     * that the role can't open are left out.
     */
    routes: SidebarNavInput
    children?: ReactNode
}

/**
 * The shell: the sidebar and the top bar sit on the white page, and the page's
 * content sits in a recessed panel beside them (`bg-panel`, radius 12, an inset
 * 1px ring, 8px from the window's right and bottom edges). A page with its
 * buttons along the bottom reaches the window's edge instead, so that they stay
 * where they are however long the page is. The window scrolls, not the panel,
 * so `position: sticky` and scroll restoration keep working.
 */
const AppLayout = ({ routes, children }: Props) => {
    const canOpen = usePageAccess()
    const nav = openPages(normalizeNav(routes), canOpen)
    const isAdminArea = useLocation({
        select: ({ pathname }) => /^\/admin(\/|$)/.test(pathname),
    })

    return (
        <div className='bg-background flex min-h-[calc(100svh-var(--app-bar))] w-full min-w-0 pb-(--safe-bottom) has-data-[slot=page-footer-bar]:pb-0'>
            <SkipLink />
            <Sidebar nav={nav} />
            {/*
             * overflow-x-clip, not -hidden: `overflow-x: hidden` forces
             * `overflow-y` to compute to `auto`, which makes this div a scroll
             * container. Descendant `position: sticky` then binds to it instead
             * of the viewport — and since this div grows to fit its content and
             * never scrolls, sticky silently does nothing. `clip` leaves
             * overflow-y `visible`, so sticky headers work.
             */}
            <div
                data-vt-column
                className='bg-background flex min-w-0 grow flex-col overflow-x-clip'
            >
                <Header nav={nav} />
                <div className='bg-panel shadow-panel rounded-panel short:ml-2 mx-2 mt-2 mb-2 flex min-w-0 grow flex-col has-data-[slot=page-footer-bar]:mb-0 has-data-[slot=page-footer-bar]:rounded-b-none sm:mt-0 sm:ml-0'>
                    {/*
                     * The column is capped at 1200px and centered in the panel
                     * (not the viewport). The cap lives on the @container
                     * element so the pages' container queries measure the
                     * column they actually get.
                     */}
                    <main
                        id='content'
                        tabIndex={-1}
                        className='@container mx-auto w-full max-w-[1200px] min-w-0'
                    >
                        <ContentContainer>
                            {isAdminArea && <RestoreNotice />}
                            {children}
                        </ContentContainer>
                    </main>
                    <div
                        id={PAGE_FOOTER_ID}
                        className='sticky bottom-0 z-20 mt-auto'
                    />
                </div>
            </div>
        </div>
    )
}

export default AppLayout
