import RecoveryCodeList from '@/features/account/components/RecoveryCodeList.tsx'
import useClipboard from '@/hooks/use-clipboard.ts'
import { Trans, useLingui } from '@lingui/react/macro'

import { Button } from '@/components/ui/Button'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogDescription,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'

interface Props {
    codes: string[] | null
    onClose: () => void
}

/**
 * The one-time "save these" step, shared by both enable flows (first passkey,
 * first authenticator).
 *
 * The copy is deliberately factor-agnostic. One set of codes backs every second
 * factor on the account, so telling a passkey user these are "if you lose your
 * passkey" and a TOTP user these are "if you lose your authenticator app"
 * described one set as two — and left the two dialogs contradicting each other
 * about what resetting them would throw away.
 *
 * Codes are passed in rather than fetched: this is a reveal of what was just
 * minted, not a read of durable state. Managing them afterwards lives in
 * RecoveryCodesMainDialog.
 */
const RecoveryCodesRevealDialog = ({ codes, onClose }: Props) => {
    const { t } = useLingui()
    const { copy } = useClipboard({
        successMessage: t`Copied recovery codes to clipboard`,
    })

    return (
        <ResponsiveDialog
            open={codes !== null}
            onOpenChange={open => !open && onClose()}
        >
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Save these recovery codes</Trans>
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        <Trans>
                            Each code signs you in once if you lose your other
                            ways of signing in. They aren't shown again.
                        </Trans>
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <ResponsiveDialogBody>
                    {codes && <RecoveryCodeList codes={codes} />}
                </ResponsiveDialogBody>
                <ResponsiveDialogFooter>
                    <Button
                        variant={'ghost'}
                        onClick={() => codes && copy(codes.join('\n'))}
                    >
                        <Trans>Copy codes</Trans>
                    </Button>
                    <ResponsiveDialogClose
                        render={
                            <Button>
                                <Trans>I saved them</Trans>
                            </Button>
                        }
                    />
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default RecoveryCodesRevealDialog
