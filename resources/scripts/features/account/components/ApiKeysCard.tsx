import {
    type ApiKey,
    apiKeyQueries,
    apiKeyScopeLabel,
    deleteApiKey,
    useApiKeys,
} from '@/features/account/api-keys/api.ts'
import ApiKeyCreateDialog from '@/features/account/components/ApiKeyCreateDialog.tsx'
import {
    describeTokenExpiry,
    isTokenExpired,
} from '@/features/tokens/expiry.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { cn } from '@/utils'
import { isolate } from '@/utils/bidi.ts'
import { IconApi } from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'
import { formatDistanceToNow } from 'date-fns'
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
import { DropdownMenuItem } from '@/components/ui/DropdownMenu'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import Skeleton from '@/components/ui/Skeleton.tsx'
import Actions from '@/components/ui/Table/Actions.tsx'
import { toast } from '@/components/ui/Toast'

const scopeLabel = apiKeyScopeLabel

const lastUsed = (key: ApiKey) =>
    key.lastUsedAt
        ? `Used ${formatDistanceToNow(key.lastUsedAt, { addSuffix: true })}`
        : 'Never used'

// No column labels: the title says what the rows are, and each value says
// what it is ("Never used", "Expires in 3 months").
const columns = (
    onRevoke: (key: ApiKey) => void
): CardTableColumn<ApiKey>[] => [
    {
        key: 'name',
        fill: true,
        // `max-w-0` lets the name truncate instead of widening the table.
        className: 'max-w-0',
        cell: key => (
            <span className={'flex min-w-0 flex-col'}>
                <span className={'truncate font-medium'}>{key.name}</span>
                {/* On a phone the access and expiry fold into a second
                    line. */}
                <span
                    className={
                        'text-hint text-muted-foreground truncate sm:hidden'
                    }
                >
                    {scopeLabel(key.abilities)} ·{' '}
                    <span
                        className={cn(
                            isTokenExpired(key.expiresAt) && 'text-danger-text'
                        )}
                    >
                        {describeTokenExpiry(key.expiresAt)}
                    </span>
                </span>
            </span>
        ),
    },
    {
        key: 'scope',
        className: 'text-muted-foreground whitespace-nowrap max-sm:hidden',
        cell: key => scopeLabel(key.abilities),
    },
    {
        key: 'used',
        className: 'text-muted-foreground whitespace-nowrap max-sm:hidden',
        cell: lastUsed,
    },
    {
        key: 'expires',
        className: 'max-sm:hidden',
        cell: key => (
            <span
                className={cn(
                    'whitespace-nowrap',
                    isTokenExpired(key.expiresAt)
                        ? 'text-danger-text'
                        : 'text-muted-foreground'
                )}
            >
                {describeTokenExpiry(key.expiresAt)}
            </span>
        ),
    },
    {
        key: 'actions',
        cell: key => (
            <Actions>
                <DropdownMenuItem
                    variant={'destructive'}
                    onClick={() => onRevoke(key)}
                >
                    Revoke
                </DropdownMenuItem>
            </Actions>
        ),
    },
]

const ApiKeysCard = () => {
    const mutate = useQueryMutator<ApiKey[]>(apiKeyQueries.all())
    const [createOpen, setCreateOpen] = useState(false)
    const [keyToRevoke, setKeyToRevoke] = useState<ApiKey | null>(null)
    // Kept past close so the title doesn't blank during the exit transition.
    const revoking = useRef<ApiKey | null>(null)
    if (keyToRevoke) revoking.current = keyToRevoke

    const { data: keys, isLoading, isError, refetch } = useApiKeys()

    const { mutateAsync: revoke } = useMutation({
        mutationFn: (apiKey: ApiKey) => deleteApiKey(apiKey.id),
        onSuccess: (_, apiKey) => {
            mutate(keys => keys?.filter(k => k.id !== apiKey.id))
            toast.add({ title: 'Token revoked', type: 'success' })
        },
        onError: () =>
            toast.add({ title: "Couldn't revoke the token", type: 'error' }),
    })

    return (
        <>
            <Card>
                <CardHeader>
                    <CardTitle>API tokens</CardTitle>
                    <CardAction>
                        <Button
                            variant={'outline'}
                            onClick={() => setCreateOpen(true)}
                        >
                            Create token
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
                        caption={'API tokens'}
                        rows={keys}
                        rowKey={key => key.id}
                        columns={columns(setKeyToRevoke)}
                        empty={
                            <SimpleEmptyState
                                illustration={'none'}
                                icon={IconApi}
                                title={'No API tokens'}
                                description={'Create a token to use the API.'}
                            />
                        }
                    />
                )}
            </Card>

            <ApiKeyCreateDialog
                open={createOpen}
                onOpenChange={setCreateOpen}
            />

            {/* Revoking is behind RequireIdentityConfirmation too, so it needs
                the gate the plain confirm() alert could not carry. */}
            <ConfirmWithAuthDialog
                subject={keyToRevoke}
                onClose={() => setKeyToRevoke(null)}
                title={`Revoke ${isolate(revoking.current?.name ?? 'token')}?`}
                description={() =>
                    "Anything using this token loses access to the API immediately. This can't be undone."
                }
                confirmText={'Revoke'}
                onConfirm={revoke}
            />
        </>
    )
}

export default ApiKeysCard
