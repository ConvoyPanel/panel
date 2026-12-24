import { type VariantProps } from 'class-variance-authority'

import { buttonVariants } from '@/components/ui/Button'

import {
    AlertDialog,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '.'

export interface ConfirmDialogButtonProps
    extends
        React.ButtonHTMLAttributes<HTMLButtonElement>,
        VariantProps<typeof buttonVariants> {}

export type ConfirmOptions = {
    title: React.ReactNode | string
    description?: React.ReactNode | string
    confirmButton?: ConfirmDialogButtonProps
    cancelButton?: ConfirmDialogButtonProps
    confirmText?: string
    cancelText?: string
    /**
     * What confirming does, usually `() => mutation.mutateAsync(…)`. The
     * confirmation stays open with a spinner until it settles, and nothing
     * closes it meanwhile. If it throws, the reason shows in the confirmation
     * and the person can try again or cancel. `confirm()` resolves once it has
     * succeeded.
     *
     * Refetch the list it changed after `confirm()` resolves, not inside the
     * mutation, so the rows move once the confirmation is out of the way.
     */
    action?: () => unknown
    /** Shown when `action` fails and the server gives no reason. */
    actionError?: string
    icon?: React.ReactNode
    customActions?: (
        onConfirm: () => void,
        onCancel: () => void
    ) => React.ReactNode
    alertDialog?: React.ComponentPropsWithoutRef<typeof AlertDialog>
    alertDialogContent?: React.ComponentPropsWithoutRef<
        typeof AlertDialogContent
    >
    alertDialogHeader?: React.ComponentPropsWithoutRef<typeof AlertDialogHeader>
    alertDialogTitle?: React.ComponentPropsWithoutRef<typeof AlertDialogTitle>
    alertDialogDescription?: React.ComponentPropsWithoutRef<
        typeof AlertDialogDescription
    >
    alertDialogFooter?: React.ComponentPropsWithoutRef<typeof AlertDialogFooter>
    /**
     * Where the confirmation opens. `auto` grows it out of the button that
     * asked (`TriggerConfirm`) when that button is still on screen and not in
     * a menu, popover or dialog, and centers it otherwise. `center` always
     * centers it, for a description too long for the small card. `trigger`
     * grows it out of the last pressed control whenever one is on screen.
     * `customActions` are always centered.
     */
    placement?: 'auto' | 'trigger' | 'center'
}

/**
 * Resolves `true` when confirmed, after `action` has succeeded if there is one,
 * and `false` when the person backs out.
 */
export type ConfirmationType = (options: ConfirmOptions) => Promise<boolean>

export type ConfirmDialogProps = {
    isOpen: boolean
    onOpenChange: (isOpen: boolean) => void
    config: Partial<ConfirmOptions>
    /** `action` is running. */
    isPending: boolean
    /** Why `action` failed. */
    error: string | null
    onConfirm: () => void
    onCancel: () => void
}

export type ConfirmDialogProviderProps = {
    defaultOptions: Partial<ConfirmOptions>
}
