import { getApiErrorMessage } from '@/utils/http.ts'
import { t } from '@lingui/core/macro'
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
    /** `options.action` is running, or has succeeded and the card is closing. */
    isPending: boolean
    /** Why `options.action` failed. */
    error: string | null
    resolver: (value: boolean) => void
    setIsOpen: (isOpen: boolean) => void
    handleConfirm: () => Promise<void>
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
            isPending: false,
            error: null,
        }))

        return new Promise<boolean>(resolve => {
            set({ resolver: resolve })
        })
    },
    options: {},
    trigger: null,
    openCount: 0,
    isPending: false,
    error: null,
    resolver: () => {},
    isOpen: false,
    setIsOpen: isOpen => set({ isOpen }),
    handleConfirm: async () => {
        const { options, openCount, resolver, isOpen, isPending } = get()
        // Whether this confirmation is still the one on screen.
        const isCurrent = () => get().openCount === openCount

        if (!isOpen || isPending) return

        if (options.action) {
            set({ isPending: true, error: null })

            try {
                await options.action()
            } catch (e) {
                if (isCurrent()) {
                    set({
                        isPending: false,
                        error: getApiErrorMessage(
                            e,
                            options.actionError ??
                                t`The request failed. Try again.`
                        ),
                    })
                }

                return
            }
        }

        if (isCurrent()) set({ isOpen: false })
        resolver(true)
    },
    handleCancel: () => {
        if (get().isPending) return

        set({ isOpen: false })
        get().resolver(false)
    },
}))

export default useConfirmationStore
