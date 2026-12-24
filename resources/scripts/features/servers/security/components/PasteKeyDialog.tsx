import { sshKeyLines, sshKeyProblem } from '@/utils/ssh-key.ts'
import { Trans } from '@lingui/react/macro'
import { useState } from 'react'

import { Button } from '@/components/ui/Button'
import { DiscardGuard } from '@/components/ui/Dialog/dismissal.ts'
import { FieldError } from '@/components/ui/Field'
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
    const [problem, setProblem] = useState<string | null>(null)

    const add = () => {
        const keys = sshKeyLines(value)
        if (keys.length === 0) return

        const found = sshKeyProblem(value)
        setProblem(found)
        if (found) return

        onAdd(keys)
        onOpenChange(false)
    }

    return (
        <ResponsiveDialog open={open} onOpenChange={onOpenChange}>
            <ResponsiveDialogContent>
                <DiscardGuard
                    isDirty={value.trim() !== ''}
                    reset={() => {
                        setValue('')
                        setProblem(null)
                    }}
                />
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
                        onChange={e => {
                            setValue(e.target.value)
                            setProblem(null)
                        }}
                        aria-invalid={problem !== null}
                        aria-describedby={'paste-key-error'}
                        placeholder={'ssh-ed25519 AAAA… user@host'}
                        className={'font-mono text-xs'}
                    />
                    <FieldError id={'paste-key-error'}>{problem}</FieldError>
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
