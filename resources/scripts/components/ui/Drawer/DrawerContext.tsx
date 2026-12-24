import { cn } from '@/utils'
import { Drawer as DrawerPrimitive } from '@base-ui/react/drawer'
import { useMergedRefs } from '@base-ui/utils/useMergedRefs'
import { Trans } from '@lingui/react/macro'
import { IconX } from '@tabler/icons-react'
import { type ComponentProps, useLayoutEffect, useRef } from 'react'

import {
    HoldWhileClosing,
    OverlayPresence,
    useRootOpen,
} from '@/components/ui/Dialog/held-content.tsx'
import { DrawerOverlay, DrawerPortal } from '@/components/ui/Drawer'
import {
    OverSheetContext,
    useOverSheet,
} from '@/components/ui/Sheet/over-sheet.ts'

/**
 * Base UI moves the popup with the finger itself, with an inline `transform`
 * while it is swiped, so `translate` here holds only the resting place. Adding
 * `--drawer-swipe-movement-y` to it moved the popup twice as far as the finger.
 * `data-swiping` and
 * `data-ending-style` are Base UI's attributes — Radix/vaul's `data-state` does
 * not exist here and would silently never match.
 */
const DrawerContent = ({
    className,
    children,
    ref,
    showCloseButton = true,
    ...props
}: ComponentProps<typeof DrawerPrimitive.Popup> & {
    /** In the corner, for a sheet without buttons at the bottom. */
    showCloseButton?: boolean
}) => {
    const popup = useRef<HTMLDivElement>(null)
    const mergedRef = useMergedRefs(ref, popup)
    const open = useRootOpen()
    const overSheet = useOverSheet()

    // How far a sheet has to go to leave the screen. A sheet still open on top
    // of this one goes down with it, by the same distance (app.css).
    useLayoutEffect(() => {
        const portal = popup.current?.closest<HTMLElement>(
            '[data-base-ui-portal]'
        )
        if (open || !popup.current || !portal) return

        const { top } = popup.current.getBoundingClientRect()
        portal.style.setProperty(
            '--drawer-leave-by',
            `${window.innerHeight - top}px`
        )
    }, [open])

    return (
        <DrawerPortal>
            <DrawerOverlay forceRender={overSheet} />
            {/* Keeps the field being typed in above the on-screen keyboard. */}
            <DrawerPrimitive.VirtualKeyboardProvider>
                <DrawerPrimitive.Viewport>
                    <DrawerPrimitive.Popup
                        ref={mergedRef}
                        data-slot={'drawer-content'}
                        className={cn(
                            'group/drawer drawer-popup',
                            // The dialog's surface on its edge: solid, radius 18 on the
                            // two corners that are not against the screen, the ring
                            // and the 24/60 shadow. `outline-none` for the same reason
                            // DialogContent carries it: Base UI moves focus to the
                            // popup when it opens, and without this the browser draws
                            // its own focus ring around the entire sheet.
                            'rounded-t-dialog bg-popover text-popover-foreground shadow-dialog fixed inset-x-0 bottom-(--keyboard) z-50 flex h-auto flex-col text-sm outline-none [--keyboard:var(--drawer-keyboard-inset,0px)]',
                            // The phone's own bar and camera. A footer keeps clear of
                            // the bar itself.
                            'pr-(--safe-right) pl-(--safe-left) not-has-data-[slot=drawer-footer]:pb-(--safe-bottom)',
                            // Never taller than the screen less a 6rem strip of scrim
                            // (1.5rem on a phone on its side or with its keyboard up,
                            // which has no room for it):
                            // the header and footer stay put and the body scrolls
                            // (`ResponsiveDialogBody`, straight inside or inside the
                            // form that wraps it). Base UI still closes on a swipe
                            // down once the body is scrolled to its top.
                            'short:max-h-[calc(100dvh-1.5rem-var(--keyboard))] max-h-[min(100dvh-6rem,100dvh-1.5rem-var(--keyboard))]',
                            '[&>*>form]:flex [&>*>form]:min-h-0 [&>*>form]:flex-col',
                            '[&>*>[data-slot=responsive-dialog-body]]:min-h-0 [&>*>[data-slot=responsive-dialog-body]]:overflow-y-auto [&>*>[data-slot=responsive-dialog-body]]:overscroll-contain',
                            '[&>*>form>[data-slot=responsive-dialog-body]]:min-h-0 [&>*>form>[data-slot=responsive-dialog-body]]:overflow-y-auto [&>*>form>[data-slot=responsive-dialog-body]]:overscroll-contain',
                            // Depth cue for nested drawers, the drawer-side counterpart
                            // of DialogContent's offset/scale/tint. Base UI hides a
                            // nested drawer's backdrop exactly like a nested dialog's, so
                            // without this a stacked drawer was two identical sheets with
                            // two visible grabbers and nothing to tell them apart.
                            //
                            // --nested-drawers (NOT --nested-dialogs; the drawer popup
                            // publishes its own counter) is the open-descendant count.
                            // Lift by a constant peek and scale from the bottom edge, so
                            // the parent stays anchored and only its top peeks out.
                            // The --shrink term is not optional padding on the maths: with
                            // a bottom origin, scaling by s drags the top edge DOWN by
                            // (1-s)*height, which silently ate the peek and left the two
                            // sheets' top edges a pixel apart. Translating up by
                            // shrink*height cancels the scale first, then --peek is what
                            // actually shows. Height comes from the frontmost drawer, so
                            // the peek stays constant regardless of either sheet's size.
                            // `drawer-popup` (app.css) clears what the front one covers.
                            '[--peek:1rem] [--stack-step:0.05]',
                            '[--scale:calc(1-var(--stack-step)*var(--nested-drawers,0))]',
                            '[--shrink:calc(1-var(--scale))]',
                            '[--stack-height:var(--drawer-frontmost-height,var(--drawer-height,0px))]',
                            'origin-bottom scale-[var(--scale)]',
                            'translate-y-[calc(var(--drawer-snap-point-offset,0px)-var(--peek)*var(--nested-drawers,0)-var(--shrink)*var(--stack-height))]',
                            'after:pointer-events-none after:absolute after:inset-0 after:rounded-[inherit] after:bg-(--stack-tint) after:opacity-0 after:transition-opacity data-nested-drawer-open:after:opacity-100',
                            // 340ms in on the shell's easing, faster out.
                            'ease-drawer transition-[transform,translate,scale,opacity,bottom,max-height] duration-[340ms] data-ending-style:duration-[220ms] motion-safe:data-ending-style:translate-y-full motion-safe:data-starting-style:translate-y-full',
                            // Follow the finger 1:1 mid-gesture.
                            'data-swiping:transition-none',
                            // Under reduced motion it fades where it rests, with its
                            // scrim.
                            'motion-reduce:transition-opacity motion-reduce:duration-150 motion-reduce:data-ending-style:opacity-0 motion-reduce:data-ending-style:duration-150 motion-reduce:data-starting-style:opacity-0',
                            className
                        )}
                        {...props}
                    >
                        {/* The grabber belongs to whichever drawer is frontmost: leaving
                    it on a stacked-back parent rendered two of them. */}
                        <DrawerPrimitive.SwipeArea>
                            <div className='bg-edge mx-auto mt-3 h-1.5 w-12 shrink-0 rounded-full transition-opacity duration-200 group-data-nested-drawer-open/drawer:opacity-0' />
                        </DrawerPrimitive.SwipeArea>
                        <OverlayPresence />
                        {/* A mouse drags the sheet by the strip above. Without
                            this it would drag it by everything that isn't a
                            real button or field, and a checkbox, switch or
                            slider would never get its click. Touch is told
                            apart by how the finger moves. */}
                        <DrawerPrimitive.Content className={'contents'}>
                            <OverSheetContext.Provider value={false}>
                                <HoldWhileClosing>{children}</HoldWhileClosing>
                            </OverSheetContext.Provider>
                        </DrawerPrimitive.Content>
                        {showCloseButton && (
                            <DrawerPrimitive.Close
                                data-slot={'drawer-corner-close'}
                                className={
                                    // On the title's line, below the grabber.
                                    'text-muted-foreground rounded-control focus-visible:shadow-focus short:top-6 absolute top-8 right-2.5 flex size-7 items-center justify-center outline-none group-has-data-[slot=drawer-footer]/drawer:hidden'
                                }
                            >
                                <IconX className={'size-4'} />
                                <span className={'sr-only'}>
                                    <Trans>Close</Trans>
                                </span>
                            </DrawerPrimitive.Close>
                        )}
                    </DrawerPrimitive.Popup>
                </DrawerPrimitive.Viewport>
            </DrawerPrimitive.VirtualKeyboardProvider>
        </DrawerPortal>
    )
}
DrawerContent.displayName = 'DrawerContent'

export default DrawerContent
