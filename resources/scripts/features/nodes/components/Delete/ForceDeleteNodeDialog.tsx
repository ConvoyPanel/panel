import { type FormEvent, useEffect, useState } from 'react'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'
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

interface Props {
    node: { displayName: string; serversCount: number } | null
    onOpenChange: (open: boolean) => void
    onConfirm: () => void
    isPending: boolean
}

/**
 * A node that still has servers. The way out is to migrate or delete them,
 * which needs the node to answer. For a node that is gone, such as one whose
 * Proxmox was reinstalled, the admin can delete it with its servers anyway:
 * that removes them from Convoy only, and leaves Convoy's records and whatever
 * is on the host free to disagree. So it is opt-in, lists what can go wrong,
 * and asks for the node's name, as deleting a server does.
 */
const ForceDeleteNodeDialog = ({
    node,
    onOpenChange,
    onConfirm,
    isPending,
}: Props) => {
    const [force, setForce] = useState(false)
    const [typedName, setTypedName] = useState('')
    const open = node !== null

    // Keyed on `open`: callers build `node` inline, so it changes every render.
    useEffect(() => {
        if (open) {
            setForce(false)
            setTypedName('')
        }
    }, [open])

    const count = node?.serversCount ?? 0
    const servers = `${count} server${count === 1 ? '' : 's'}`
    const matches = force && typedName.trim() === node?.displayName

    const submit = (event: FormEvent) => {
        event.preventDefault()

        if (matches && !isPending) onConfirm()
    }

    return (
        <ResponsiveDialog
            open={open}
            onOpenChange={open => !open && onOpenChange(false)}
        >
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <bdi>{node?.displayName}</bdi> still has servers
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        {servers} {count === 1 ? 'is' : 'are'} still on this
                        node. If the node still works, migrate or delete{' '}
                        {count === 1 ? 'it' : 'them'} first.
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>

                <form onSubmit={submit} className={'contents'}>
                    <ResponsiveDialogBody className={'flex flex-col gap-4'}>
                        <Field orientation={'horizontal'}>
                            <Checkbox
                                id={'force-delete-node'}
                                checked={force}
                                onCheckedChange={value => setForce(!!value)}
                            />
                            <FieldContent>
                                <FieldLabel htmlFor={'force-delete-node'}>
                                    Delete the node and its {servers} from
                                    Convoy anyway
                                </FieldLabel>
                            </FieldContent>
                        </Field>

                        {force && (
                            <>
                                <Alert variant={'destructive'}>
                                    <AlertTitle>
                                        Convoy and the node can end up out of
                                        sync
                                    </AlertTitle>
                                    <AlertDescription>
                                        <p>
                                            Convoy won't contact the node. Use
                                            this only if the node is gone, for
                                            example after Proxmox was
                                            reinstalled.
                                        </p>
                                        <ul
                                            className={
                                                'mt-2 list-disc space-y-1 pl-4'
                                            }
                                        >
                                            <li>
                                                The servers' IP addresses go
                                                back to their pools and can be
                                                assigned to new servers. If any
                                                of these VMs still run, two
                                                machines can end up with the
                                                same address.
                                            </li>
                                            <li>
                                                VMs, disks and backups on the
                                                host stay there. Convoy stops
                                                tracking them, and adding the
                                                node again doesn't bring them
                                                back.
                                            </li>
                                            <li>
                                                Owners and subusers lose access
                                                to these servers. Webhooks get a
                                                server deletion event for each
                                                one, so billing systems may
                                                cancel them.
                                            </li>
                                        </ul>
                                        <p className={'mt-2'}>
                                            This can't be undone.
                                        </p>
                                    </AlertDescription>
                                </Alert>

                                <div className={'flex flex-col gap-2'}>
                                    <Label htmlFor={'confirm-node-name'}>
                                        {/* One span: the label is a flex row. */}
                                        <span>
                                            Type{' '}
                                            <b className={'font-medium'}>
                                                <bdi>{node?.displayName}</bdi>
                                            </b>{' '}
                                            to confirm
                                        </span>
                                    </Label>
                                    <Input
                                        id={'confirm-node-name'}
                                        autoComplete={'off'}
                                        value={typedName}
                                        onChange={event =>
                                            setTypedName(event.target.value)
                                        }
                                    />
                                </div>
                            </>
                        )}
                    </ResponsiveDialogBody>

                    <ResponsiveDialogFooter>
                        <ResponsiveDialogClose
                            render={
                                <Button variant={'ghost'} type={'button'}>
                                    {force ? 'Cancel' : 'Close'}
                                </Button>
                            }
                        />
                        {force && (
                            <Button
                                type={'submit'}
                                variant={'destructive'}
                                disabled={!matches}
                                loading={isPending}
                            >
                                Delete node and {servers}
                            </Button>
                        )}
                    </ResponsiveDialogFooter>
                </form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default ForceDeleteNodeDialog
