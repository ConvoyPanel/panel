import { type ReactNode, useEffect, useState } from 'react'

import { Button } from '@/components/ui/Button'
import { CardContent, CardDetail } from '@/components/ui/Card'
import { Checkbox } from '@/components/ui/Checkbox'
import { Field, FieldContent, FieldLabel } from '@/components/ui/Field'
import { Input } from '@/components/ui/Input'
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
    server: { name: string; owner?: string | null } | null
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
 * wrong costs their data, so it asks for more than a click. Modelled on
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
    const [typedName, setTypedName] = useState('')
    const [noPurge, setNoPurge] = useState(false)

    // Reopening must not inherit the last attempt's confirmation.
    useEffect(() => {
        if (server) {
            setTypedName('')
            setNoPurge(false)
        }
    }, [server])

    const matches = typedName.trim() === server?.name

    return (
        <ResponsiveDialog
            open={server !== null}
            onOpenChange={open => !open && onOpenChange(false)}
        >
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        Delete {server?.name}?
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        {noPurge
                            ? 'Deleting this server removes it from Convoy. The VM and its disks stay on the Proxmox node.'
                            : 'Deleting this server destroys it and everything on its disks. This can’t be undone.'}
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>

                <ResponsiveDialogBody className={'flex flex-col gap-4'}>
                    {(server?.owner || details) && (
                        <CardContent
                            variant={'rows'}
                            as={'dl'}
                            className={'flex-none'}
                        >
                            {server?.owner && (
                                <CardDetail label={'Owner'}>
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
                                onCheckedChange={value => setNoPurge(!!value)}
                            />
                            <FieldContent>
                                <FieldLabel htmlFor={'delete-server-no-purge'}>
                                    Keep the VM on Proxmox
                                </FieldLabel>
                            </FieldContent>
                        </Field>
                    )}

                    <div className={'flex flex-col gap-2'}>
                        <Label htmlFor={'confirm-server-name'}>
                            {/* One span: the label is a flex row, and loose
                                words would each become a flex item. */}
                            <span>
                                Type{' '}
                                <b className={'font-medium'}>{server?.name}</b>{' '}
                                to confirm
                            </span>
                        </Label>
                        <Input
                            id={'confirm-server-name'}
                            autoComplete={'off'}
                            value={typedName}
                            onChange={event => setTypedName(event.target.value)}
                        />
                    </div>
                </ResponsiveDialogBody>

                <ResponsiveDialogFooter>
                    <ResponsiveDialogClose
                        render={<Button variant={'ghost'}>Cancel</Button>}
                    />
                    <Button
                        variant={'destructive'}
                        disabled={!matches}
                        loading={isPending}
                        onClick={() => onConfirm({ noPurge })}
                    >
                        Delete server
                    </Button>
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default DeleteServerDialog
