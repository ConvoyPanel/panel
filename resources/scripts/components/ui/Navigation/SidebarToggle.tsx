import { useLingui } from '@lingui/react/macro'
import { IconMenu2 } from '@tabler/icons-react'
import { useState } from 'react'

import { SidebarNav } from '@/components/ui/Navigation/Navigation.types.ts'
import BrandLink from '@/components/ui/Navigation/Sidebar/BrandLink.tsx'
import SidebarContent from '@/components/ui/Navigation/Sidebar/SidebarContent.tsx'
import { Sheet, SheetContent, SheetTrigger } from '@/components/ui/Sheet'

interface Props {
    nav: SidebarNav
}

/**
 * Below `sm`, and on a phone on its side, the sidebar is a drawer from the left, opened from the top bar.
 * Inside it is the same sidebar: mark, context block, groups, with the
 * desktop sidebar's padding.
 */
const SidebarToggle = ({ nav }: Props) => {
    const { t } = useLingui()
    const [open, setOpen] = useState(false)

    return (
        <Sheet open={open} onOpenChange={setOpen}>
            <SheetTrigger
                render={
                    <button
                        type='button'
                        aria-label={t`Open menu`}
                        className='text-muted-foreground hover:text-foreground focus-visible:shadow-focus short:grid -ml-1.5 grid size-8 shrink-0 place-items-center rounded-[7px] outline-none sm:hidden'
                    >
                        <IconMenu2
                            aria-hidden
                            className='size-5'
                            stroke={1.75}
                        />
                    </button>
                }
            />
            <SheetContent
                side='left'
                // The close button on the logo's line.
                className='bg-background flex w-64 max-w-[85vw] flex-col gap-4 border-r-0 pt-3.5 pr-2.5 pb-[max(0.625rem,var(--safe-bottom))] pl-[max(0.625rem,var(--safe-left))] **:data-[slot=sheet-corner-close]:top-3'
            >
                <BrandLink />
                <nav
                    data-main-nav
                    aria-label={t`Main`}
                    className='no-scrollbar scroll-fade-y -mx-2.5 -my-1 flex min-h-0 flex-1 flex-col overflow-y-auto px-2.5 py-1'
                >
                    <SidebarContent
                        nav={nav}
                        onNavigate={() => setOpen(false)}
                    />
                </nav>
            </SheetContent>
        </Sheet>
    )
}

export default SidebarToggle
