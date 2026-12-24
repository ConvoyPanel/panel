import { Trans, useLingui } from '@lingui/react/macro'
import { type FormEvent, type ReactNode, useEffect, useState } from 'react'

import { Button } from '@/components/ui/Button'
import { CardContent, CardDetail } from '@/components/ui/Card'
import { Checkbox } from '@/components/ui/Checkbox'
import {
    Field,
    FieldContent,
    FieldDescription,
    FieldLabel,
} from '@/components/ui/Field'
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

export interface DeleteServerOptions {
    /** Remove the server from Convoy and leave the VM on Proxmox. */
    noPurge: boolean
}

interface Props {
    server: {
        name: string
        owner?: string | null
        /** Its last migration left the VM on another node than the server. */
        isSwitchPending?: boolean
    } | null
    onOpenChange: (open: boolean) => void
    onConfirm: (options: DeleteServerOptions) => void
    isPending: boolean
    /** More rows under the owner, such as what the delete frees on a storage. */
    details?: ReactNode
    /**
     * Offer to keep the VM on Proxmox. Left off where the point of deleting
     * is to free its disks.
     */
    allowKeep?: boolean
}

/**
 * Deleting a server: the server's overview, the server list and the storage
 * screen all ask through this.
 *
 * The name has to be typed. A server is somebody's machine and getting it
 * wrong costs their data, so it asks for more than a click. Modeled on
 * RebuildConfirmDialog, which sets this bar for the same reason on the client
 * side.
 */
const DeleteServerDialog = ({
    server,
    onOpenChange,
    onConfirm,
    isPending,
    details,
    allowKeep = false,
}: Props) => {
    const { t } = useLingui()
    const [typedName, setTypedName] = useState('')
    const [noPurge, setNoPurge] = useState(false)
    const open = server !== null
    const name = server?.name

    // Reopening must not inherit the last attempt's confirmation. Keyed on
    // `open`, not `server`: callers build that object inline, so it is new on
    // every render of the page behind and would wipe the name mid-typing.
    useEffect(() => {
        if (open) {
            setTypedName('')
            setNoPurge(false)
        }
    }, [open])

    const matches = typedName.trim() === name

    const submit = (event: FormEvent) => {
        event.preventDefault()

        if (matches && !isPending) onConfirm({ noPurge })
    }

    return (
        <ResponsiveDialog
            open={open}
            onOpenChange={open => !open && onOpenChange(false)}
        >
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>
                            Delete <bdi>{name}</bdi>?
                        </Trans>
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        {noPurge
                            ? t`Deleting this server removes it from Convoy. The VM and its disks stay on the Proxmox node.`
                            : server?.isSwitchPending
                              ? t`Deleting this server also deletes its VM on the node it was being moved to, with everything on its disks. This can’t be undone.`
                              : t`Deleting this server destroys it and everything on its disks. This can’t be undone.`}
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>

                <form noValidate onSubmit={submit} className={'contents'}>
                    <ResponsiveDialogBody className={'flex flex-col gap-4'}>
                        {(server?.owner || details) && (
                            <CardContent
                                variant={'rows'}
                                as={'dl'}
                                className={'flex-none'}
                            >
                                {server?.owner && (
                                    <CardDetail label={t`Owner`}>
                                        {server.owner}
                                    </CardDetail>
                                )}
                                {details}
                            </CardContent>
                        )}

                        {allowKeep && (
                            <Field orientation={'horizontal'}>
                                <Checkbox
                                    id={'delete-server-no-purge'}
                                    checked={noPurge}
                                    onCheckedChange={value =>
                                        setNoPurge(!!value)
                                    }
                                />
                                <FieldContent>
                                    <FieldLabel
                                        htmlFor={'delete-server-no-purge'}
                                    >
                                        <Trans>Keep the VM on Proxmox</Trans>
                                    </FieldLabel>
                                    <FieldDescription>
                                        {noPurge
                                            ? t`Its backups stay on their storage, but Convoy no longer lists them.`
                                            : t`Otherwise its backups are deleted too.`}
                                    </FieldDescription>
                                </FieldContent>
                            </Field>
                        )}

                        <div className={'flex flex-col gap-2'}>
                            <Label htmlFor={'confirm-server-name'}>
                                {/* One span: the label is a flex row, and loose
                                    words would each become a flex item. */}
                                <span>
                                    <Trans>
                                        Type{' '}
                                        <b className={'font-medium'}>
                                            <bdi>{name}</bdi>
                                        </b>{' '}
                                        to confirm
                                    </Trans>
                                </span>
                            </Label>
                            <Input
                                id={'confirm-server-name'}
                                autoComplete={'off'}
                                {...technicalInput}
                                value={typedName}
                                onChange={event =>
                                    setTypedName(event.target.value)
                                }
                            />
                        </div>
                    </ResponsiveDialogBody>

                    <ResponsiveDialogFooter>
                        <ResponsiveDialogClose
                            render={
                                <Button variant={'ghost'} type={'button'}>
                                    <Trans>Cancel</Trans>
                                </Button>
                            }
                        />
                        <Button
                            type={'submit'}
                            variant={'destructive'}
                            disabled={!matches}
                            loading={isPending}
                        >
                            <Trans>Delete server</Trans>
                        </Button>
                    </ResponsiveDialogFooter>
                </form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default DeleteServerDialog
