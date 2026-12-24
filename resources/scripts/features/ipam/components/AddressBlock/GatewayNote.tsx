import { blockContains } from '@/features/ipam/addressLabel.ts'
import { Trans } from '@lingui/react/macro'
import { useWatch } from 'react-hook-form'
import { z } from 'zod'

import { FieldDescription } from '@/components/ui/Field'

const ip = z.union([z.ipv4(), z.ipv6()])

/** Under a block's range: that its gateway is outside of it, which is allowed but rarely meant. */
const GatewayNote = () => {
    const [baseIp, gateway, prefix] = useWatch({
        name: ['baseIp', 'gateway', 'prefixLengthFrom'],
    }) as [string, string, number | string]
    const prefixLengthFrom = Number(prefix)

    if (
        !ip.safeParse(baseIp).success ||
        !ip.safeParse(gateway).success ||
        prefix === '' ||
        !(prefixLengthFrom >= 0) ||
        prefixLengthFrom > (baseIp.includes(':') ? 128 : 32) ||
        blockContains({ baseIp, prefixLengthFrom }, gateway)
    ) {
        return null
    }

    return (
        <FieldDescription className={'text-warning-text -mt-2'}>
            <Trans>
                {gateway} isn’t in {baseIp}/{prefixLengthFrom}. Servers can only
                reach it if the network routes it to them.
            </Trans>
        </FieldDescription>
    )
}

export default GatewayNote
