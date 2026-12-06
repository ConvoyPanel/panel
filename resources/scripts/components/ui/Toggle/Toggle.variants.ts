import { cva } from 'class-variance-authority'

// A button that stays pressed. Sizes and surfaces follow Button: 34px on the
// page, 28px in a tray, 36px beside a field; `outline` is the white button with
// the ring. Base UI's Toggle emits aria-pressed, which selects the pressed
// look. For a set of mutually exclusive options use SegmentedControl.
const toggleVariants = cva(
    "group/toggle inline-flex items-center justify-center gap-1.5 rounded-control font-medium whitespace-nowrap text-muted-foreground outline-none transition-[color,background-color,box-shadow] duration-150 ease-out hover:bg-hover hover:text-foreground focus-visible:shadow-focus disabled:pointer-events-none disabled:text-placeholder aria-pressed:bg-hover aria-pressed:text-foreground motion-reduce:transition-none [&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg:not([class*='size-'])]:size-4",
    {
        variants: {
            variant: {
                default: 'bg-transparent',
                outline: 'bg-card shadow-card hover:bg-hover',
            },
            size: {
                default:
                    'h-[34px] min-w-[34px] px-3 text-sm has-data-[icon=inline-end]:pr-2.5 has-data-[icon=inline-start]:pl-2.5',
                sm: 'h-7 min-w-7 rounded-[7px] px-2.5 text-hint has-data-[icon=inline-end]:pr-2 has-data-[icon=inline-start]:pl-2 [&_svg:not([class*="size-"])]:size-3.5',
                lg: 'h-9 min-w-9 px-3 text-sm has-data-[icon=inline-end]:pr-2.5 has-data-[icon=inline-start]:pl-2.5',
            },
        },
        defaultVariants: {
            variant: 'default',
            size: 'default',
        },
    }
)

export default toggleVariants
