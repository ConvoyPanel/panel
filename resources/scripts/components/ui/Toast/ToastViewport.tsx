import { cn } from '@/utils'
import { Toast as ToastPrimitive } from '@base-ui/react/toast'
import { useLingui } from '@lingui/react/macro'
import { useState } from 'react'

import { useOverlayState } from '@/lib/overlays.ts'

const ToastViewport = ({
    className,
    ...props
}: ToastPrimitive.Viewport.Props) => {
    const { t } = useLingui()
    const { toasts } = ToastPrimitive.useToastManager()
    const isCovering = useOverlayState() === 'open'
    const [isAtTop, setIsAtTop] = useState(isCovering)

    // Down again only once they have all left: a toast doesn't change ends
    // while it is being read.
    if (isAtTop !== isCovering && (isCovering || toasts.length === 0)) {
        setIsAtTop(isCovering)
    }

    return (
        <ToastPrimitive.Viewport
            data-slot={'toast-viewport'}
            data-at-top={isAtTop || undefined}
            aria-label={t`Notifications`}
            // Upstream sits at z-50, which ties with the dialog and sheet layers —
            // and the Toaster mounts at the root, so its portal loses that tie and
            // the toast ends up under the dialog scrim. Most toasts here are raised
            // from inside a modal, so it is lifted clear of both.
            //
            // On a phone a sheet's buttons are at the bottom, so while one is
            // open the toasts come in at the top.
            className={cn(
                'group/toasts pointer-events-none fixed inset-x-4 bottom-[max(calc(1rem+var(--page-footer,0px)),var(--safe-bottom))] z-[70] mx-auto w-auto max-w-sm outline-none sm:right-[max(1rem,var(--safe-right))] sm:left-auto sm:mx-0 sm:w-full',
                'max-md:data-at-top:top-[max(1rem,var(--safe-top))] max-md:data-at-top:bottom-auto',
                className
            )}
            {...props}
        />
    )
}
ToastViewport.displayName = 'ToastViewport'

export default ToastViewport
