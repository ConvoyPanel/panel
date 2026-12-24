import { detachNode } from '@/features/ipam/api.ts'
import useAsyncFunction from '@/hooks/use-async-function.ts'
import { Route } from '@/routes/_app/admin/_dashboard/ipam/$addressBlockGroupId.tsx'
import {
    NetworkInterface,
    PaginatedNetworkInterfaces,
} from '@/types/network-interface.ts'
import { Mutator } from '@/types/query.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { plural } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'

import { Button } from '@/components/ui/Button'
import {
    ResponsiveDialog,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogDescription,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

interface Props {
    mutate: Mutator<PaginatedNetworkInterfaces>
    networkInterface: NetworkInterface | null
    open: boolean
    onOpenChange: (open: boolean) => void
}

/** Detaches the pool from one bridge, the row it was opened from. */
const DetachNodeModal = ({
    mutate,
    networkInterface,
    open,
    onOpenChange,
}: Props) => {
    const { t } = useLingui()
    const { addressBlockGroupId } = Route.useParams()

    const [state, submit] = useAsyncFunction(async () => {
        try {
            if (!networkInterface) return

            await detachNode(
                Number(addressBlockGroupId),
                networkInterface.nodeId,
                networkInterface.id
            )
            await mutate(data => {
                if (!data) return

                return {
                    ...data,
                    items: data.items.filter(
                        item => item.id !== networkInterface.id
                    ),
                }
            }, false)
            toast.add({ title: t`Bridge detached`, type: 'success' })
            onOpenChange(false)
        } catch (e) {
            toast.add({
                title: t`Couldn't detach the bridge`,
                description: getApiErrorMessage(e, '') || undefined,
                type: 'error',
            })
            throw e
        }
    })

    const bridge = networkInterface?.name
    const node = networkInterface?.node?.displayName
    const servers = networkInterface?.poolServersCount ?? 0

    return (
        <ResponsiveDialog open={open} onOpenChange={onOpenChange}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        {!bridge ? (
                            <Trans>Detach bridge?</Trans>
                        ) : node ? (
                            <Trans>
                                Detach {bridge} on <bdi>{node}</bdi>?
                            </Trans>
                        ) : (
                            <Trans>Detach {bridge}?</Trans>
                        )}
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        <Trans>
                            Servers on this bridge stop getting new addresses
                            from this pool. The node's other bridges keep it.
                        </Trans>
                        {servers > 0 && (
                            <>
                                {' '}
                                {plural(servers, {
                                    one: '# server here keeps its addresses from the pool.',
                                    other: '# servers here keep their addresses from the pool.',
                                })}
                            </>
                        )}
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <ResponsiveDialogFooter>
                    <ResponsiveDialogClose
                        render={
                            <Button variant='ghost'>
                                <Trans>Cancel</Trans>
                            </Button>
                        }
                    />
                    <Button
                        autoFocus
                        loading={state.loading}
                        variant='destructive'
                        onClick={submit}
                    >
                        <Trans>Detach</Trans>
                    </Button>
                </ResponsiveDialogFooter>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default DetachNodeModal
