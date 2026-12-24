import { userQueries } from '@/features/users/api.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'

import { queryClient } from '@/lib/query-client.ts'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { toast } from '@/components/ui/Toast'

interface Args<T> {
    /** The cached list this credential lives in, so the row can leave without a refetch. */
    queryKey: readonly unknown[]
    remove: (item: T) => Promise<void>
    /*
     * Every string is authored rather than derived from one noun. Case-folding a noun to build a
     * sentence works until the noun is an initialism: `'SSH key'.toLowerCase()` asks the operator
     * to confirm they want to "Revoke ssh key?".
     */
    /** The dialog's title, naming the credential: `Revoke Work laptop?`. */
    question: (item: T) => string
    successTitle: string
    errorTitle: string
    /** That it stops working at once, and what the account loses. */
    description: (item: T) => string
    /** The button says what it does — an OAuth provider is unlinked, not revoked. */
    confirmText?: string
}

/**
 * Confirm, revoke, drop the row — shared by the four credential cards so that taking away an SSH
 * key and taking away a passkey behave and read the same way.
 *
 * Revoking is destructive and immediate, so it always asks first. There is no undo: a passkey
 * cannot be put back by an admin at all, and the account has to enroll a new one.
 */
const useCredentialRevocation = <T extends { id: number }>({
    queryKey,
    remove,
    question,
    successTitle,
    errorTitle,
    description,
    confirmText,
}: Args<T>) => {
    const { t } = useLingui()
    const confirm = useConfirmationStore(state => state.confirm)
    const mutateCache = useQueryMutator<T[]>(queryKey)

    const { mutate } = useMutation({
        mutationFn: remove,
        onSuccess: (_, item) => {
            mutateCache(items => items?.filter(entry => entry.id !== item.id))
            toast.add({ title: successTitle, type: 'success' })
            // The detail payload carries these as counts, and the header is on the same screen.
            void queryClient.invalidateQueries({ queryKey: userQueries.all() })
        },
        onError: e =>
            toast.add({
                title: errorTitle,
                description: getApiErrorReason(e),
                type: 'error',
            }),
    })

    return async (item: T) => {
        const confirmed = await confirm({
            title: question(item),
            description: description(item),
            confirmText: confirmText ?? t`Revoke`,
            confirmButton: { variant: 'destructive' },
        })

        if (confirmed) mutate(item)
    }
}

export default useCredentialRevocation
