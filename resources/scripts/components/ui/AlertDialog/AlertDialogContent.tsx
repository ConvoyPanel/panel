import { cn } from '@/utils'
import { useMergedRefs } from '@base-ui/utils/useMergedRefs'
import * as AlertDialogPrimitive from '@radix-ui/react-alert-dialog'
import {
    ComponentPropsWithoutRef,
    ElementRef,
    forwardRef,
    useState,
} from 'react'

import { usePinnedTop } from '@/components/ui/Dialog/pinned-top.ts'

import { AlertDialogOverlay, AlertDialogPortal } from '.'

/**
 * The confirming dialog: solid, like every dialog, and narrower, since it holds
 * one question and its answer. Like a centered `DialogContent` it opens where it
 * rests, fading in and scaling up from 96%. Radix animates this one with
 * keyframes rather than transitions, so the scale goes in through
 * tw-animate-css's enter and exit variables; under reduced motion only the fade
 * is left.
 */
const AlertDialogContent = forwardRef<
    ElementRef<typeof AlertDialogPrimitive.Content>,
    ComponentPropsWithoutRef<typeof AlertDialogPrimitive.Content>
>(({ className, style, ...props }, ref) => {
    const [popup, setPopup] = useState<HTMLElement | null>(null)
    const mergedRef = useMergedRefs(ref, setPopup)
    const pinned = usePinnedTop(popup)

    return (
        <AlertDialogPortal>
            <AlertDialogOverlay />
            <AlertDialogPrimitive.Content
                ref={mergedRef}
                style={{ ...pinned.style, ...style }}
                data-slot={'alert-dialog-content'}
                className={cn(
                    'bg-popover text-popover-foreground rounded-dialog shadow-dialog dialog-pinned fixed left-1/2 z-50 grid max-h-[calc(100dvh-2rem)] w-full max-w-[calc(100%-2rem)] -translate-x-1/2 grid-cols-[minmax(0,1fr)] gap-4 overflow-y-auto p-5 text-sm outline-none sm:max-w-[400px]',
                    'data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0',
                    'ease-drawer duration-[340ms] data-[state=closed]:duration-[200ms]',
                    'motion-safe:[--tw-enter-scale:0.96] motion-safe:[--tw-exit-scale:0.96]',
                    className
                )}
                {...props}
            />
        </AlertDialogPortal>
    )
})
AlertDialogContent.displayName = AlertDialogPrimitive.Content.displayName

export default AlertDialogContent
