import { cva } from 'class-variance-authority'

// Ported by hand from nova's source (registry/base-nova/ui/button-group.tsx);
// `npx shadcn add` would pull new-york + Radix, wrong on both axes. The
// selectors key off `[data-slot]`, which is why Button now sets one. Members
// draw their edge with a ring (box-shadow), which overlaps at the seams rather
// than doubling, so no border collapsing is needed; the press scale is off
// inside a group, where a shrinking half would open a gap at the seam.
const buttonGroupVariants = cva(
    "flex w-fit items-stretch has-[>[data-slot=button-group]]:gap-2 has-[select[aria-hidden=true]:last-child]:[&>[data-slot=select-trigger]:last-of-type]:rounded-r-control *:focus-visible:relative *:focus-visible:z-10 *:active:scale-100! [&>[data-slot=select-trigger]:not([class*='w-'])]:w-fit [&>input]:flex-1",
    {
        variants: {
            orientation: {
                horizontal:
                    '*:data-slot:rounded-r-none [&>[data-slot]:not(:has(~[data-slot]))]:rounded-r-control! [&>[data-slot]~[data-slot]]:rounded-l-none',
                vertical:
                    'flex-col *:data-slot:rounded-b-none [&>[data-slot]:not(:has(~[data-slot]))]:rounded-b-control! [&>[data-slot]~[data-slot]]:rounded-t-none',
            },
        },
        defaultVariants: {
            orientation: 'horizontal',
        },
    }
)

export default buttonGroupVariants
