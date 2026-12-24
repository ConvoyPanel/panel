import { useSetServerSuspension } from '@/features/servers/admin/api.ts'
import { type Server, ServerLifecycle } from '@/types/server.ts'
import { isolate } from '@/utils/bidi.ts'
import { useLingui } from '@lingui/react/macro'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { toast } from '@/components/ui/Toast'

/** The API refuses a suspension once the server is being deleted, or its deletion failed. */
export const canSetSuspension = (server: Server): boolean =>
    server.lifecycle !== ServerLifecycle.Deleting &&
    server.lifecycle !== ServerLifecycle.DeletionFailed

/**
 * Suspending one server or lifting its suspension, from its page and from its
 * row in the list, so both ask the same way.
 */
const useServerSuspension = () => {
    const { t } = useLingui()
    const confirm = useConfirmationStore(store => store.confirm)
    const { mutateAsync, isPending } = useSetServerSuspension()

    // The API force-stops the guest on suspend, and on unsuspend starts one
    // that was running, so the confirmation says so.
    const toggle = async (server: Server) => {
        const name = isolate(server.name)
        const suspended = !!server.suspendedAt
        const ok = await confirm({
            ...(suspended
                ? {
                      title: t`Unsuspend ${name}?`,
                      description: t`Its owner can use it again. It starts if it was running when it was suspended.`,
                      confirmText: t`Unsuspend`,
                  }
                : {
                      title: t`Suspend ${name}?`,
                      description: t`The server is stopped without shutting down, and its owner can’t use it until it’s unsuspended. Anything on it that isn’t saved is lost.`,
                      confirmText: t`Suspend`,
                      confirmButton: { variant: 'destructive' as const },
                  }),
            action: () =>
                mutateAsync({ uuid: server.uuid, suspended: !suspended }),
            actionError: suspended
                ? t`Couldn’t unsuspend the server`
                : t`Couldn’t suspend the server`,
        })

        if (ok) {
            toast.add({
                title: suspended
                    ? t`Unsuspended ${name}`
                    : t`Suspended ${name}`,
                type: 'success',
            })
        }
    }

    return { toggle, isPending }
}

export default useServerSuspension
