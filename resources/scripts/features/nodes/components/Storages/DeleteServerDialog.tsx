import { formatBytes } from '@/features/nodes/components/Storages/StorageCells.tsx'
import type { StorageConsumer } from '@/features/nodes/storages/api.ts'
import { useEffect, useState } from 'react'

import { Button } from '@/components/ui/Button'
import { CardContent, CardDetail } from '@/components/ui/Card'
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

interface Props {
    server: StorageConsumer | null
    onOpenChange: (open: boolean) => void
    onConfirm: () => void
    isPending: boolean
}

/**
 * Deleting a server from the storage screen.
 *
 * The name has to be typed. A backup is a copy and an ISO is a download, so
 * getting either wrong costs time; a server is somebody's machine and getting it
 * wrong costs their data. It is the one row on this page where the action is not
 * recoverable, so it is the one that asks for more than a click.
 *
 * Modelled on RebuildConfirmDialog, which already sets this bar for the same
 * reason on the client side.
 */
const DeleteServerDialog = ({
    server,
    onOpenChange,
    onConfirm,
    isPending,
}: Props) => {
    const [typedName, setTypedName] = useState('')

    // Reopening must not inherit the last attempt's confirmation.
    useEffect(() => {
        if (server) setTypedName('')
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
                        Deleting this server destroys it and everything on its
                        disks. This can’t be undone.
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>

                <ResponsiveDialogBody className={'flex flex-col gap-4'}>
                    <CardContent variant={'rows'} as={'dl'} className={'flex-none'}>
                        {server?.owner && (
                            <CardDetail label={'Owner'}>{server.owner}</CardDetail>
                        )}
                        <CardDetail label={'Frees on this storage'}>
                            {server ? formatBytes(server.size) : null}
                        </CardDetail>
                    </CardContent>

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
                        onClick={onConfirm}
                    >
                        Delete server
                    </Button>
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default DeleteServerDialog
