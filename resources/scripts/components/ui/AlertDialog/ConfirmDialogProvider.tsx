import { Suspense, lazy, useEffect, useState } from 'react'

import { useOverlayBack } from '@/lib/overlay-back.ts'
import { whenIdle } from '@/lib/when-idle.ts'

import TriggerConfirm from '@/components/ui/AlertDialog/TriggerConfirm.tsx'
import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'

const loadDialog = () => import('./ConfirmDialog.tsx')
const ConfirmDialog = lazy(loadDialog)

/**
 * Renders `confirm()`: the card that grows out of the button that asked when
 * the store found one (`TriggerConfirm`), the centered `ConfirmDialog`
 * otherwise. Both answer "no" on Escape and on the scrim, rather than leaving
 * the caller's promise waiting forever.
 */
const ConfirmDialogProvider = () => {
    const [activated, setActivated] = useState(false)
    const {
        isOpen,
        setIsOpen,
        options,
        trigger,
        openCount,
        isPending,
        error,
        handleConfirm,
        handleCancel,
    } = useConfirmationStore()

    useOverlayBack(isOpen, handleCancel)

    // Mounted before it is first asked for, so it opens at once and animates.
    // Only once it's here: mounting a script that didn't load would replace the
    // page with an error.
    useEffect(
        () =>
            whenIdle(() => {
                loadDialog().then(
                    () => setActivated(true),
                    () => {}
                )
            }),
        []
    )

    useEffect(() => {
        if (isOpen && !trigger) {
            setActivated(true)
        }
    }, [isOpen, trigger])

    return (
        <>
            {activated && (
                <Suspense fallback={null}>
                    <ConfirmDialog
                        isOpen={isOpen && !trigger}
                        onOpenChange={open =>
                            open ? setIsOpen(true) : handleCancel()
                        }
                        config={options}
                        isPending={isPending}
                        error={error}
                        onConfirm={handleConfirm}
                        onCancel={handleCancel}
                    />
                </Suspense>
            )}
            {trigger && (
                <TriggerConfirm
                    // A fresh card for every confirm(), even from the same
                    // button.
                    key={openCount}
                    trigger={trigger}
                    open={isOpen}
                    title={options.title}
                    description={options.description}
                    confirmText={options.confirmText}
                    confirmButton={options.confirmButton}
                    isPending={isPending}
                    error={error}
                    onConfirm={handleConfirm}
                    onCancel={handleCancel}
                />
            )}
        </>
    )
}

export default ConfirmDialogProvider
