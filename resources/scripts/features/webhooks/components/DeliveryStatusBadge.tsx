import {
    type WebhookDeliveryStatus,
    deliveryStatusLabels,
} from '@/features/webhooks/types.ts'
import { useLingui } from '@lingui/react/macro'

import { Badge } from '@/components/ui/Badge.tsx'

/**
 * A delivery's outcome, the way the Servers board shows a server's status: a
 * delivery that arrived reads quietly, one still going out is an info pill
 * and one that failed a danger pill, so a failure stands out in a column of
 * successes.
 */
const DeliveryStatusBadge = ({ status }: { status: WebhookDeliveryStatus }) => {
    const { i18n } = useLingui()

    return status === 'succeeded' ? (
        <span className={'text-faint whitespace-nowrap'}>
            {i18n._(deliveryStatusLabels[status])}
        </span>
    ) : (
        <Badge
            variant={status === 'failed' ? 'danger' : 'info'}
            className={'whitespace-nowrap'}
        >
            {i18n._(deliveryStatusLabels[status])}
        </Badge>
    )
}

export default DeliveryStatusBadge
