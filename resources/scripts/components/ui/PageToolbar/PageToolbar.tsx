import { cn } from '@/utils'
import { useLingui } from '@lingui/react/macro'
import { IconDots } from '@tabler/icons-react'
import { ComponentPropsWithoutRef, ReactNode } from 'react'

import { Button } from '@/components/ui/Button'
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/DropdownMenu'

export interface ToolbarAction {
    label: string
    onClick: () => void
    isDestructive?: boolean
    disabled?: boolean
}

interface PageToolbarProps extends ComponentPropsWithoutRef<'div'> {
    /** Buttons, menus and dialogs that act on the page. Right-aligned. */
    actions?: ReactNode
    /**
     * What the page can do that is rarely wanted, or can't be undone: Suspend,
     * Delete. Buttons before `actions`, and on a phone a ⋯ menu after them, so
     * Delete isn't the first thing under a thumb.
     */
    secondaryActions?: ToolbarAction[]
}

/**
 * The row of page-level controls that sits *under* a `Heading`, never beside
 * it. Deliberately the same shape as `DataTableToolbar` — filters (children)
 * left, actions right — so a page whose content is a table and a page whose
 * content is a card list put their buttons in the same place, at the same
 * height, on every screen.
 */
const PageToolbar = ({
    actions,
    secondaryActions = [],
    className,
    children,
    ...props
}: PageToolbarProps) => (
    <div
        className={cn('flex flex-wrap items-center gap-3', className)}
        {...props}
    >
        {/* On a phone the filters take a row of their own and the actions
            wrap under them, so a search field is never squeezed beside a
            button with its placeholder cut off. Either group is hidden when
            empty, or when all it has is a list of no notices, so it never
            wraps onto a blank line of its own. */}
        <div className='flex min-w-0 flex-1 flex-wrap items-center gap-3 empty:hidden has-[>[data-slot=notice-list]:empty:only-child]:hidden max-sm:basis-full'>
            {children}
        </div>
        <div className='ml-auto flex min-w-0 flex-wrap items-center justify-end gap-2 empty:hidden max-sm:has-data-[slot=phone-actions]:basis-full max-sm:has-data-[slot=phone-actions]:flex-nowrap'>
            {secondaryActions.map(action => (
                <Button
                    key={action.label}
                    variant={
                        action.isDestructive ? 'destructiveOutline' : 'outline'
                    }
                    className='max-sm:hidden'
                    disabled={action.disabled}
                    onClick={action.onClick}
                >
                    {action.label}
                </Button>
            ))}
            {actions}
            {secondaryActions.length > 0 && (
                <SecondaryMenu actions={secondaryActions} />
            )}
        </div>
    </div>
)

const SecondaryMenu = ({ actions }: { actions: ToolbarAction[] }) => {
    const { t } = useLingui()

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    variant='outline'
                    size='icon'
                    className='sm:hidden'
                    aria-label={t`More actions`}
                >
                    <IconDots className='size-4' aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align='end' className='min-w-40'>
                {actions.map(action => (
                    <DropdownMenuItem
                        key={action.label}
                        variant={
                            action.isDestructive ? 'destructive' : 'default'
                        }
                        disabled={action.disabled}
                        onClick={action.onClick}
                    >
                        {action.label}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    )
}

export default PageToolbar
