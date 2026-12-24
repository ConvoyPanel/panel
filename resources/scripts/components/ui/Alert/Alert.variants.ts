import { cva } from 'class-variance-authority'

/*
 * A compact inline notice (handoff, Notices): a tinted box, the words in the
 * status color, a 16px mark on the first line and an optional action on the
 * right. `default` is neutral, for a plain note; pick `info`, `warning` or
 * `destructive` when the notice carries that meaning.
 */
const alertVariants = cva(
    [
        'rounded-card relative grid w-full grid-cols-[auto_minmax(0,1fr)] items-start gap-x-2.5 px-3 py-2.5 text-sm ring-1 ring-inset',
        'sm:has-[>[data-slot=alert-action]]:grid-cols-[auto_minmax(0,1fr)_auto]',
        '[&>svg]:col-start-1 [&>svg]:row-span-2 [&>svg]:row-start-1 [&>svg]:mt-0.5 [&>svg]:size-4 [&>svg]:shrink-0',
    ],
    {
        variants: {
            variant: {
                default:
                    'bg-tray text-foreground ring-hairline [&>[data-slot=alert-mark]]:text-muted-foreground [&>svg]:text-muted-foreground',
                info: 'bg-info-tint/70 text-info-text ring-info-text/13',
                warning:
                    'bg-warning-tint/70 text-warning-text ring-warning-text/13',
                destructive:
                    'bg-danger-tint/70 text-danger-text ring-danger-text/13',
                success:
                    'bg-success-tint/70 text-success-text ring-success-text/13',
            },
        },
        defaultVariants: {
            variant: 'default',
        },
    }
)

export default alertVariants
