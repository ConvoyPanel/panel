import { cn } from '@/utils'
import { Toast as ToastPrimitive } from '@base-ui/react/toast'

// The stacking maths is upstream's verbatim. Toasts are absolutely positioned on
// top of each other and offset by index, so `--toast-index` drives both the peek
// of the collapsed stack and the z-order, while the swipe variables let a drag
// carry the card with the pointer before the exit transform takes over.
const Toast = ({ className, ...props }: ToastPrimitive.Root.Props) => (
    <ToastPrimitive.Root
        data-slot={'toast'}
        className={cn(
            // Glass and compact (Frost board): as wide as its words, held to
            // the right edge, full width on a phone.
            'group/toast glass text-popover-foreground rounded-tray focus-visible:shadow-focus pointer-events-auto absolute right-0 bottom-0 z-[calc(1000-var(--toast-index))] w-full origin-bottom will-change-transform outline-none select-none sm:w-max sm:max-w-full',
            '[--gap:0.75rem] [--height:var(--toast-frontmost-height,var(--toast-height))] [--offset-y:calc(var(--toast-offset-y)*-1+calc(var(--toast-index)*var(--gap)*-1)+var(--toast-swipe-movement-y))] [--peek:0.75rem] [--scale:calc(max(0,1-(var(--toast-index)*0.1)))] [--shrink:calc(1-var(--scale))]',
            'h-(--height) [transform:translateX(var(--toast-swipe-movement-x))_translateY(calc(var(--toast-swipe-movement-y)-(var(--toast-index)*var(--peek))-(var(--shrink)*var(--height))))_scale(var(--scale))] [transition:transform_500ms_cubic-bezier(0.22,1,0.36,1),opacity_500ms,height_150ms]',
            // Bridges the gap between stacked cards so the pointer never leaves
            // the group mid-stack and collapses it.
            "after:absolute after:top-full after:left-0 after:h-[calc(var(--gap)+1px)] after:w-full after:content-['']",
            'data-expanded:h-(--toast-height) data-expanded:[transform:translateX(var(--toast-swipe-movement-x))_translateY(var(--offset-y))]',
            'data-limited:opacity-0 data-starting-style:[transform:translateY(150%)]',
            '[&[data-ending-style]:not([data-limited]):not([data-swipe-direction])]:[transform:translateY(150%)]',
            'data-ending-style:data-[swipe-direction=down]:[transform:translateY(calc(var(--toast-swipe-movement-y)+150%))]',
            'data-ending-style:data-[swipe-direction=left]:[transform:translateX(calc(var(--toast-swipe-movement-x)-150%))_translateY(var(--offset-y))]',
            'data-ending-style:data-[swipe-direction=right]:[transform:translateX(calc(var(--toast-swipe-movement-x)+150%))_translateY(var(--offset-y))]',
            'data-ending-style:data-[swipe-direction=up]:[transform:translateY(calc(var(--toast-swipe-movement-y)-150%))]',
            'data-expanded:data-ending-style:data-[swipe-direction=down]:[transform:translateY(calc(var(--toast-swipe-movement-y)+150%))]',
            'data-expanded:data-ending-style:data-[swipe-direction=left]:[transform:translateX(calc(var(--toast-swipe-movement-x)-150%))_translateY(var(--offset-y))]',
            'data-expanded:data-ending-style:data-[swipe-direction=right]:[transform:translateX(calc(var(--toast-swipe-movement-x)+150%))_translateY(var(--offset-y))]',
            'data-expanded:data-ending-style:data-[swipe-direction=up]:[transform:translateY(calc(var(--toast-swipe-movement-y)-150%))]',
            // Reduced motion: no slide in or out, no stack shuffle; the card
            // fades where it lands.
            'motion-reduce:[transition:opacity_150ms_ease-out,height_150ms] motion-reduce:data-ending-style:opacity-0 motion-reduce:data-starting-style:opacity-0',
            className
        )}
        {...props}
    />
)
Toast.displayName = 'Toast'

export default Toast
