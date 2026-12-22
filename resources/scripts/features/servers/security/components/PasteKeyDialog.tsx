import { Trans } from '@lingui/react/macro'
import { useState } from 'react'

import { Button } from '@/components/ui/Button'
import { Label } from '@/components/ui/Label'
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
import { Textarea } from '@/components/ui/Textarea'

interface Props {
    open: boolean
    onOpenChange: (open: boolean) => void
    /** Receives the non-empty lines pasted; these are added to this server only. */
    onAdd: (keys: string[]) => void
}

const PasteKeyDialog = ({ open, onOpenChange, onAdd }: Props) => {
    const [value, setValue] = useState('')

    const add = () => {
        const keys = value
            .split('\n')
            .map(line => line.trim())
            .filter(line => line.length > 0)

        if (keys.length === 0) return

        onAdd(keys)
        onOpenChange(false)
    }

    return (
        <ResponsiveDialog
            open={open}
            onOpenChange={onOpenChange}
            onOpenChangeComplete={open => !open && setValue('')}
        >
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Paste a one-off key</Trans>
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        <Trans>
                            Added to this server only, not saved to your
                            keychain. One key per line.
                        </Trans>
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <ResponsiveDialogBody className={'space-y-2'}>
                    <Label htmlFor={'paste-key'}>
                        <Trans>Public key</Trans>
                    </Label>
                    <Textarea
                        id={'paste-key'}
                        rows={4}
                        value={value}
                        onChange={e => setValue(e.target.value)}
                        placeholder={'ssh-ed25519 AAAA… user@host'}
                        className={'font-mono text-xs'}
                    />
                </ResponsiveDialogBody>
                <ResponsiveDialogFooter className={'mt-4'}>
                    <ResponsiveDialogClose
                        render={
                            <Button variant={'ghost'} type={'button'}>
                                <Trans>Cancel</Trans>
                            </Button>
                        }
                    />
                    <Button onClick={add} disabled={value.trim().length === 0}>
                        <Trans>Add key</Trans>
                    </Button>
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default PasteKeyDialog
