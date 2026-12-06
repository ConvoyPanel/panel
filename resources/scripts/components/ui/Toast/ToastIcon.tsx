import { cn } from '@/utils'
import {
    IconCheck,
    IconExclamationMark,
    IconInfoSmall,
} from '@tabler/icons-react'
import { ReactNode } from 'react'

import Spinner from '@/components/ui/Spinner.tsx'

/*
 * The status mark (Frost board): an 18px dot in the status colour with a white
 * glyph, the only colour on the card. Keyed off the `type` passed to
 * `toast.add()`. An unrecognised (or absent) type renders nothing, which is
 * how a plain untyped toast stays icon-less.
 */
const glyph = 'size-2.5 text-white'

const marks: Record<string, { className: string; icon: ReactNode }> = {
    success: {
        className: 'bg-success',
        icon: <IconCheck className={glyph} stroke={4} />,
    },
    info: {
        className: 'bg-focus',
        icon: <IconInfoSmall className={'size-4 text-white'} stroke={3} />,
    },
    warning: {
        className: 'bg-warning',
        icon: <IconExclamationMark className={glyph} stroke={4} />,
    },
    error: {
        className: 'bg-danger',
        icon: <IconExclamationMark className={glyph} stroke={4} />,
    },
}

const ToastIcon = ({ type }: { type: string | undefined }) => {
    if (type === 'loading') {
        return (
            <span
                data-slot={'toast-icon'}
                aria-hidden={'true'}
                className={
                    'text-muted-foreground flex size-[18px] shrink-0 items-center justify-center [&_svg]:size-4'
                }
            >
                <Spinner />
            </span>
        )
    }

    const mark = type ? marks[type] : undefined

    if (!mark) {
        return null
    }

    return (
        <span
            data-slot={'toast-icon'}
            aria-hidden={'true'}
            className={cn(
                'flex size-[18px] shrink-0 items-center justify-center rounded-full',
                mark.className
            )}
        >
            {mark.icon}
        </span>
    )
}
ToastIcon.displayName = 'ToastIcon'

export default ToastIcon
