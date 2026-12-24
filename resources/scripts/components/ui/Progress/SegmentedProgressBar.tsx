import { cn } from '@/utils'
import { formatNumber } from '@/utils/format.ts'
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

/**
 * A meter made of several fills laid end to end (storage by content type,
 * addresses by state). Same 4px track as `LinearProgressBar`. Each segment
 * passes its own color, a series color or a status color as a CSS value
 * (`var(--chart-disk)`).
 */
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
                'bg-segment relative h-1 w-full overflow-hidden rounded-[2px]',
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
                                    className='absolute h-full transition-[left,width] duration-500 ease-[cubic-bezier(0.65,0,0.35,1)] motion-reduce:transition-none'
                                    style={{
                                        left: `${start}%`,
                                        width: `${width}%`,
                                        backgroundColor: segment.color,
                                    }}
                                />
                            </TooltipTrigger>
                            <TooltipContent>
                                <p>
                                    {segment.label}:{' '}
                                    {formatNumber(segment.value, 1)}%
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
