import useListMemory from '@/hooks/use-list-memory.ts'
import { cn } from '@/utils'
import { ComponentProps, ReactNode } from 'react'

import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import { Heading } from '@/components/ui/Typography'

interface Props {
    /** The page's title. Left out under a tab bar, which names the list. */
    title?: ReactNode
    /**
     * How many records there are. Leave it undefined while the list loads and
     * while a search or a filter narrows it.
     */
    count: number | undefined
    /** Nothing is here yet. Not for a list that failed to load. */
    isLoading: boolean
    /** What the page says when there are none. */
    empty: ComponentProps<typeof SimpleEmptyState>
    /** Mounted whatever the page shows: the first record can come from one. */
    dialogs?: ReactNode
    /** The toolbar and the list. */
    children?: ReactNode
}

/**
 * A page that is one list. The title stays where it is whatever the list has.
 * With no records the empty state is centered under it, and there is no search,
 * filter or table: there is nothing to search.
 *
 * A list that was empty the last time shows only its title while it loads, so
 * a toolbar and a gray table don't appear and go again.
 */
const ListPage = ({
    title,
    count,
    isLoading,
    empty,
    dialogs,
    children,
}: Props) => {
    const remembered = useListMemory(count)

    const content =
        count === 0 ? (
            <SimpleEmptyState
                headingLevel={2}
                {...empty}
                className={cn(
                    // The content area's height under the title: the 52px top
                    // bar, the panel's 8px bottom margin, the column's 24px and
                    // 32px padding, and the title's 32px and the 20px under it.
                    // The space under the content lifts it above the middle, to
                    // where the Empty board puts it.
                    title && 'min-h-[calc(100svh-10.5rem)] py-0 pb-[142px]',
                    empty.className
                )}
            />
        ) : isLoading && remembered === 0 ? null : (
            children
        )

    return (
        <>
            {title && <Heading>{title}</Heading>}
            {content}
            {dialogs}
        </>
    )
}

export default ListPage
