import useDelayedLoading from '@/hooks/use-delayed-loading.ts'
import { useLingui } from '@lingui/react/macro'
import * as React from 'react'

import { Alert, AlertDescription } from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'
import {
    OverlayPresence,
    RootOpenProvider,
} from '@/components/ui/Dialog/held-content.tsx'

import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '.'
import type { ConfirmDialogProps } from './ConfirmDialog.types.ts'

const ConfirmDialog: React.FC<ConfirmDialogProps> = ({
    isOpen,
    onOpenChange,
    config: {
        title,
        description,
        cancelButton,
        confirmButton,
        confirmText,
        cancelText,
        icon,
        customActions,
        alertDialog,
        alertDialogContent,
        alertDialogHeader,
        alertDialogTitle,
        alertDialogDescription,
        alertDialogFooter,
    },
    isPending,
    error,
    onConfirm,
    onCancel,
}) => {
    const { t } = useLingui()
    // Cancel does nothing while the action runs. It only looks that way once
    // the action proves slow, like the spinner beside it.
    const isSlow = useDelayedLoading(isPending)

    return (
        <RootOpenProvider value={isOpen}>
            <AlertDialog
                open={isOpen}
                onOpenChange={onOpenChange}
                {...alertDialog}
            >
                <AlertDialogContent {...alertDialogContent}>
                    <OverlayPresence />
                    <AlertDialogHeader {...alertDialogHeader}>
                        <AlertDialogTitle {...alertDialogTitle}>
                            {icon && icon}
                            {title}
                        </AlertDialogTitle>

                        <AlertDialogDescription {...alertDialogDescription}>
                            {description && description}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    {error && (
                        <Alert variant={'destructive'}>
                            <AlertDescription>{error}</AlertDescription>
                        </Alert>
                    )}
                    <AlertDialogFooter {...alertDialogFooter}>
                        {customActions ? (
                            customActions(onConfirm, onCancel)
                        ) : (
                            <>
                                {/* Ghost, like every dialog's Cancel: the
                                confirming action is the one with weight. */}
                                <AlertDialogCancel asChild>
                                    <Button
                                        variant={'ghost'}
                                        onClick={onCancel}
                                        disabled={isSlow}
                                        {...cancelButton}
                                    >
                                        {cancelText ?? t`Cancel`}
                                    </Button>
                                </AlertDialogCancel>
                                <AlertDialogAction asChild>
                                    <Button
                                        onClick={onConfirm}
                                        loading={isPending}
                                        {...confirmButton}
                                    >
                                        {confirmText ?? t`Confirm`}
                                    </Button>
                                </AlertDialogAction>
                            </>
                        )}
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </RootOpenProvider>
    )
}

export default ConfirmDialog
