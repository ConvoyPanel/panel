import { useConfirmGuest } from '@/features/servers/admin/api.ts'
import { describeServerFlag } from '@/features/servers/flag-copy.ts'
import type { Server } from '@/types/server.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'
import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Button } from '@/components/ui/Button'
import { toast } from '@/components/ui/Toast'

/**
 * Why the server is flagged. One whose VM Convoy didn't recognize also gets
 * the button that settles it.
 */
const ServerFlagAlert = ({ server }: { server: Server }) => {
    const { t } = useLingui()
    const confirm = useConfirmationStore(state => state.confirm)
    const guest = useConfirmGuest()

    if (!server.flagReason) return null

    const confirmGuest = async () => {
        const { name, vmid } = server

        const confirmed = await confirm({
            title: t`Is VM ${vmid} ${name}'s?`,
            description: t`Convoy will start, stop, rebuild and delete it as ${name}. Compare its disks and addresses in Proxmox first.`,
            confirmText: t`This is its VM`,
            placement: 'center',
        })

        if (!confirmed) return

        guest.mutate(server.uuid, {
            onError: e =>
                toast.add({
                    title: getApiErrorMessage(e, t`Couldn't confirm the VM`),
                    type: 'error',
                }),
        })
    }

    return (
        <Alert variant={'warning'}>
            <AlertTitle>
                <Trans>Flagged</Trans>
            </AlertTitle>
            <AlertDescription>
                <p>
                    {describeServerFlag(
                        server.flagReason,
                        server.flagProperties
                    )}
                </p>
                {server.flagReason === 'identity_mismatch' && (
                    <Button
                        variant={'outline'}
                        size={'sm'}
                        className={'mt-2'}
                        loading={guest.isPending}
                        onClick={confirmGuest}
                    >
                        <Trans>This is its VM</Trans>
                    </Button>
                )}
            </AlertDescription>
        </Alert>
    )
}

export default ServerFlagAlert
