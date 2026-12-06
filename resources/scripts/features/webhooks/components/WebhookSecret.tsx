import { useState } from 'react'

import { Button } from '@/components/ui/Button'
import CopyValue from '@/components/ui/CopyValue.tsx'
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

export const SECRET_DESCRIPTION =
    "Copy it now. It won't be shown again. Use it to check the Convoy-Signature header on each delivery."

/** A one-time secret in a value field with its copy button, like a new token's. */
export const SecretValue = ({ secret }: { secret: string }) => (
    <CopyValue
        variant={'field'}
        label={'secret'}
        value={secret}
        className={'font-mono'}
    />
)

interface Props {
    /** The new secret, or null when the dialog is closed. */
    secret: string | null
    onClose: () => void
}

/** Shows the secret a rotation just issued. */
const WebhookSecretDialog = ({ secret, onClose }: Props) => {
    // Held past close so the secret stays put through the exit animation.
    const [shown, setShown] = useState(secret)
    if (secret !== null && secret !== shown) setShown(secret)

    return (
        <ResponsiveDialog
            open={secret !== null}
            onOpenChange={open => !open && onClose()}
        >
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        Secret rotated
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        {SECRET_DESCRIPTION}
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <ResponsiveDialogBody>
                    {shown && <SecretValue secret={shown} />}
                </ResponsiveDialogBody>
                <ResponsiveDialogFooter>
                    <ResponsiveDialogClose render={<Button>Done</Button>} />
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default WebhookSecretDialog
