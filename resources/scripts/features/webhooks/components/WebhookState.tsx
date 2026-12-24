import type { Webhook } from '@/features/webhooks/types.ts'
import { useLingui } from '@lingui/react/macro'
import { format } from 'date-fns'

import { StatusDot } from '@/components/ui/Status'

/**
 * On or off is the webhook's own state: a dot, like a server's power. One
 * whose receiver stopped accepting deliveries says so instead.
 */
const WebhookState = ({ webhook }: { webhook: Webhook }) => {
    const { t } = useLingui()

    if (webhook.failingSince) {
        const since = format(new Date(webhook.failingSince), 'PPpp')

        return (
            <StatusDot
                tone={'danger'}
                title={t`Every delivery has failed since ${since}`}
            >
                {t`Failing`}
            </StatusDot>
        )
    }

    return (
        <StatusDot tone={webhook.isEnabled ? 'success' : 'neutral'}>
            {webhook.isEnabled ? t`Enabled` : t`Disabled`}
        </StatusDot>
    )
}

export default WebhookState
