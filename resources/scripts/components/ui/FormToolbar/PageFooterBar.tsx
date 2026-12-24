import { ReactNode, useEffect, useState } from 'react'
import { createPortal } from 'react-dom'

import { PAGE_FOOTER_ID } from '@/components/layouts/page-footer.ts'

interface Props {
    /** The buttons, as one group on each side. */
    children: ReactNode
}

/**
 * A full-page form's buttons in a glass band along the window's bottom edge,
 * in one place however long the page is. They take a second line where one
 * isn't wide enough.
 *
 * It renders outside the form, so a submit button in it names the form by id.
 */
const PageFooterBar = ({ children }: Props) => {
    const [slot, setSlot] = useState<HTMLElement | null>(null)

    useEffect(() => setSlot(document.getElementById(PAGE_FOOTER_ID)), [])

    return (
        slot &&
        createPortal(
            <div
                data-slot={'page-footer-bar'}
                className={
                    'rounded-b-panel mx-px mb-px bg-(--glass) px-4 pb-[env(safe-area-inset-bottom)] shadow-[inset_0_1px_0_var(--hairline)] backdrop-blur-[18px] backdrop-saturate-[170%] sm:px-8'
                }
            >
                <div
                    className={
                        'mx-auto flex min-h-14 max-w-[920px] flex-wrap items-center justify-between gap-2 py-2'
                    }
                >
                    {children}
                </div>
            </div>,
            slot
        )
    )
}

export default PageFooterBar
