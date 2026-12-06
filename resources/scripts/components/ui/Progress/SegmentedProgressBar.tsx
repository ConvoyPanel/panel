import { cn } from '@/utils'
import { Progress } from '@base-ui/react/progress'
import { forwardRef } from 'react'

import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/Tooltip'

export interface Segment {
    value: number
    color: string
    label: string
}

interface SegmentedProgressBarProps extends Omit<Progress.Root.Props, 'value'> {
    segments: Segment[]
    value?: number | null
}

const SegmentedProgressBar = forwardRef<
    HTMLDivElement,
    SegmentedProgressBarProps
>(({ className, segments, value, ...props }, ref) => {
    let accumulated = 0
    const total = Math.min(
        segments.reduce((sum, segment) => sum + segment.value, 0),
        100
    )

    return (
        <Progress.Root
            ref={ref}
            value={value ?? total}
            className={cn(
                'bg-primary/10 relative h-2 w-full overflow-hidden rounded-full',
                className
            )}
            {...props}
        >
            <TooltipProvider>
                {segments.map((segment, index) => {
                    // Clipped to the track, so segments that add up to more
                    // than 100% cannot paint over the ones after them or
                    // past the end. The tooltip keeps the real figure.
                    const start = Math.min(accumulated, 100)
                    accumulated += Math.max(0, segment.value)
                    const width = Math.min(accumulated, 100) - start

                    return (
                        <Tooltip key={index}>
                            <TooltipTrigger asChild>
                                <Progress.Indicator
                                    className='absolute h-full transition-all'
                                    style={{
                                        left: `${start}%`,
                                        width: `${width}%`,
                                        backgroundColor: segment.color,
                                    }}
                                />
                            </TooltipTrigger>
                            <TooltipContent>
                                <p>
                                    {segment.label}: {segment.value.toFixed(1)}%
                                </p>
                            </TooltipContent>
                        </Tooltip>
                    )
                })}
            </TooltipProvider>
        </Progress.Root>
    )
})

SegmentedProgressBar.displayName = 'SegmentedProgressBar'

export default SegmentedProgressBar
