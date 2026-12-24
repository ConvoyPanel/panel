import { Trans, useLingui } from '@lingui/react/macro'
import { MouseEvent, ReactNode } from 'react'

import { Button } from '@/components/ui/Button'
import { CardFooter } from '@/components/ui/Card'

/**
 * Back to the top of the list the footer belongs to, when that is above the
 * window: the next page starts with its first row.
 */
const showListTop = (footer: Element) => {
    const list = footer.closest('[data-slot=card]')
    const padding = getComputedStyle(document.documentElement).scrollPaddingTop

    if (list && list.getBoundingClientRect().top < (parseFloat(padding) || 0)) {
        list.scrollIntoView({ block: 'start' })
    }
}

interface PaginationFooterProps {
    /** 1-based. */
    page: number
    perPage: number
    /** Records across every page. */
    total: number
    /** Defaults to `ceil(total / perPage)`. */
    pageCount?: number
    onPageChange: (page: number) => void
    /** Extra controls before Previous, such as a rows-per-page select. */
    children?: ReactNode
}

/**
 * Paging as a tray footer: "1 to 12 of 128" on the left, Previous and Next as
 * 28px secondary buttons on the right. Goes last inside the `Card` that holds
 * the list. Renders nothing when everything fits on one page. `DataTable` renders it for you; a hand-built list (the audit log)
 * uses it directly.
 */
const PaginationFooter = ({
    page,
    perPage,
    total,
    pageCount,
    onPageChange,
    children,
}: PaginationFooterProps) => {
    const { t, i18n } = useLingui()
    const pages = pageCount ?? Math.max(1, Math.ceil(total / perPage))
    const from = total === 0 ? 0 : (page - 1) * perPage + 1
    const to = Math.min(page * perPage, total)

    // One page has nothing to page through: no footer, as on the Nodes board,
    // rather than "1 to 6 of 6" over two disabled buttons.
    if (pages <= 1 && page <= 1) {
        return null
    }

    const first = i18n.number(from)
    const last = i18n.number(to)
    const count = i18n.number(total)

    const turnTo = (event: MouseEvent, target: number) => {
        onPageChange(target)
        showListTop(event.currentTarget as Element)
    }

    return (
        <CardFooter>
            <span>{total > 0 && t`${first} to ${last} of ${count}`}</span>
            <div className={'flex items-center gap-2'}>
                {children}
                <Button
                    variant={'outline'}
                    onClick={event => turnTo(event, page - 1)}
                    disabled={page <= 1}
                >
                    <Trans>Previous</Trans>
                </Button>
                <Button
                    variant={'outline'}
                    onClick={event => turnTo(event, page + 1)}
                    disabled={page >= pages}
                >
                    <Trans>Next</Trans>
                </Button>
            </div>
        </CardFooter>
    )
}

export default PaginationFooter
