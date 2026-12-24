import { cn } from '@/utils'
import { IconSearch } from '@tabler/icons-react'
import { ComponentProps } from 'react'

/**
 * The search row at the top of a picker popover (Pickers board): 40px, the
 * glass showing through, a hairline under it. For a list driven by cmdk use
 * `CommandInput`, which draws the same row. Its text is 16px below `md`, like
 * `fieldText`, so iOS does not zoom into the page when it takes focus.
 */
const PopoverSearch = ({
    className,
    ...props
}: Omit<ComponentProps<'input'>, 'type'>) => (
    <div
        data-slot={'popover-search'}
        className={
            'border-hairline text-faint flex h-10 shrink-0 items-center gap-2 border-b px-3'
        }
    >
        <IconSearch aria-hidden className={'size-[15px] shrink-0'} stroke={2} />
        <input
            type={'search'}
            autoComplete={'off'}
            className={cn(
                'text-foreground placeholder:text-faint h-full min-w-0 flex-1 bg-transparent text-base outline-none md:text-sm pointer-coarse:text-base [&::-webkit-search-cancel-button]:hidden',
                className
            )}
            {...props}
        />
    </div>
)

/**
 * The scrolling list under the search row, 4px in from the edges. Give it a
 * height (`h-[260px]`) when the popover should not resize as the list
 * filters; two of them side by side in a grid make the image picker's panes.
 */
const PopoverBody = ({ className, ...props }: ComponentProps<'div'>) => (
    <div
        data-slot={'popover-body'}
        className={cn(
            'flex min-h-0 flex-1 flex-col gap-px overflow-y-auto overscroll-contain p-1',
            className
        )}
        {...props}
    />
)

/**
 * The row under the list: a count on the left, a quiet action on the right
 * ("12 presets", "Manage presets"). 40px with a hairline above.
 */
const PopoverFooter = ({ className, ...props }: ComponentProps<'div'>) => (
    <div
        data-slot={'popover-footer'}
        className={cn(
            'border-hairline text-hint text-muted-foreground flex h-10 shrink-0 items-center justify-between gap-2 border-t pr-1.5 pl-3 tabular-nums',
            className
        )}
        {...props}
    />
)

/**
 * A row in a `PopoverBody` list that is not driven by cmdk: the same 8px
 * radius, padding and highlight as `CommandItem`. Mark the picked row with
 * `data-selected`.
 */
const popoverItemClassName =
    'text-foreground data-selected:bg-foreground/7 hover:bg-foreground/7 focus-visible:bg-foreground/7 rounded-control flex w-full pointer-coarse:min-h-11 shrink-0 cursor-default items-center gap-2.5 px-2 py-1.5 text-left outline-none disabled:pointer-events-none disabled:opacity-50'

export { PopoverSearch, PopoverBody, PopoverFooter, popoverItemClassName }
