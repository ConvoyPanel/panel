import {
    bandwidthPercent,
    bandwidthStep,
} from '@/features/bandwidth/monthly-bandwidth.ts'
import { useLingui } from '@lingui/react/macro'

import { Badge } from '@/components/ui/Badge'

interface Props {
    usage: number
    /** -1 for no limit. */
    limit: number
}

/** In a list of servers: nothing until most of the month's bandwidth is used. */
const BandwidthBadge = ({ usage, limit }: Props) => {
    const { t } = useLingui()
    const step = bandwidthStep(usage, limit)

    if (step === null) return null

    // Rounded down, so it never says 100% before the limit is reached.
    const percent = Math.floor(bandwidthPercent(usage, limit) ?? 0)

    return (
        <Badge variant={step === 'reached' ? 'danger' : 'warning'}>
            {step === 'reached'
                ? t`Bandwidth used up`
                : t`Bandwidth ${percent}%`}
        </Badge>
    )
}

export default BandwidthBadge
