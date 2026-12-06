import { cn } from '@/utils'
import { Tabs } from '@base-ui/react/tabs'
import { forwardRef } from 'react'

const TabsTrigger = forwardRef<HTMLElement, Tabs.Tab.Props>(
    ({ className, ...props }, ref) => (
        <Tabs.Tab
            ref={ref}
            // A segment of the track: 13px medium, secondary until active.
            // Upstream's variant/orientation `group-data-*` matrix is left
            // out; nothing here uses the line variant or vertical tabs.
            //
            // The active background and shadow are not here: they belong to the
            // TabsIndicator slab TabsList parks behind the triggers, so the
            // active state slides between tabs instead of cross-fading. Only the
            // text colour changes per trigger.
            className={cn(
                'rounded-tile text-hint text-muted-foreground relative inline-flex h-full flex-1 items-center justify-center gap-1.5 px-3 font-medium whitespace-nowrap transition-[color,box-shadow] duration-150 ease-out motion-reduce:transition-none',
                'hover:text-foreground data-active:text-foreground',
                'focus-visible:shadow-focus outline-none',
                'disabled:text-placeholder aria-disabled:text-placeholder disabled:pointer-events-none aria-disabled:pointer-events-none',
                "[&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg:not([class*='size-'])]:size-3.5",
                className
            )}
            {...props}
        />
    )
)
TabsTrigger.displayName = 'TabsTrigger'

export default TabsTrigger
