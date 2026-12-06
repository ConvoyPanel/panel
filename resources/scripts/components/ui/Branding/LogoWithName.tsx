import { cn } from '@/utils'
import { ComponentProps } from 'react'

import Logo from '@/components/ui/Branding/Logo.tsx'

interface Props extends ComponentProps<'div'> {
    /** Fade the wordmark out and leave the mark, as the collapsed sidebar does. */
    nameHidden?: boolean
}

/**
 * The Convoy mark at 18px beside the wordmark (15px, 600, -0.01em). 600 is the
 * wordmark's alone; nothing else in the app goes above 500.
 */
const LogoWithName = ({ nameHidden, className, ...props }: Props) => {
    return (
        <div
            className={cn(
                'text-foreground flex h-6 items-center gap-[9px]',
                className
            )}
            {...props}
        >
            <Logo aria-hidden className={'size-[18px] shrink-0'} />
            <span
                className={cn(
                    'text-[15px] leading-5 font-semibold tracking-[-0.01em] whitespace-nowrap transition-opacity duration-140 motion-reduce:transition-none',
                    nameHidden && 'opacity-0'
                )}
            >
                Convoy
            </span>
        </div>
    )
}

export default LogoWithName
