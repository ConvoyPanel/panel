import { cn } from '@/utils'
import { Tabs } from '@base-ui/react/tabs'
import { forwardRef } from 'react'

// The active-tab slab: one element parked behind the triggers that slides to
// the tab being activated, 300ms ease-out (Motion board, "Tab indicator"), the
// same slab and motion as SegmentedControl. It also takes the new tab's width,
// since tabs are as wide as their labels. Base UI hides it until the list has
// been measured, so the first paint lands in place rather than sliding in.
const TabsIndicator = forwardRef<HTMLSpanElement, Tabs.Indicator.Props>(
    ({ className, ...props }, ref) => (
        <Tabs.Indicator
            ref={ref}
            className={cn(
                'absolute top-0 left-0 h-[var(--active-tab-height)] w-[var(--active-tab-width)]',
                'translate-x-[var(--active-tab-left)] translate-y-[var(--active-tab-top)]',
                'rounded-tile bg-card dark:bg-hover shadow-[0_0_0_1px_rgba(0,6,46,0.14),0_1px_2px_rgba(0,0,0,0.08)] dark:shadow-[0_0_0_1px_var(--edge),0_1px_2px_rgba(0,0,0,0.4)]',
                'transition-[translate,width,height] duration-300 ease-[cubic-bezier(0.23,1,0.32,1)] motion-reduce:transition-none',
                className
            )}
            {...props}
        />
    )
)
TabsIndicator.displayName = 'TabsIndicator'

export default TabsIndicator
