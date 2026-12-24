import { deleteToken, tokenQueries, useTokens } from '@/features/tokens/api.ts'
import CreateTokenModal from '@/features/tokens/components/CreateTokenModal.tsx'
import EditTokenNetworksModal from '@/features/tokens/components/EditTokenNetworksModal.tsx'
import {
    describeTokenExpiry,
    formatTokenExpiry,
    isTokenExpired,
} from '@/features/tokens/expiry.ts'
import {
    type ApiKey,
    type PaginatedApiKeys,
    summarizeAbilities,
    summarizeAllowedNetworks,
} from '@/features/tokens/types.ts'
import useDataTable from '@/hooks/use-data-table.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { cn } from '@/utils'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { IconPlus } from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'
import { format, formatDistanceToNow } from 'date-fns'
import { useState } from 'react'

import { Badge } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import { DataTable } from '@/components/ui/DataTable'
import DataTableColumnHeader from '@/components/ui/DataTable/DataTableColumnHeader.tsx'
import ConfirmWithAuthDialog from '@/components/ui/Dialog/ConfirmWithAuthDialog.tsx'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import ListPage from '@/components/ui/ListPage'
import Actions, { actionsColumn } from '@/components/ui/Table/Actions.tsx'
import LongText from '@/components/ui/Table/LongText.tsx'
import { toast } from '@/components/ui/Toast'
import UserAvatar from '@/components/ui/UserAvatar.tsx'

const formatLastUsed = (value: string | null) =>
    value ? formatDistanceToNow(new Date(value), { addSuffix: true }) : t`Never`

const TokenExpiry = ({ value }: { value: string | null }) => {
    if (value === null)
        return (
            <span>
                <Trans context={'expires'}>Never</Trans>
            </span>
        )

    return (
        <span
            className={cn(
                'whitespace-nowrap',
                isTokenExpired(value) && 'text-danger-text'
            )}
            title={format(new Date(value), 'PPp')}
        >
            {formatTokenExpiry(value)}
        </span>
    )
}

/** Who minted the token: their avatar beside their name (Servers board, Owner). */
const CreatedBy = ({ token }: { token: ApiKey }) =>
    token.createdBy ? (
        <span className={'flex min-w-0 items-center gap-2 whitespace-nowrap'}>
            <UserAvatar
                name={token.createdBy.name}
                src={token.createdBy.avatarUrl}
                className={'size-5 text-[11px]'}
            />
            <span className={'truncate'}>
                <LongText>{token.createdBy.name}</LongText>
            </span>
        </span>
    ) : (
        <span
            className={'text-faint whitespace-nowrap'}
            title={t`Made on the command line, or by an admin who has been deleted.`}
        >
            <Trans>No admin on record</Trans>
        </span>
    )

/** On a token the panel refuses because of what happened to the admin who made it. */
const BlockedBadge = ({ token }: { token: ApiKey }) => {
    if (!token.isCreatorBlocked) return null

    return (
        <Badge
            variant={'warning'}
            title={t`The admin who created it is suspended or can no longer manage API tokens.`}
        >
            <Trans>Blocked</Trans>
        </Badge>
    )
}

