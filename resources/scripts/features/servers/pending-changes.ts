import type { Server } from '@/types/server.ts'
import { formatAmount } from '@/utils/format.ts'
import { joinList } from '@/utils/list.ts'
import { t } from '@lingui/core/macro'

/** One change as it reads after "the new": "hostname", "2 GiB memory". */
const describeChange = (
    { change }: App.Data.Server.PendingChangeData,
    server: Pick<Server, 'cpu' | 'memory'>
): string => {
    switch (change) {
        case 'password':
            return t`password`
        case 'ssh_keys':
            return t`SSH keys`
        case 'hostname':
            return t`hostname`
        case 'nameservers':
            return t`nameservers`
        case 'addresses':
            return t`IP addresses`
        case 'memory': {
            const size = formatAmount(server.memory)

            return t`${size} memory`
        }
        case 'cpu':
            return `${server.cpu} vCPU`
        case 'boot_order':
            return t`boot order`
        case 'hardware':
            return t`hardware settings`
    }
}

/** "password, hostname and 2 GiB memory", never broken inside one of them. */
export const describePendingChanges = (
    server: Pick<Server, 'cpu' | 'memory' | 'pendingChanges'>
): string =>
    joinList(
        server.pendingChanges.map(change =>
            describeChange(change, server).replace(/ /g, '\u00a0')
        )
    )
