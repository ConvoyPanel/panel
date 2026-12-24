import { cva } from 'class-variance-authority'

/*
 * Buttons from the Components board. Every surface draws its edge with a
 * box-shadow ring rather than a border, so a 34px button is 34px of content
 * with the ring outside it, the same as the fields beside it.
 *
 * Variants, by what they are for:
 *
 * - `default` (primary): ink with a faint top highlight. One per screen.
 * - `outline` (the board's "secondary"; `secondary` is the same button): white
 *   with the 20% ring and a 1px drop.
 * - `ghost`: secondary-color text, no surface until hovered. Cancel, and
 *   icon-only buttons such as a row's menu, which never get an outline.
 * - `destructiveOutline`: red text on the white button. Anything that *opens*
 *   the confirmation of a destructive action: Delete, Force off, Shut down.
 * - `destructive`: solid red. Only the button that *confirms* it, inside the
 *   confirming dialog.
 * - `link`: inline text action, ink with an underline on hover.
 *
 * Sizes: `default` is 34px (on the page), `sm` 28px (inside a tray, a tray
 * footer, a table row), `lg` 36px (beside a 36px field). `icon` and `icon-sm`
 * are the square 34px and 28px icon-only buttons.
 *
 * Disabled is one look for every filled variant: the tray gray with a hairline
 * and placeholder text. A button that is busy (`aria-busy`, from `loading`)
 * takes no clicks but keeps its own colors, so the press reads as acknowledged
 * rather than refused, and its focus.
 */
const buttonVariants = cva(
    [
        'group/button relative inline-flex shrink-0 items-center justify-center rounded-control font-medium whitespace-nowrap outline-none select-none',
        'transition-[color,background-color,box-shadow,scale] duration-150 ease-out motion-reduce:transition-none',
        // Press: 0.97 (Motion board). Not on menu triggers, whose popup is
        // anchored to the button and would visibly jump.
        'motion-safe:active:not-aria-[haspopup]:scale-[0.97]',
        'focus-visible:shadow-focus',
        'disabled:pointer-events-none disabled:cursor-not-allowed aria-disabled:pointer-events-none',
        'disabled:not-aria-busy:bg-tray disabled:not-aria-busy:text-placeholder disabled:not-aria-busy:shadow-[inset_0_0_0_1px_var(--hairline)]',
        // Its spinner covers the label, which keeps the button's width. The
        // spinner takes the text color, so the text can't just be transparent.
        'data-covered:[-webkit-text-fill-color:transparent] data-covered:[&>*:not([data-slot=button-spinner])]:opacity-0',
        "[&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg:not([class*='size-'])]:size-4",
    ],
    {
        variants: {
            variant: {
                default:
                    'bg-primary text-primary-foreground shadow-[inset_0_1px_0_rgba(255,255,255,0.16),0_1px_2px_rgba(0,0,0,0.3)] hover:bg-primary/88 aria-expanded:bg-primary/88',
                outline:
                    'bg-card text-foreground shadow-card hover:bg-hover aria-expanded:bg-hover',
                secondary:
                    'bg-card text-foreground shadow-card hover:bg-hover aria-expanded:bg-hover',
                ghost: 'text-muted-foreground hover:bg-hover hover:text-foreground aria-expanded:bg-hover aria-expanded:text-foreground disabled:not-aria-busy:bg-transparent disabled:not-aria-busy:shadow-none',
                destructiveOutline:
                    'bg-card text-danger-text shadow-card hover:bg-danger-tint aria-expanded:bg-danger-tint',
                destructive:
                    'bg-danger-solid text-destructive-foreground shadow-[inset_0_1px_0_rgba(255,255,255,0.18),0_1px_2px_rgba(0,0,0,0.25)] hover:bg-danger-solid/90',
                link: 'text-foreground underline-offset-4 hover:underline disabled:not-aria-busy:bg-transparent disabled:not-aria-busy:shadow-none',
            },
            size: {
                // The leading-icon padding is optical: an icon's box carries
                // its own side bearing, so 11px beside it reads as the 14px
                // beside text (Components board, "New server").
                'default':
                    'h-[34px] gap-2 px-3.5 text-sm data-icon-start:pl-[11px]',
                'sm': 'h-7 gap-1.5 px-3 text-hint data-icon-start:pl-[9px] [&_svg:not([class*=size-])]:size-3.5',
                'lg': 'h-9 gap-2 px-4 text-sm data-icon-start:pl-[13px]',
                'icon': 'size-[34px] p-0',
                'icon-sm':
                    'size-7 rounded-[7px] p-0 [&_svg:not([class*=size-])]:size-3.5',
            },
        },
        compoundVariants: [
            // A link is text in a line, not a box: no height or padding.
            {
                variant: 'link',
                class: 'h-auto px-0 data-icon-start:pl-0',
            },
        ],
        defaultVariants: {
            variant: 'default',
            size: 'default',
        },
    }
)

export default buttonVariants