const TokensIndex = () => {
    const [creating, setCreating] = useState(false)
    const [editingToken, setEditingToken] = useState<ApiKey | null>(null)
    const [revokingToken, setRevokingToken] = useState<ApiKey | null>(null)
    const { queryParams, tableProps } = useDataTable()
    const { data, isPlaceholderData, isError, refetch } = useTokens(queryParams)
    const mutate = useQueryMutator<PaginatedApiKeys>(
        tokenQueries.list(queryParams).queryKey
    )

    const { mutateAsync: revoke } = useMutation({
        mutationFn: (token: ApiKey) => deleteToken(token.id),
        onSuccess: (_, token) => {
            mutate(data =>
                data
                    ? {
                          ...data,
                          items: data.items.filter(
                              item => item.id !== token.id
                          ),
                      }
                    : data
            )
            toast.add({ title: t`API token revoked`, type: 'success' })
        },
        onError: e =>
            toast.add({
                title: t`Couldn't revoke the token`,
                description: getApiErrorReason(e),
                type: 'error',
            }),
    })

    const renderActions = (token: ApiKey) => (
        <>
            <DropdownMenuItem onClick={() => setEditingToken(token)}>
                <Trans>Edit network access</Trans>
            </DropdownMenuItem>
            <DropdownMenuSeparator />
            <DropdownMenuItem
                variant={'destructive'}
                onClick={() => setRevokingToken(token)}
            >
                <Trans>Revoke</Trans>
            </DropdownMenuItem>
        </>
    )

    const columns: ColumnDef<ApiKey>[] = [
        {
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Name`} />
            ),
            accessorKey: 'name',
            enableHiding: false,
            meta: { skeletonWidth: '8rem' },
            cell: ({ row }) => (
                <span className={'flex items-center gap-2'}>
                    <span className={'text-foreground font-medium'}>
                        <LongText>{row.original.name}</LongText>
                    </span>
                    <BlockedBadge token={row.original} />
                </span>
            ),
        },
        {
            header: () => <Trans>Access</Trans>,
            id: 'abilities',
            meta: { skeletonWidth: '6rem' },
            cell: ({ row }) => (
                <span className={'text-muted-foreground whitespace-nowrap'}>
                    {summarizeAbilities(row.original.abilities)}
                </span>
            ),
        },
        {
            header: () => <Trans>Network access</Trans>,
            id: 'networkAccess',
            meta: { skeletonWidth: '8rem' },
            cell: ({ row }) => (
                <span
                    className={
                        'text-muted-foreground whitespace-nowrap tabular-nums'
                    }
                >
                    {summarizeAllowedNetworks(row.original.allowedNetworks)}
                </span>
            ),
        },
        {
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Created by`} />
            ),
            id: 'createdBy',
            accessorFn: token => token.createdBy?.name,
            meta: { skeletonWidth: '8rem' },
            cell: ({ row }) => (
                <span className={'text-muted-foreground'}>
                    <CreatedBy token={row.original} />
                </span>
            ),
        },
        {
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Last used`} />
            ),
            accessorKey: 'lastUsedAt',
            meta: { skeletonWidth: '6rem' },
            cell: ({ cell }) => (
                <span className={'text-muted-foreground whitespace-nowrap'}>
                    {formatLastUsed(cell.getValue<string | null>())}
                </span>
            ),
        },
        {
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Expires`} />
            ),
            accessorKey: 'expiresAt',
            meta: { skeletonWidth: '6rem' },
            cell: ({ cell }) => (
                <span className={'text-muted-foreground'}>
                    <TokenExpiry value={cell.getValue<string | null>()} />
                </span>
            ),
        },
        actionsColumn<ApiKey>(({ row }) => renderActions(row.original)),
    ]

    const createButton = (
        <Button onClick={() => setCreating(true)}>
            <IconPlus className={'size-4'} />
            <Trans>Create token</Trans>
        </Button>
    )

    const dialog = (
        <>
            <CreateTokenModal
                mutate={mutate}
                open={creating}
                onOpenChange={setCreating}
            />
            <EditTokenNetworksModal
                token={editingToken}
                onClose={() => setEditingToken(null)}
                mutate={mutate}
            />
            <ConfirmWithAuthDialog
                subject={revokingToken}
                onClose={() => setRevokingToken(null)}
                title={token => {
                    const name = isolate(token.name)

                    return t`Revoke ${name}?`
                }}
                description={() =>
                    t`Anything using this token loses access to the API immediately. This can't be undone.`
                }
                confirmText={t`Revoke`}
                onConfirm={revoke}
            />
        </>
    )

    return (
        <ListPage
            title={<Trans>API tokens</Trans>}
            count={data?.pagination.total}
            isLoading={!data && !isError}
            empty={{
                illustration: 'key',
                title: t`No API tokens`,
                description: t`Create a token to use the application API.`,
                action: createButton,
            }}
            dialogs={dialog}
        >
            <DataTable
                data={data}
                columns={columns}
                paginated
                toolbar
                isPlaceholderData={isPlaceholderData}
                isError={isError}
                onRetry={refetch}
                mobileRow={row => {
                    const token = row.original

                    return (
                        <div
                            role={'listitem'}
                            className={'flex items-center gap-3 py-3 pr-2 pl-4'}
                        >
                            <div
                                className={'flex min-w-0 flex-1 flex-col gap-1'}
                            >
                                <span className={'flex items-center gap-2'}>
                                    <span
                                        className={
                                            'text-foreground truncate font-medium'
                                        }
                                    >
                                        <LongText>{token.name}</LongText>
                                    </span>
                                    <BlockedBadge token={token} />
                                </span>
                                <span
                                    className={
                                        'text-hint text-muted-foreground flex flex-wrap items-center gap-x-3 gap-y-1'
                                    }
                                >
                                    <span>
                                        {summarizeAbilities(token.abilities)}
                                    </span>
                                    <span className={'tabular-nums'}>
                                        {summarizeAllowedNetworks(
                                            token.allowedNetworks
                                        )}
                                    </span>
                                    <span
                                        className={
                                            isTokenExpired(token.expiresAt)
                                                ? 'text-danger-text'
                                                : undefined
                                        }
                                    >
                                        {describeTokenExpiry(token.expiresAt)}
                                    </span>
                                </span>
                                <span
                                    className={
                                        'text-hint text-muted-foreground'
                                    }
                                >
                                    <CreatedBy token={token} />
                                </span>
                            </div>
                            <Actions>{renderActions(token)}</Actions>
                        </div>
                    )
                }}
                rightActions={createButton}
                {...tableProps}
            />
        </ListPage>
    )
}

export const Route = createLazyFileRoute('/_app/admin/_dashboard/tokens')({
    component: TokensIndex,
})
