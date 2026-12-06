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

interface Props extends ComponentProps<'div'> {
    /**
     * Only drawn with `illustration={'none'}`, as a small tile: the
     * illustration is the empty state's picture everywhere else.
     */
    icon?: TablerIcon
    /**
     * The isometric scene above the heading. `stack` (the default) for
     * something that is not there yet, `search` for a search or filter that
     * matched nothing, `alert` for a list that failed to load. `none` for a
     * small inline empty that should not carry a picture.
     */
    illustration?: IsoSceneName | 'none'
    /** The message, as a heading: "No backups". */
    title: string
    /** One line with the next action: "Create a backup of this server." */
    description?: string
    /** 34px buttons, primary first. */
    action?: ReactNode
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
    ...props
}: Props) => (
    <Empty {...props}>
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
            <EmptyTitle>{title}</EmptyTitle>
            {description && <EmptyDescription>{description}</EmptyDescription>}
        </EmptyHeader>
        {action && <EmptyContent>{action}</EmptyContent>}
    </Empty>
)

export default SimpleEmptyState
