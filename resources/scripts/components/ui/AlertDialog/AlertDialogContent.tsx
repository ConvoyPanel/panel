import { cn } from '@/utils'
import { useMergedRefs } from '@base-ui/utils/useMergedRefs'
import * as AlertDialogPrimitive from '@radix-ui/react-alert-dialog'
import {
    ComponentPropsWithoutRef,
    ElementRef,
    forwardRef,
    useState,
} from 'react'

import { useGrowFromTrigger } from '@/components/ui/Dialog/dialog-motion.ts'

import { AlertDialogOverlay, AlertDialogPortal } from '.'

/**
 * The confirming dialog: solid, like every dialog, and narrower, since it holds
 * one question and its answer. It grows out of the control that asked (see
 * Dialog/dialog-motion.ts). Radix animates this one with keyframes rather than
 * transitions, so the trigger offset goes in through tw-animate-css's enter and
 * exit variables; under reduced motion only the fade is left.
 */
const AlertDialogContent = forwardRef<
    ElementRef<typeof AlertDialogPrimitive.Content>,
    ComponentPropsWithoutRef<typeof AlertDialogPrimitive.Content>
>(({ className, ...props }, ref) => {
    const [popup, setPopup] = useState<HTMLDivElement | null>(null)
    const mergedRef = useMergedRefs(ref, setPopup)

    useGrowFromTrigger(popup, 'animation')

    return (
        <AlertDialogPortal>
            <AlertDialogOverlay />
            <AlertDialogPrimitive.Content
                ref={mergedRef}
                data-slot={'alert-dialog-content'}
                className={cn(
                    'bg-popover text-popover-foreground rounded-dialog shadow-dialog fixed top-1/2 left-1/2 z-50 grid max-h-[calc(100dvh-2rem)] w-full max-w-[calc(100%-2rem)] -translate-x-1/2 -translate-y-1/2 grid-cols-[minmax(0,1fr)] gap-4 overflow-y-auto p-5 text-sm outline-none sm:max-w-[400px]',
                    'data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0',
                    'ease-drawer duration-[340ms] data-[state=closed]:duration-[200ms]',
                    'motion-safe:[--tw-enter-scale:var(--dialog-from-scale,0.96)] motion-safe:[--tw-enter-translate-x:var(--dialog-from-x,0px)] motion-safe:[--tw-enter-translate-y:var(--dialog-from-y,0px)]',
                    'motion-safe:[--tw-exit-scale:var(--dialog-from-scale,0.96)] motion-safe:[--tw-exit-translate-x:var(--dialog-from-x,0px)] motion-safe:[--tw-exit-translate-y:var(--dialog-from-y,0px)]',
                    className
                )}
                {...props}
            />
        </AlertDialogPortal>
    )
})
AlertDialogContent.displayName = AlertDialogPrimitive.Content.displayName

export default AlertDialogContent
