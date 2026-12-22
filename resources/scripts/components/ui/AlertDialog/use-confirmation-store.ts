import { create } from 'zustand'

import {
    ConfirmOptions,
    ConfirmationType,
} from '@/components/ui/AlertDialog/ConfirmDialog.types.ts'
import { pressedTrigger } from '@/components/ui/Dialog/pressed-trigger.ts'

interface ConfirmationState {
    isOpen: boolean
    confirm: ConfirmationType
    options: Partial<ConfirmOptions>
    /**
     * The button the confirmation grows out of (`TriggerConfirm`), or `null`
     * for the centered `ConfirmDialog`. Kept after closing so the card can
     * shrink back into it.
     */
    trigger: HTMLElement | null
    /** Counts every `confirm()`, so each one mounts a fresh card. */
    openCount: number
    resolver: (value: boolean) => void
    setIsOpen: (isOpen: boolean) => void
    handleConfirm: () => void
    handleCancel: () => void
}

/**
 * Picks the kind of confirmation for a `confirm()` call: the card that grows
 * out of its button, or the centered dialog. See `ConfirmOptions.placement`.
 */
const triggerFor = ({ placement = 'auto', customActions }: ConfirmOptions) => {
    if (placement === 'center' || customActions) return null

    return pressedTrigger(placement === 'trigger')
}

const useConfirmationStore = create<ConfirmationState>((set, get) => ({
    confirm: (options: ConfirmOptions) => {
        // A confirmation that replaces an open one answers "no" for it.
        get().resolver(false)

        set(state => ({
            options,
            trigger: triggerFor(options),
            openCount: state.openCount + 1,
            isOpen: true,
        }))

        return new Promise<boolean>(resolve => {
            set({ resolver: resolve })
        })
    },
    options: {},
    trigger: null,
    openCount: 0,
    resolver: () => {},
    isOpen: false,
    setIsOpen: isOpen => set({ isOpen }),
    handleConfirm: () => {
        set({ isOpen: false })
        get().resolver(true)
    },
    handleCancel: () => {
        set({ isOpen: false })
        get().resolver(false)
    },
}))

export default useConfirmationStore
