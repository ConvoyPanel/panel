import { Suspense, lazy, useEffect, useState } from 'react'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
// Starts listening for presses now: the dialog itself loads lazily, after the
// press that first opens it, and it grows out of that press.
import '@/components/ui/Dialog/dialog-motion.ts'

const ConfirmDialog = lazy(() => import('./ConfirmDialog.tsx'))

const ConfirmDialogProvider = () => {
    const [activated, setActivated] = useState(false)
    const { isOpen, setIsOpen, options, handleConfirm, handleCancel } =
        useConfirmationStore()

    useEffect(() => {
        if (isOpen) {
            setActivated(true)
        }
    }, [isOpen])

    return (
        activated && (
            <Suspense fallback={null}>
                <ConfirmDialog
                    isOpen={isOpen}
                    // Escape and the scrim answer "no" too, rather than
                    // leaving the caller's promise waiting forever.
                    onOpenChange={open =>
                        open ? setIsOpen(true) : handleCancel()
                    }
                    config={options}
                    onConfirm={handleConfirm}
                    onCancel={handleCancel}
                />
            </Suspense>
        )
    )
}

export default ConfirmDialogProvider
