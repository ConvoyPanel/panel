import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import { addressSearchQuery } from '@/features/ipam/blocks/addresses/api.ts'
import { nodeQueries } from '@/features/nodes/api.ts'
import { serverQueries as adminServerQueries } from '@/features/servers/admin/api.ts'
import { serverQueries } from '@/features/servers/api.ts'
import { matchLabel } from '@/features/servers/components/ServerMatch.tsx'
import { userQueries } from '@/features/users/api.ts'
import { AddressState } from '@/types/address.ts'
import { useLingui } from '@lingui/react/macro'
import { useDebouncedValue } from '@mantine/hooks'
import { IconBox, IconServer, IconUser, IconWorld } from '@tabler/icons-react'
import { useQuery } from '@tanstack/react-query'

import type {
    CommandEntry,
    CommandEntryGroup,
} from '@/components/ui/Navigation/NavSearchDialog.tsx'
import matchEntries from '@/components/ui/Navigation/match-entries.ts'

const PER_PAGE = 5
/** An address, or the start of one. */
const ADDRESS = /^[0-9a-f]*[.:][0-9a-f.:]*(?:\/\d*)?$/i

interface Options {
    open: boolean
    search: string
    isStaff: boolean
}

/** The servers, nodes, users and addresses the API finds for a search. */
const useEntitySearch = ({ open, search, isStaff }: Options) => {
    const { t } = useLingui()
    const term = search.trim()
    const [settled] = useDebouncedValue(term, 200)
    const isSearch = open && settled.length > 0
    const params = {
        page: 1,
        perPage: PER_PAGE,
        filters: { '*': settled },
    }

    const canSearch = {
        servers: useAdminPermission('servers.read'),
        nodes: useAdminPermission('nodes.read'),
        users: useAdminPermission('users.read'),
        addresses: useAdminPermission('address-block-groups.read'),
    }
    const queries = {
        // A customer's own servers are what they came for, so they're listed
        // before anything is typed.
        ownServers: useQuery({
            ...serverQueries.list({
                perPage: PER_PAGE,
                filter: settled ? { '*': settled } : undefined,
            }),
            enabled: isSearch || (open && !isStaff),
        }),
        servers: useQuery({
            ...adminServerQueries.list({ ...params, sorts: { name: 'asc' } }),
            enabled: isSearch && canSearch.servers,
        }),
        nodes: useQuery({
            ...nodeQueries.list({ ...params, sorts: { displayName: 'asc' } }),
            enabled: isSearch && canSearch.nodes,
        }),
        users: useQuery({
            ...userQueries.list({ ...params, sorts: { name: 'asc' } }),
            enabled: isSearch && canSearch.users,
        }),
        addresses: useQuery({
            ...addressSearchQuery(settled, PER_PAGE),
            enabled: isSearch && canSearch.addresses && ADDRESS.test(settled),
        }),
    }

    const all: [keyof typeof queries, string, CommandEntry[]][] = [
        [
            'ownServers',
            t`My servers`,
            (queries.ownServers.data?.items ?? []).map(server => ({
                id: `own-server:${server.uuid}`,
                icon: IconServer,
                label: server.name,
                detail: server.match
                    ? matchLabel(server.match)
                    : server.hostname,
                to: `/servers/${server.uuidShort}`,
            })),
        ],
        [
            'servers',
            t`Servers`,
            (queries.servers.data?.items ?? []).map(server => ({
                id: `server:${server.id}`,
                icon: IconServer,
                label: server.name,
                detail: server.match
                    ? matchLabel(server.match)
                    : server.hostname,
                to: `/admin/servers/${server.id}`,
            })),
        ],
        [
            'nodes',
            t`Nodes`,
            (queries.nodes.data?.items ?? []).map(node => ({
                id: `node:${node.id}`,
                icon: IconBox,
                label: node.displayName,
                detail: node.fqdn,
                to: `/admin/nodes/${node.id}`,
            })),
        ],
        [
            'users',
            t`Users`,
            (queries.users.data?.items ?? []).map(user => ({
                id: `user:${user.id}`,
                icon: IconUser,
                label: user.name,
                detail: user.email,
                to: `/admin/users/${user.id}`,
            })),
        ],
        [
            'addresses',
            t`IP addresses`,
            (queries.addresses.data?.items ?? []).map(address => ({
                id: `address:${address.id}`,
                icon: IconWorld,
                label: address.ip,
                detail:
                    address.server?.name ??
                    (address.state === AddressState.Available
                        ? t`Available`
                        : t`Reserved`),
                to: `/admin/ipam/${address.addressBlock?.addressBlockGroupId}/blocks/${address.addressBlockId}`,
                search: { query: address.ip },
            })),
        ],
    ]

    const groups = all
        .map(([key, label, items]): CommandEntryGroup => {
            const { isEnabled, isPlaceholderData } = queries[key]

            return {
                label,
                items: !isEnabled
                    ? []
                    : term !== settled || isPlaceholderData
                      ? // Rows of the search before this one. Enter opens the
                        // first row, so only those that still fit stay.
                        matchEntries(items, term)
                      : items,
            }
        })
        .filter(({ items }) => items.length > 0)

    return {
        groups,
        isSearching:
            term !== settled ||
            Object.values(queries).some(
                query =>
                    query.isEnabled &&
                    query.isFetching &&
                    (query.isPending || query.isPlaceholderData)
            ),
    }
}

export default useEntitySearch
