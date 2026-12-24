import { blockContains } from '@/features/ipam/addressLabel.ts'
import {
    ONE_ADDRESS,
    eachServerOptions,
    networkSummary,
    parseNetwork,
} from '@/features/ipam/network.ts'
import { isIpAddress } from '@/utils/validation.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useEffect } from 'react'
import { useFormContext, useWatch } from 'react-hook-form'

import { InputForm, SelectForm } from '@/components/ui/Forms'
import { NoticeLine } from '@/components/ui/Notice'

/** A gateway outside of the network, which is allowed but rarely meant. */
const GatewayNote = ({
    network,
    gateway,
}: {
    network: string
    gateway: string
}) => {
    const parsed = parseNetwork(network)
    const address = gateway.trim()

    // The other IP version is an error of the field itself.
    if (
        !parsed ||
        !isIpAddress(address) ||
        address.includes(':') !== (parsed.maxPrefix === 128) ||
        blockContains(parsed, address)
    ) {
        return null
    }

    return (
        <NoticeLine>
            <Trans>
                {gateway} isn’t in {network}. Servers can only reach it if the
                network routes it to them.
            </Trans>
        </NoticeLine>
    )
}

/** The network addresses come from, its gateway, and how many each server gets. */
const NetworkFields = ({
    current,
    disabled = false,
}: {
    /** What the block hands out already, which stays on offer. */
    current?: string
    disabled?: boolean
}) => {
    const { t } = useLingui()
    const { setValue } = useFormContext()
    const [network, gateway, eachServerGets] = useWatch({
        name: ['network', 'gateway', 'eachServerGets'],
    }) as [string, string, string]
    const options = eachServerOptions(network, current)
    const isOffered = options.some(option => option.value === eachServerGets)

    // A range that no longer fits in the network, or is of the other version.
    useEffect(() => {
        if (!isOffered) setValue('eachServerGets', ONE_ADDRESS)
    }, [isOffered, setValue])

    return (
        <>
            <div className={'grid items-start gap-4 sm:grid-cols-2'}>
                <InputForm
                    name={'network'}
                    technical
                    label={t`Network`}
                    placeholder={'203.0.113.0/24'}
                    autoComplete={'off'}
                    disabled={disabled}
                    description={
                        networkSummary({ network, gateway, eachServerGets }) ??
                        undefined
                    }
                />
                <InputForm
                    name={'gateway'}
                    technical
                    label={t`Gateway`}
                    placeholder={'203.0.113.1'}
                    autoComplete={'off'}
                    disabled={disabled}
                />
            </div>
            <GatewayNote network={network} gateway={gateway} />
            <SelectForm
                name={'eachServerGets'}
                label={t`Each server gets`}
                items={options}
                disabled={disabled}
            />
        </>
    )
}

export default NetworkFields
