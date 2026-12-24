import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import { useDismissAddressChange } from '@/features/servers/detail/api.ts'
import { mustStayOff } from '@/features/servers/lifecycle.ts'
import type { Server } from '@/types/server.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'

import { formatDay } from '@/lib/dates.ts'

import { Button } from '@/components/ui/Button'
import { NoticeLine } from '@/components/ui/Notice'
import { toast } from '@/components/ui/Toast'

/**
 * A move gave the server other addresses or forwarded ports. The Addresses and
 * Port forwards cards have the old ones, until the owner dismisses this.
 */
const AddressChangeNotice = ({ server }: { server: Server }) => {
    const { t } = useLingui()
    const canManage = useAdminPermission('servers.manage')
    const dismiss = useDismissAddressChange(server.uuid)
    const change = server.addressChange

    // Until then the VM still has the old ones.
    if (!change || mustStayOff(server)) return null

    const date = formatDay(new Date(change.changedAt))

    return (
        <NoticeLine
            action={
                (server.isOwner || canManage) && (
                    <Button
                        variant={'outline'}
                        size={'sm'}
                        loading={dismiss.isPending}
                        onClick={() =>
                            dismiss.mutate(undefined, {
                                onError: error =>
                                    toast.add({
                                        title: t`Couldn’t dismiss the notice`,
                                        description: getApiErrorReason(error),
                                        type: 'error',
                                    }),
                            })
                        }
                    >
                        <Trans>Dismiss</Trans>
                    </Button>
                )
            }
        >
            {change.addresses.length > 0 ? (
                <Trans>This server’s addresses changed on {date}.</Trans>
            ) : (
                <Trans>This server’s forwarded ports changed on {date}.</Trans>
            )}
        </NoticeLine>
    )
}

export default AddressChangeNotice
