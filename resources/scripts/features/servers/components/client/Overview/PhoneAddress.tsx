import { shortenAddress } from '@/features/servers/shorten-address.ts'
import useClipboard from '@/hooks/use-clipboard.ts'
import { useLingui } from '@lingui/react/macro'
import { IconCheck, IconCopy } from '@tabler/icons-react'

/**
 * Where to reach the server, under its name on a phone. Tapping anywhere on it
 * copies the full address.
 */
const PhoneAddress = ({
    address,
    short = false,
}: {
    address: string
    /** Leave out the middle of a long IPv6 address, where it shares the line. */
    short?: boolean
}) => {
    const { t } = useLingui()
    const { copy, copied } = useClipboard({ timeout: 1400 })
    const Icon = copied ? IconCheck : IconCopy

    return (
        <button
            type={'button'}
            aria-label={t`Copy ${address}`}
            onClick={() => copy(address)}
            className={
                'text-foreground focus-visible:shadow-focus relative inline-flex min-w-0 items-center gap-1.5 rounded-sm font-medium outline-none after:absolute after:-inset-x-2 after:-inset-y-2.5'
            }
        >
            <span className={'truncate'}>
                {short ? shortenAddress(address) : address}
            </span>
            <Icon
                aria-hidden
                className={
                    copied
                        ? 'text-success-text size-3.5 shrink-0'
                        : 'text-muted-foreground size-3.5 shrink-0'
                }
            />
            <span className={'sr-only'} aria-live={'polite'}>
                {copied ? t`Copied` : ''}
            </span>
        </button>
    )
}

export default PhoneAddress
