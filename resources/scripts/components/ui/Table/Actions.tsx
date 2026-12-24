import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import type { AdminPermission } from '@/features/roles/types.ts'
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

import { useRowName } from './row-name.ts'

interface Props {
    children: ReactNode
    /** What the actions are for, outside a table's rows (which say it). */
    name?: string
    /**
     * Why this row has no actions, when that is a rule rather than an absence.
     *
     * A menu that opens onto nothing (or onto only the items that happen to be legal) reads as a
     * missing feature; a closed menu that says why reads as the rule it is. Given a reason, the
     * trigger is disabled and carries it as its tooltip and label.
     */
    disabledReason?: string
    /** What the whole menu needs. An admin's role without it gets no menu. */
    permission?: AdminPermission | AdminPermission[]
}

const Actions = ({
    children,
    name: givenName,
    disabledReason,
    permission,
}: Props) => {
    const { t } = useLingui()
    const row = useRowName()
    const name = givenName ?? row
    const isAllowed = useAdminPermission(permission)

    if (!isAllowed) return null

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                {/* Icon-only and unoutlined (handoff, section 6). 28px, and pulled
                    8px into the row's 16px end inset so it sits 8px from the
                    card's edge, as on the boards. */}
                <Button
                    aria-label={
                        disabledReason ??
                        (name ? t`Actions for ${name}` : t`Open menu`)
                    }
                    title={disabledReason}
                    disabled={!!disabledReason}
                    variant='ghost'
                    className='text-faint hover:text-foreground aria-expanded:text-foreground -mr-2 ml-auto flex size-7 rounded-[7px] p-0'
                >
                    <IconDots className='size-4' aria-hidden='true' />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align='end'>{children}</DropdownMenuContent>
        </DropdownMenu>
    )
}

export const actionsColumn = <TData,>(
    children: (data: CellContext<TData, any>) => ReactNode,
    {
        disabledReason,
        permission,
    }: Pick<Props, 'permission'> & {
        /** Returns the reason this row's menu is closed, or undefined when it is open. */
        disabledReason?: (data: CellContext<TData, any>) => string | undefined
    } = {}
): ColumnDef<TData> => {
    return {
        id: 'actions',
        cell: data => {
            return (
                <Actions
                    permission={permission}
                    disabledReason={disabledReason?.(data)}
                >
                    {children(data)}
                </Actions>
            )
        },
        size: 40,
    }
}

export default Actions
