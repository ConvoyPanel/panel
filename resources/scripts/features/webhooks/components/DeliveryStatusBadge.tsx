import {
    type WebhookDeliveryStatus,
    deliveryStatusLabels,
} from '@/features/webhooks/types.ts'

import { Badge } from '@/components/ui/Badge.tsx'

/**
 * A delivery's outcome, the way the Servers board shows a server's status: a
 * delivery that arrived reads quietly, one still going out is an info pill
 * and one that failed a danger pill, so a failure stands out in a column of
 * successes.
 */
const DeliveryStatusBadge = ({ status }: { status: WebhookDeliveryStatus }) =>
    status === 'succeeded' ? (
        <span className={'text-faint whitespace-nowrap'}>
            {deliveryStatusLabels[status]}
        </span>
    ) : (
        <Badge
            variant={status === 'failed' ? 'danger' : 'info'}
            className={'whitespace-nowrap'}
        >
            {deliveryStatusLabels[status]}
        </Badge>
    )

export default DeliveryStatusBadge
