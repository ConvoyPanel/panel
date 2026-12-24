import { useUnsuspendServer } from '@/features/servers/admin/api.ts'
import { type Server, ServerLifecycle } from '@/types/server.ts'
import { isolate } from '@/utils/bidi.ts'
import { useLingui } from '@lingui/react/macro'
import { useState } from 'react'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { toast } from '@/components/ui/Toast'

import SuspendServerDialog from './detail/SuspendServerDialog.tsx'

/** The API refuses a suspension once the server is being deleted, or its deletion failed. */
export const canSetSuspension = (server: Server): boolean =>
    server.lifecycle !== ServerLifecycle.Deleting &&
    server.lifecycle !== ServerLifecycle.DeletionFailed

/** Asks, then gives a suspended server back to its owner. */
export const useUnsuspend = () => {
    const { t } = useLingui()
    const confirm = useConfirmationStore(store => store.confirm)
    const { mutateAsync, isPending } = useUnsuspendServer()

    const unsuspend = async (server: Server) => {
        const name = isolate(server.name)
        const isDone = await confirm({
            title: t`Unsuspend ${name}?`,
            // The API starts one that was running, so the confirmation says so.
            description: t`Its owner can use it again. It starts if it was running when it was suspended.`,
            confirmText: t`Unsuspend`,
            action: () => mutateAsync(server.uuid),
            actionError: t`Couldn’t unsuspend the server`,
        })

        if (isDone)
            toast.add({ title: t`Unsuspended ${name}`, type: 'success' })
    }

    return { unsuspend, isPending }
}

/**
 * Suspending one server or lifting its suspension, from its page and from its
 * row in the list, so both ask the same way. The page renders `dialog`.
 */
const useServerSuspension = () => {
    const { unsuspend, isPending } = useUnsuspend()
    // The last one stays while its dialog closes.
    const [suspending, setSuspending] = useState<Server | null>(null)
    const [isOpen, setOpen] = useState(false)

    const toggle = (server: Server) => {
        if (server.suspendedAt) {
            void unsuspend(server)

            return
        }

        setSuspending(server)
        setOpen(true)
    }

    return {
        toggle,
        isPending,
        dialog: suspending && (
            <SuspendServerDialog
                server={suspending}
                open={isOpen}
                onOpenChange={setOpen}
            />
        ),
    }
}

export default useServerSuspension
