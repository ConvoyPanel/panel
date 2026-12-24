import { Trans } from '@lingui/react/macro'
import { useRef } from 'react'

import { Button } from '@/components/ui/Button'
import { useDismissal } from '@/components/ui/Dialog/dismissal.ts'

import {
    ResponsiveDialog,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogDescription,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '.'

/**
 * Asks before a dialog is closed by accident with something typed in it
 * (`Dialog/dismissal.ts` decides when). Every dialog and sheet has one inside
 * its content, so Base UI stacks it on that dialog.
 */
const DiscardQuestion = () => {
    const dismissal = useDismissal()
    const keepEditing = useRef<HTMLButtonElement>(null)

    if (!dismissal?.isGuarded) return null

    return (
        <ResponsiveDialog
            open={dismissal.isAsking}
            onOpenChange={open => !open && dismissal.keepEditing()}
        >
            <ResponsiveDialogContent initialFocus={keepEditing}>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Discard your changes?</Trans>
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        <Trans>What you entered here will be lost.</Trans>
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <ResponsiveDialogFooter>
                    <ResponsiveDialogClose
                        ref={keepEditing}
                        render={
                            <Button variant={'outline'}>
                                <Trans>Keep editing</Trans>
                            </Button>
                        }
                    />
                    <Button variant={'destructive'} onClick={dismissal.discard}>
                        <Trans>Discard</Trans>
                    </Button>
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default DiscardQuestion
