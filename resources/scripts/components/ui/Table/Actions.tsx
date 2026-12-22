import { useLingui } from '@lingui/react/macro'
import { IconDots } from '@tabler/icons-react'
import { CellContext, ColumnDef } from '@tanstack/react-table'
import { ReactNode } from 'react'

import { Button } from '@/components/ui/Button'
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/DropdownMenu'

interface Props {
    children: ReactNode
    /**
     * Why this row has no actions, when that is a rule rather than an absence.
     *
     * A menu that opens onto nothing (or onto only the items that happen to be legal) reads as a
     * missing feature; a closed menu that says why reads as the rule it is. Given a reason, the
     * trigger is disabled and carries it as its tooltip and label.
     */
    disabledReason?: string
}

const Actions = ({ children, disabledReason }: Props) => {
    const { t } = useLingui()

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                {/* Icon-only and unoutlined (handoff, section 6). 28px, and pulled
                    8px into the row's 16px end inset so it sits 8px from the
                    card's edge, as on the boards. */}
                <Button
                    aria-label={disabledReason ?? t`Open menu`}
                    title={disabledReason}
                    disabled={!!disabledReason}
                    variant='ghost'
                    className='text-faint hover:text-foreground aria-expanded:text-foreground -mr-2 ml-auto flex size-7 rounded-[7px] p-0'
                >
                    <IconDots className='size-4' aria-hidden='true' />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align='end' className='w-40'>
                {children}
            </DropdownMenuContent>
        </DropdownMenu>
    )
}

export const actionsColumn = <TData,>(
    children: (data: CellContext<TData, any>) => ReactNode,
    /** Returns the reason this row's menu is closed, or undefined when it is open. */
    disabledReason?: (data: CellContext<TData, any>) => string | undefined
): ColumnDef<TData> => {
    return {
        id: 'actions',
        cell: data => {
            return (
                <Actions disabledReason={disabledReason?.(data)}>
                    {children(data)}
                </Actions>
            )
        },
        size: 40,
    }
}

export default Actions
