import { monthlyBandwidth } from '@/features/bandwidth/monthly-bandwidth.ts'
import type { Server } from '@/types/server'
import { Trans, useLingui } from '@lingui/react/macro'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { UsageMeter } from '@/components/ui/Progress'

/** What a server sent and received this month, against its limit. */
const BandwidthCard = ({ server }: { server: Server }) => {
    const { t } = useLingui()
    const bandwidth = monthlyBandwidth(server)

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Bandwidth</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent>
                <UsageMeter
                    value={bandwidth.used}
                    of={bandwidth.of}
                    aside={bandwidth.rest}
                    percent={bandwidth.percent}
                    label={t`Bandwidth used this month`}
                    notes={[bandwidth.resets, bandwidth.penalty].filter(
                        note => note !== null
                    )}
                />
            </CardContent>
        </Card>
    )
}

export default BandwidthCard
