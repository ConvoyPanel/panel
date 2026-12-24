import {
    deleteWebhook,
    rotateWebhookSecret,
    testWebhook,
    webhookQueries,
} from '@/features/webhooks/api.ts'
import { type Webhook, webhookName } from '@/features/webhooks/types.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { useLingui } from '@lingui/react/macro'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { toast } from '@/components/ui/Toast'

interface Options {
    /** Runs after a delete lands, e.g. to leave the deleted webhook's page. */
    onDeleted?: () => void
}

/**
 * The row actions a webhook has on both the list and its own page: send a
 * test, rotate the secret, delete. Shared so the two can't word or confirm
 * them differently.
 *
 * A rotation's new secret comes back as `secret`; render it with
 * `WebhookSecretDialog` and call `clearSecret` when it closes.
 */
const useWebhookActions = ({ onDeleted }: Options = {}) => {
    const { t } = useLingui()
    const queryClient = useQueryClient()
    const confirm = useConfirmationStore(state => state.confirm)
    const mutateLists = useQueryMutator(webhookQueries.lists())
    const [secret, setSecret] = useState<string | null>(null)

    // The detail key prefixes the deliveries key, so this refreshes both.
    const refresh = (webhook: Webhook) =>
        Promise.all([
            mutateLists(),
            queryClient.invalidateQueries({
                queryKey: webhookQueries.detail(webhook.uuid).queryKey,
            }),
        ])

    const { mutate: sendTest } = useMutation({
        mutationFn: (webhook: Webhook) => testWebhook(webhook.uuid),
        onSuccess: (_, webhook) => {
            toast.add({ title: t`Test sent`, type: 'success' })
            void refresh(webhook)
        },
        onError: e =>
            toast.add({
                title: t`Couldn't send the test`,
                description: getApiErrorReason(e),
                type: 'error',
            }),
    })

    const confirmRotate = async (webhook: Webhook) => {
        const name = isolate(webhookName(webhook))
        let rotated: string | null = null

        const confirmed = await confirm({
            title: t`Rotate the secret for ${name}?`,
            description: t`Deliveries are signed with both the current and the new secret for 24 hours, then only with the new one.`,
            confirmText: t`Rotate secret`,
            action: async () => {
                rotated =
                    (await rotateWebhookSecret(webhook.uuid)).secret ?? null
            },
            actionError: t`Couldn't rotate the secret`,
        })

        if (!confirmed) return

        setSecret(rotated)
        await refresh(webhook)
    }

    const confirmDelete = async (webhook: Webhook) => {
        const name = isolate(webhookName(webhook))
        const confirmed = await confirm({
            title: t`Delete ${name}?`,
            description: t`Deleting this webhook stops all deliveries to it and deletes its delivery history. This can’t be undone.`,
            confirmText: t`Delete`,
            confirmButton: { variant: 'destructive' },
            action: () => deleteWebhook(webhook.uuid),
            actionError: t`Couldn't delete the webhook`,
        })

        if (!confirmed) return

        toast.add({ title: t`Webhook deleted`, type: 'success' })
        onDeleted?.()
        queryClient.removeQueries({
            queryKey: webhookQueries.detail(webhook.uuid).queryKey,
        })
        await mutateLists()
    }

    return {
        sendTest,
        confirmRotate,
        confirmDelete,
        secret,
        clearSecret: () => setSecret(null),
    }
}

export default useWebhookActions
