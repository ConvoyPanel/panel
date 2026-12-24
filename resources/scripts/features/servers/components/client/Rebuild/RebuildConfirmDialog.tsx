import { Trans } from '@lingui/react/macro'
import { IconCheck, IconTrash } from '@tabler/icons-react'
import byteSize from 'byte-size'
import { type FormEvent, type ReactNode, useEffect, useState } from 'react'

import { Button } from '@/components/ui/Button'
import { Input } from '@/components/ui/Input'
import { technicalInput } from '@/components/ui/Input/technical.ts'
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

interface Props {
    open: boolean
    onOpenChange: (open: boolean) => void
    /** Typed back by the user to confirm; also the dialog's subject. */
    serverName: string
    /** Every disk the rebuild erases, the system disk first. */
    disks: App.Data.Server.ErasedDiskData[]
    /** "Ubuntu 24.04 LTS" — the group and image the form settled on. */
    imageLabel: string
    onConfirm: () => void
    isPending: boolean
    /**
     * The identity gate, when one is up. It renders *inside* this popup on
     * purpose: Base UI then treats it as a nested dialog, so it gets no
     * backdrop of its own and this dialog stays visible behind it instead of
     * the two swapping with a backdrop flash. See AuthDialog's own docblock.
     */
    children?: ReactNode
}

const RebuildConfirmDialog = ({
    open,
    onOpenChange,
    serverName,
    disks,
    imageLabel,
    onConfirm,
    isPending,
    children,
}: Props) => {
    const [typedName, setTypedName] = useState('')

    // Reopening must not inherit the last attempt's confirmation.
    useEffect(() => {
        if (open) setTypedName('')
    }, [open])

    const matches = typedName.trim() === serverName

    const submit = (event: FormEvent) => {
        event.preventDefault()

        if (matches && !isPending) onConfirm()
    }

    return (
        <ResponsiveDialog open={open} onOpenChange={onOpenChange}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Rebuild {serverName}?</Trans>
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        <Trans>
                            This cannot be undone. Type the server's name to
                            confirm.
                        </Trans>
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>

                <form noValidate onSubmit={submit} className={'contents'}>
                    <ResponsiveDialogBody className={'flex flex-col gap-4'}>
                        <ul
                            className={
                                'bg-muted flex flex-col gap-2 rounded-lg p-3 text-sm'
                            }
                        >
                            {disks.map(({ size, isPrimary }, index) => {
                                const diskSize = byteSize(size, {
                                    units: 'iec',
                                }).toString()

                                return (
                                    <li
                                        key={index}
                                        className={'flex items-start gap-2'}
                                    >
                                        <IconTrash
                                            className={
                                                'text-destructive mt-0.5 size-4'
                                            }
                                        />
                                        <span>
                                            {isPrimary && disks.length > 1 ? (
                                                <Trans>
                                                    {diskSize} system disk
                                                    erased
                                                </Trans>
                                            ) : (
                                                <Trans>
                                                    {diskSize} disk erased
                                                </Trans>
                                            )}
                                        </span>
                                    </li>
                                )
                            })}
                            <li className={'flex items-start gap-2'}>
                                <IconTrash
                                    className={'text-destructive mt-0.5 size-4'}
                                />
                                <span>
                                    <Trans>
                                        Firewall rules and policies removed
                                    </Trans>
                                </span>
                            </li>
                            <li className={'flex items-start gap-2'}>
                                <IconCheck className={'mt-0.5 size-4'} />
                                <span>
                                    <Trans>{imageLabel} installed</Trans>
                                </span>
                            </li>
                            <li className={'flex items-start gap-2'}>
                                <IconCheck className={'mt-0.5 size-4'} />
                                <span>
                                    <Trans>Backups and IP addresses kept</Trans>
                                </span>
                            </li>
                        </ul>

                        <div className={'flex flex-col gap-2'}>
                            <Label htmlFor={'confirm-server-name'}>
                                <Trans>Server name</Trans>
                            </Label>
                            <Input
                                id={'confirm-server-name'}
                                value={typedName}
                                placeholder={serverName}
                                autoComplete={'off'}
                                {...technicalInput}
                                onChange={e => setTypedName(e.target.value)}
                            />
                        </div>
                    </ResponsiveDialogBody>

                    <ResponsiveDialogFooter>
                        <ResponsiveDialogClose
                            render={
                                <Button
                                    variant={'ghost'}
                                    type={'button'}
                                    disabled={isPending}
                                >
                                    <Trans>Cancel</Trans>
                                </Button>
                            }
                        />
                        <Button
                            type={'submit'}
                            variant={'destructive'}
                            loading={isPending}
                            disabled={!matches}
                        >
                            <Trans>Rebuild server</Trans>
                        </Button>
                    </ResponsiveDialogFooter>
                </form>

                {children}
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default RebuildConfirmDialog
