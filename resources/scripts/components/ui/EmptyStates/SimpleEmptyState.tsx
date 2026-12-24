import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import type { AdminPermission } from '@/features/roles/types.ts'
import { usePageNames } from '@/hooks/use-title.ts'
import { cn } from '@/utils'
import { ComponentProps, ReactNode } from 'react'

import { TablerIcon } from '@/lib/tabler.ts'

import {
    Empty,
    EmptyContent,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/Empty'
import { EmptyArt, type IsoSceneName } from '@/components/ui/Illustrations'
import { Heading } from '@/components/ui/Typography'

interface Props extends ComponentProps<'div'> {
    /**
     * Only drawn with `illustration={'none'}`, as a small tile: the
     * illustration is the empty state's picture everywhere else.
     */
    icon?: TablerIcon
    /**
     * The isometric scene above the heading. Pick the one for what is
     * missing, so empty states don't all look alike:
     *
     * - `server`: servers, guests to import
     * - `node`: nodes
     * - `backup`: backups
     * - `storage`: storage pools, disks and devices
     * - `disc`: ISOs, images, an empty drive
     * - `key`: SSH keys, API tokens and keys
     * - `shield`: firewall, roles
     * - `network`: addresses, block groups, interfaces
     * - `people`: users, sharing
     * - `link`: webhooks, relays
     * - `log`: activity, audit log, deliveries
     * - `migrate`: nowhere to move a server to
     * - `template`: presets
     * - `terminal`: provisioner scripts
     *
     * `stack` (the default) for anything else that is not there yet,
     * `search` for a search or filter that matched nothing, `alert` for a
     * list that failed to load. `none` for a small inline empty that should
     * not carry a picture. All of them are in `components/ui/Illustrations`.
     */
    illustration?: IsoSceneName | 'none'
    /** The message, as a heading: "No backups". */
    title: string
    /** One line with the next action: "Create a backup of this server." */
    description?: ReactNode
    /** 34px buttons, primary first. */
    action?: ReactNode
    /**
     * What the next action needs. An admin's role without it gets the title
     * alone, not a line about something it can't do.
     */
    permission?: AdminPermission
    /**
     * The whole page is this empty state (Empty board): it fills the content
     * area and centers in it. For a list with no records use `ListPage`, which
     * keeps the title. Leave the `Heading` and the toolbar out when you pass
     * it: the page's name comes with it, as an `h1` that shows on a
     * phone, where there are no breadcrumbs, and is for screen readers above.
     */
    page?: boolean
    /**
     * Renders the title as a heading of this level without changing the
     * layout, for an empty state that is the page's only title but sits in a
     * card (an auth screen's expired link). `page` implies 2.
     */
    headingLevel?: 1 | 2 | 3 | 4 | 5 | 6
}

/**
 * Where a page's heading is, on a phone. The breadcrumbs name the page above
 * that, so there it's for screen readers.
 */
const PageName = () => {
    const [name] = usePageNames()

    return name ? (
        <Heading
            className={
                'max-md:absolute max-md:inset-x-0 max-md:top-0 max-md:text-left md:sr-only'
            }
        >
            {name}
        </Heading>
    ) : null
}

/**
 * The empty state as one component: illustration, heading, one line, actions.
 * See `components/ui/Empty`.
 */
const SimpleEmptyState = ({
    icon: Icon,
    illustration = 'stack',
    title,
    description,
    action,
    permission,
    page = false,
    headingLevel = page ? 2 : undefined,
    className,
    ...props
}: Props) => {
    const isAllowed = useAdminPermission(permission)

    return (
        <Empty
            className={cn(
                // The content area's height: the 52px top bar, the panel's 8px
                // bottom margin and the column's 24px and 32px padding. The space
                // under the content lifts it above the middle, to where the Empty
                // board puts it.
                page &&
                    'relative min-h-[calc(100svh-7.25rem-var(--app-bar)-var(--safe-bottom))] py-0 pb-[90px]',
                className
            )}
            {...props}
        >
            {page && <PageName />}
            {illustration !== 'none' ? (
                <EmptyMedia>
                    <EmptyArt name={illustration} />
                </EmptyMedia>
            ) : (
                Icon && (
                    <EmptyMedia variant={'icon'}>
                        <Icon />
                    </EmptyMedia>
                )
            )}
            <EmptyHeader>
                <EmptyTitle as={headingLevel ? `h${headingLevel}` : 'div'}>
                    {title}
                </EmptyTitle>
                {isAllowed && description && (
                    <EmptyDescription>{description}</EmptyDescription>
                )}
            </EmptyHeader>
            {isAllowed && action && <EmptyContent>{action}</EmptyContent>}
        </Empty>
    )
}

export default SimpleEmptyState
