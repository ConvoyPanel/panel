import { Trans } from '@lingui/react/macro'
import { ReactNode } from 'react'

import {
    Card,
    CardContent,
    CardDetail,
    CardHeader,
    CardRow,
    CardTitle,
} from '@/components/ui/Card'
import Skeleton from '@/components/ui/Skeleton.tsx'

export interface Specification {
    id: string
    label: string
    value: ReactNode
}

interface Props {
    /** Undefined while the server loads. */
    rows: Specification[] | undefined
}

/**
 * A server's facts as 44px key/value rows (Main board, Specifications). Only
 * what the panel knows is listed; a fact it does not have is left out rather
 * than shown as a dash.
 */
const SpecificationsCard = ({ rows }: Props) => (
    <Card>
        <CardHeader>
            <CardTitle>
                <Trans>Specifications</Trans>
            </CardTitle>
        </CardHeader>
        <CardContent variant={'rows'} as={'dl'}>
            {rows === undefined
                ? [0, 1, 2, 3, 4, 5, 6].map(index => (
                      <CardRow key={index}>
                          <Skeleton className={'h-4 w-20'} />
                          <Skeleton className={'h-4 w-16'} />
                      </CardRow>
                  ))
                : rows.map(row => (
                      <CardDetail key={row.id} label={row.label}>
                          {row.value}
                      </CardDetail>
                  ))}
        </CardContent>
    </Card>
)

export default SpecificationsCard
