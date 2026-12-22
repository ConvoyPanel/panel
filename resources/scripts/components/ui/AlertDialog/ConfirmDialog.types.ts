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

export type ConfirmationType = (options: ConfirmOptions) => Promise<boolean>

export type ConfirmDialogProps = {
    isOpen: boolean
    onOpenChange: (isOpen: boolean) => void
    config: Partial<ConfirmOptions>
    onConfirm: () => void
    onCancel: () => void
}

export type ConfirmDialogProviderProps = {
    defaultOptions: Partial<ConfirmOptions>
}
