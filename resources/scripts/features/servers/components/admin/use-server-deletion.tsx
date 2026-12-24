import { serverQueries, useDeleteServer } from '@/features/servers/admin/api.ts'
import DeleteServerDialog from '@/features/servers/components/admin/DeleteServerDialog.tsx'
import type { Server } from '@/types/server.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { useLingui } from '@lingui/react/macro'
import { useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

import { toast } from '@/components/ui/Toast'

interface Options {
    /** Runs after the API accepts the delete. The overview leaves for the list. */
    onDeleted?: () => void | Promise<void>
}

/**
 * Deleting a server from the admin area. Shared by the server's overview and
 * the server list, so both ask the same way.
 *
 * Returns the dialog to render once on the page, because a menu item that
 * opens it unmounts with its menu.
 */
const useServerDeletion = ({ onDeleted }: Options = {}) => {
    const { t } = useLingui()
    const [pending, setPending] = useState<Server | null>(null)
    const remove = useDeleteServer()

    const dialog = (
        <DeleteServerDialog
            server={
                pending && {
                    name: pending.name,
                    owner: pending.owner?.name,
                    isSwitchPending: pending.isSwitchPending,
                }
            }
            allowKeep
            isPending={remove.isPending}
            onOpenChange={() => setPending(null)}
            onConfirm={({ noPurge }) => {
                const server = pending
                if (!server) return

                const name = isolate(server.name)

                remove.mutate(
                    { uuid: server.uuid, noPurge },
                    {
                        onSuccess: async () => {
                            setPending(null)
                            toast.add({
                                title: noPurge
                                    ? t`Removed ${name} from Convoy`
                                    : t`Deleting ${name}`,
                                type: 'success',
                            })
                            // Before the refetch: the server's own page would
                            // fail to load what is gone.
                            await onDeleted?.()
                            await queryClient.invalidateQueries({
                                queryKey: serverQueries.all(),
                            })
                        },
                        onError: e =>
                            toast.add({
                                title: getApiErrorMessage(
                                    e,
                                    t`Couldn't delete the server`
                                ),
                                type: 'error',
                            }),
                    }
                )
            }}
        />
    )

    return { requestDelete: setPending, dialog }
}

export default useServerDeletion
