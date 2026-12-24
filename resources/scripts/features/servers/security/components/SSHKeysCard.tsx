import { useSSHKeys } from '@/features/account/ssh-keys/api.ts'
import {
    describeSSHKey,
    serverSSHKeyQueries,
    updateServerSSHKeys,
    useServerSSHKeys,
} from '@/features/servers/security/api.ts'
import PasteKeyDialog from '@/features/servers/security/components/PasteKeyDialog.tsx'
import useUnsavedChanges from '@/hooks/use-unsaved-changes.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import {
    IconClipboard,
    IconKey,
    IconPlus,
    IconTrash,
} from '@tabler/icons-react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useEffect, useMemo, useState } from 'react'

import { Badge } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import {
    Card,
    CardContent,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/DropdownMenu'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import {
    Item,
    ItemActions,
    ItemContent,
    ItemMedia,
    ItemTitle,
    OverflowItemGroup,
} from '@/components/ui/Item'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'

const sameSet = (a: string[], b: string[]) =>
    a.length === b.length &&
    [...a].sort().join('\n') === [...b].sort().join('\n')

interface Props {
    uuid: string
}

const SSHKeysCard = ({ uuid }: Props) => {
    const { t } = useLingui()
    const queryClient = useQueryClient()
    const {
        data: serverKeys,
        isLoading,
        isError,
        refetch,
    } = useServerSSHKeys(uuid)
    const { data: keychain } = useSSHKeys()

    const [keys, setKeys] = useState<string[]>([])
    const [pasteOpen, setPasteOpen] = useState(false)

    // Seed the working copy from the server, and re-seed whenever the saved set changes (e.g. after
    // a successful save invalidates the query).
    useEffect(() => {
        if (serverKeys) setKeys(serverKeys)
    }, [serverKeys])

    const dirty = useMemo(
        () => (serverKeys ? !sameSet(keys, serverKeys) : false),
        [keys, serverKeys]
    )
    useUnsavedChanges(dirty)

    // Keychain keys not already on the server (compared by the normalized public-key text).
    const available = useMemo(() => {
        const present = new Set(keys.map(k => k.trim()))
        return (keychain ?? []).filter(k => !present.has(k.publicKey.trim()))
    }, [keychain, keys])

    const addKeys = (incoming: string[]) =>
        setKeys(prev => {
            const present = new Set(prev.map(k => k.trim()))
            const additions = incoming.filter(k => !present.has(k.trim()))
            if (additions.length === 0) {
                toast.add({
                    title: t`That key is already on this server`,
                    type: 'info',
                })
                return prev
            }
            return [...prev, ...additions]
        })

    const { mutate: save, isPending } = useMutation({
        mutationFn: () => updateServerSSHKeys(uuid, keys),
        onSuccess: ({ isAddedToGuest, isRemovedFromGuest }) => {
            queryClient.invalidateQueries({
                queryKey: serverSSHKeyQueries.all(uuid),
            })
            toast.add(
                isRemovedFromGuest === false
                    ? {
                          title: t`SSH keys saved, but the removed key still works`,
                          description: t`The guest agent couldn’t remove it. Delete its line from ~/.ssh/authorized_keys in the server.`,
                          type: 'warning',
                      }
                    : isAddedToGuest === false
                      ? {
                            title: t`SSH keys saved`,
                            description: t`New ones work after the next restart.`,
                            type: 'success',
                        }
                      : { title: t`SSH keys updated`, type: 'success' }
            )
        },
        onError: e =>
            toast.add({
                title: t`Couldn’t update the SSH keys`,
                description: getApiErrorReason(e),
                type: 'error',
            }),
    })

    const empty = (
        <SimpleEmptyState
            icon={IconKey}
            illustration={'key'}
            title={t`No SSH keys`}
            description={t`None are set in the panel. Keys added inside the server aren’t listed here.`}
        />
    )

    return (
        <>
            <Card>
                <CardHeader>
                    <CardTitle>
                        <Trans>SSH keys</Trans>
                    </CardTitle>
                </CardHeader>
                <CardContent className={'flex flex-col'}>
                    {isError && !serverKeys ? (
                        <CollectionErrorState onRetry={refetch} />
                    ) : isLoading ? (
                        // As tall as the empty card, so the cards under it
                        // aren't pushed down.
                        <div className={'relative flex'}>
                            <div className={'invisible flex-1'}>{empty}</div>
                            <Skeleton className={'absolute inset-0'} />
                        </div>
                    ) : keys.length > 0 ? (
                        <OverflowItemGroup
                            max={4}
                            title={t`SSH keys`}
                            rows={keys.map(key => {
                                const { algorithm, comment } =
                                    describeSSHKey(key)
                                const named = (keychain ?? []).find(
                                    k => k.publicKey.trim() === key.trim()
                                )
                                return (
                                    <Item
                                        key={key}
                                        variant={'muted'}
                                        size={'sm'}
                                    >
                                        <ItemMedia variant={'icon'}>
                                            <IconKey />
                                        </ItemMedia>
                                        <ItemContent
                                            className={'overflow-x-hidden'}
                                        >
                                            <ItemTitle className={'truncate'}>
                                                {named?.name ??
                                                    comment ??
                                                    t`One-off key`}
                                            </ItemTitle>
                                            <Badge
                                                variant={'secondary'}
                                                className={'w-fit font-mono'}
                                            >
                                                {algorithm}
                                            </Badge>
                                        </ItemContent>
                                        <ItemActions>
                                            <Button
                                                variant={'ghost'}
                                                size={'icon'}
                                                aria-label={t`Remove SSH key`}
                                                onClick={() =>
                                                    setKeys(prev =>
                                                        prev.filter(
                                                            k => k !== key
                                                        )
                                                    )
                                                }
                                            >
                                                <IconTrash
                                                    className={'h-4 w-4'}
                                                />
                                            </Button>
                                        </ItemActions>
                                    </Item>
                                )
                            })}
                        />
                    ) : (
                        empty
                    )}

                    <div
                        className={'mt-4 flex shrink-0 flex-wrap gap-2'}
                        hidden={isError && !serverKeys}
                    >
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button
                                    variant={'outline'}
                                    disabled={available.length === 0}
                                >
                                    <IconPlus className={'size-4'} />
                                    <Trans>Add from keychain</Trans>
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align={'start'}>
                                <DropdownMenuGroup>
                                    <DropdownMenuLabel>
                                        <Trans>Your keychain</Trans>
                                    </DropdownMenuLabel>
                                    {available.map(k => (
                                        <DropdownMenuItem
                                            key={k.id}
                                            onClick={() =>
                                                addKeys([k.publicKey])
                                            }
                                        >
                                            {k.name}
                                        </DropdownMenuItem>
                                    ))}
                                </DropdownMenuGroup>
                            </DropdownMenuContent>
                        </DropdownMenu>

                        <Button
                            variant={'outline'}
                            onClick={() => setPasteOpen(true)}
                        >
                            <IconClipboard className={'size-4'} />
                            <Trans>Paste a key</Trans>
                        </Button>
                    </div>
                </CardContent>
                {dirty && (
                    <CardFooter>
                        <span>
                            <Trans>
                                New keys are added at once if the guest agent is
                                running, otherwise on the next boot. That boot
                                also gives the server new host keys.
                            </Trans>
                        </span>
                        <div className={'flex items-center gap-2'}>
                            <Button
                                variant={'outline'}
                                onClick={() =>
                                    serverKeys && setKeys(serverKeys)
                                }
                                disabled={isPending}
                            >
                                <Trans>Reset</Trans>
                            </Button>
                            <Button onClick={() => save()} loading={isPending}>
                                <Trans>Save changes</Trans>
                            </Button>
                        </div>
                    </CardFooter>
                )}
            </Card>

            <PasteKeyDialog
                open={pasteOpen}
                onOpenChange={setPasteOpen}
                onAdd={addKeys}
            />
        </>
    )
}

export default SSHKeysCard
