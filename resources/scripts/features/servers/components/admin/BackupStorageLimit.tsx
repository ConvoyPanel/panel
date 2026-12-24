import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import { storageInventoryQuery } from '@/features/nodes/storages/api.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'

import { LimitField } from '@/components/ui/Forms'

/**
 * How much space all of a server's backups can take. On a Proxmox Backup Server
 * that isn't the sum of their sizes, which only matters to whoever has one.
 */
const BackupStorageLimit = ({ name }: { name: string }) => {
    const { t } = useLingui()
    const { data: hasBackupServer } = useQuery({
        ...storageInventoryQuery,
        enabled: useAdminPermission('nodes.read'),
        select: storages => storages.some(storage => storage.pveType === 'pbs'),
    })

    return (
        <LimitField
            name={name}
            label={t`Backup storage`}
            description={
                hasBackupServer && (
                    <Trans>
                        On a Proxmox Backup Server, a backup counts only what it
                        added. If that can’t be read, it counts its full size.
                    </Trans>
                )
            }
            suffix={'GiB'}
            offLabel={t`Unlimited`}
            inputMode={'decimal'}
            min={0}
            step={'any'}
        />
    )
}

export default BackupStorageLimit
