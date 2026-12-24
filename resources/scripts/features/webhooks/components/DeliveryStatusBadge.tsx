import {
    type WebhookDelivery,
    deliveryStatusLabels,
    isRetrying,
} from '@/features/webhooks/types.ts'
import { useLingui } from '@lingui/react/macro'
import { format } from 'date-fns'

import { Badge } from '@/components/ui/Badge.tsx'

/**
 * A delivery's outcome, the way the Servers board shows a server's status: a
 * delivery that arrived reads quietly, one still going out is an info pill
 * and one that failed a danger pill, so a failure stands out in a column of
 * successes. One waiting for its next try is a warning.
 */
const DeliveryStatusBadge = ({ delivery }: { delivery: WebhookDelivery }) => {
    const { i18n, t } = useLingui()
    const { status, nextAttemptAt } = delivery

    if (status === 'succeeded') {
        return (
            <span className={'text-faint whitespace-nowrap'}>
                {i18n._(deliveryStatusLabels[status])}
            </span>
        )
    }

    if (isRetrying(delivery) && nextAttemptAt) {
        const time = format(new Date(nextAttemptAt), 'PPpp')

        return (
            <Badge
                variant={'warning'}
                className={'whitespace-nowrap'}
                title={t`Next try ${time}`}
            >
                {t`Retrying`}
            </Badge>
        )
    }

    return (
        <Badge
            variant={status === 'failed' ? 'danger' : 'info'}
            className={'whitespace-nowrap'}
        >
            {i18n._(deliveryStatusLabels[status])}
        </Badge>
    )
}

export default DeliveryStatusBadge
