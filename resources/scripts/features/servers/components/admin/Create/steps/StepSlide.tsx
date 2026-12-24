import { cn } from '@/utils'
import { type ReactNode, useState } from 'react'

/**
 * The step on screen, coming in from the side it is on: the right going
 * forward, the left going back. The first one a page opens on stays put.
 */
const StepSlide = ({
    step,
    children,
}: {
    step: number
    children: ReactNode
}) => {
    const [shown, setShown] = useState({ step, from: step })
    if (shown.step !== step) setShown({ step, from: shown.step })

    const direction = Math.sign(step - shown.from)

    return (
        <div
            key={step}
            className={cn(
                'flex min-w-0 flex-col gap-5',
                direction !== 0 &&
                    'animate-in fade-in-40 ease-drawer duration-240 motion-reduce:animate-none',
                direction > 0 && 'slide-in-from-right-6',
                direction < 0 && 'slide-in-from-left-6'
            )}
        >
            {children}
        </div>
    )
}

export default StepSlide
