import { KeyGlyph } from '@/features/account/components/Passkey.tsx'
import SSHKeyCreateDialog from '@/features/account/components/SSHKeyCreateDialog.tsx'
import {
    deleteSSHKey,
    sshKeyAlgorithm,
    sshKeyQueries,
    useSSHKeys,
} from '@/features/account/ssh-keys/api.ts'
import { SSHKey } from '@/features/account/types.ts'
import useClipboard from '@/hooks/use-clipboard.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { isolate } from '@/utils/bidi.ts'
import { IconKey } from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'
import { format } from 'date-fns'
import { useRef, useState } from 'react'

import { Button } from '@/components/ui/Button'
import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardRow,
    CardTitle,
} from '@/components/ui/Card'
import { CardTable, type CardTableColumn } from '@/components/ui/CardTable'
import ConfirmWithAuthDialog from '@/components/ui/Dialog/ConfirmWithAuthDialog.tsx'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import Skeleton from '@/components/ui/Skeleton.tsx'
import Actions from '@/components/ui/Table/Actions.tsx'
import { toast } from '@/components/ui/Toast'

/** "Added Nov 20, 2026". */
const addedOn = (key: SSHKey) => `Added ${format(key.createdAt, 'MMM d, yyyy')}`

const KeychainCard = () => {
    const mutate = useQueryMutator<SSHKey[]>(sshKeyQueries.all())
    const [createOpen, setCreateOpen] = useState(false)
    const [keyToRemove, setKeyToRemove] = useState<SSHKey | null>(null)
    // Kept past close so the title doesn't blank during the exit transition.
    const removing = useRef<SSHKey | null>(null)
    if (keyToRemove) removing.current = keyToRemove
    const { copy } = useClipboard({ successMessage: 'Copied the public key' })

    const { data: keys, isLoading, isError, refetch } = useSSHKeys()

    const { mutateAsync: remove } = useMutation({
        mutationFn: (key: SSHKey) => deleteSSHKey(key.id),
        onSuccess: (_, key) => {
            mutate(keys => keys?.filter(k => k.id !== key.id))
            toast.add({ title: 'SSH key removed', type: 'success' })
        },
        onError: () =>
            toast.add({ title: "Couldn't remove the key", type: 'error' }),
    })

    // No column labels: the title says what the rows are and each value
    // reads on its own (a name, a key type, a date).
    const columns: CardTableColumn<SSHKey>[] = [
        {
            key: 'name',
            fill: true,
            // `max-w-0` lets the name truncate instead of widening the table.
            className: 'max-w-0',
            cell: key => (
                <span className={'flex min-w-0 items-center gap-3'}>
                    <KeyGlyph />
                    <span className={'flex min-w-0 flex-col'}>
                        <span className={'truncate font-medium'}>
                            {key.name}
                        </span>
                        {/* On a phone the type and date fold into a second
                            line. */}
                        <span
                            className={
                                'text-hint text-muted-foreground truncate tabular-nums sm:hidden'
                            }
                        >
                            {sshKeyAlgorithm(key.publicKey)} · {addedOn(key)}
                        </span>
                    </span>
                </span>
            ),
        },
        {
            key: 'type',
            className: 'text-muted-foreground whitespace-nowrap max-sm:hidden',
            cell: key => sshKeyAlgorithm(key.publicKey),
        },
        {
            key: 'added',
            className:
                'text-muted-foreground whitespace-nowrap tabular-nums max-sm:hidden',
            cell: addedOn,
        },
        {
            key: 'actions',
            cell: key => (
                <Actions>
                    <DropdownMenuItem onClick={() => copy(key.publicKey)}>
                        Copy public key
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        variant={'destructive'}
                        onClick={() => setKeyToRemove(key)}
                    >
                        Remove
                    </DropdownMenuItem>
                </Actions>
            ),
        },
    ]

    return (
        <>
            <Card>
                <CardHeader>
                    <CardTitle>SSH keys</CardTitle>
                    <CardAction>
                        <Button
                            variant={'outline'}
                            onClick={() => setCreateOpen(true)}
                        >
                            Add SSH key
                        </Button>
                    </CardAction>
                </CardHeader>
                {isError && !keys ? (
                    <CardContent>
                        <CollectionErrorState onRetry={refetch} />
                    </CardContent>
                ) : isLoading || !keys ? (
                    <CardContent variant={'rows'}>
                        <CardRow className={'min-h-12'}>
                            <Skeleton className={'h-5 w-full'} />
                        </CardRow>
                    </CardContent>
                ) : (
                    <CardTable
                        caption={'SSH keys'}
                        rows={keys}
                        rowKey={key => key.id}
                        columns={columns}
                        empty={
                            <SimpleEmptyState
                                illustration={'none'}
                                icon={IconKey}
                                title={'No SSH keys'}
                                description={'Add a key to use it on a server.'}
                            />
                        }
                    />
                )}
            </Card>

            <SSHKeyCreateDialog
                open={createOpen}
                onOpenChange={setCreateOpen}
            />

            {/* Removal is behind RequireIdentityConfirmation too, so it needs
                the gate the plain confirm() alert could not carry. */}
            <ConfirmWithAuthDialog
                subject={keyToRemove}
                onClose={() => setKeyToRemove(null)}
                title={`Remove ${isolate(removing.current?.name ?? 'SSH key')}?`}
                description={() =>
                    'Removing this key takes it off this list. Servers it was already added to keep it.'
                }
                confirmText={'Remove'}
                onConfirm={remove}
            />
        </>
    )
}

export default KeychainCard
