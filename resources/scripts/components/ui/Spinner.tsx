import { cn } from '@/utils'
import { ComponentProps } from 'react'

interface Props extends ComponentProps<'svg'> {}

/**
 * A three-quarter arc turning once every 800ms (Motion board, "Restarting").
 * Under reduced motion it keeps turning, at half the speed: it is the only
 * sign that something is still happening, so stopping it would read as stuck.
 */
const Spinner = ({ className, ...props }: Props) => (
    <svg
        xmlns='http://www.w3.org/2000/svg'
        viewBox='0 0 24 24'
        fill='none'
        stroke='currentColor'
        strokeWidth='3'
        strokeLinecap='round'
        aria-hidden
        className={cn(
            'animate-spin [animation-duration:800ms] motion-reduce:[animation-duration:1600ms]',
            className
        )}
        {...props}
    >
        <path d='M12 3a9 9 0 1 0 9 9' />
    </svg>
)

export default Spinner
