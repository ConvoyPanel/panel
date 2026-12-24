import { useAddresses } from '@/features/servers/detail/api.ts'
import {
    VersionFilter,
    countVersions,
    summarizeAddresses,
} from '@/features/servers/networking/address-labels.ts'
import AddressList from '@/features/servers/networking/components/AddressList.tsx'
import ExtraAddressesDialog from '@/features/servers/networking/components/ExtraAddressesDialog.tsx'
import { extraAddresses } from '@/features/servers/networking/extra-addresses.ts'
import { AddressVersion } from '@/types/address.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useState } from 'react'

import {
    Card,
    CardAction,
    CardContent,
    CardDescription,
    CardFooter,
    CardHeader,
    CardRow,
    CardTitle,
} from '@/components/ui/Card'
import { CollectionErrorState } from '@/components/ui/EmptyStates'
import Skeleton from '@/components/ui/Skeleton.tsx'
import {
    SegmentedControl,
    SegmentedControlItem,
} from '@/components/ui/ToggleGroup'

interface Props {
    uuid: string
}

const AddressesCard = ({ uuid }: Props) => {
    const { t } = useLingui()
    const {
        data: addresses,
        isLoading,
        isError,
        error,
        refetch,
    } = useAddresses(uuid)
    const [filter, setFilter] = useState<VersionFilter>('all')

    const counts = addresses ? countVersions(addresses) : null
    const extra = extraAddresses(addresses ?? [])
    const isMixed = Boolean(counts && counts.ipv4 > 0 && counts.ipv6 > 0)

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>IP addresses</Trans>
                </CardTitle>
                {/* The count line the list used to draw above itself. A card
                    header states what the card holds; it does not repeat the
                    title in a sentence. */}
                <CardDescription>
                    {addresses?.length
                        ? summarizeAddresses(addresses)
                        : t`Addresses allocated to this server.`}
                </CardDescription>
                {isMixed && (
                    <CardAction>
                        <SegmentedControl<VersionFilter>
                            size={'sm'}
                            value={filter}
                            onValueChange={setFilter}
                            aria-label={t`Filter addresses by IP version`}
                        >
                            <SegmentedControlItem value={'all'}>
                                <Trans>All</Trans>
                            </SegmentedControlItem>
                            <SegmentedControlItem value={AddressVersion.IPv4}>
                                IPv4
                            </SegmentedControlItem>
                            <SegmentedControlItem value={AddressVersion.IPv6}>
                                IPv6
                            </SegmentedControlItem>
                        </SegmentedControl>
                    </CardAction>
                )}
            </CardHeader>
            {/* The list is the tray's own content (`CardTable`), so it sits
                straight in the Card; only the error and loading states need a
                card of their own. */}
            {isError && !addresses ? (
                <CardContent>
                    <CollectionErrorState error={error} onRetry={refetch} />
                </CardContent>
            ) : isLoading || !addresses ? (
                /* The same rows, so the card holds still on load. */
                <CardContent variant={'rows'}>
                    {Array.from({ length: 3 }).map((_, index) => (
                        <CardRow key={index} className={'min-h-12'}>
                            <Skeleton className={'h-4 w-40'} />
                        </CardRow>
                    ))}
                </CardContent>
            ) : (
                <AddressList addresses={addresses} filter={filter} />
            )}
            {extra.length > 0 && (
                <CardFooter>
                    <span>
                        <Trans>
                            Cloud-init sets up the primary address of each
                            version. Add the others in the server’s operating
                            system.
                        </Trans>
                    </span>
                    <ExtraAddressesDialog addresses={extra} />
                </CardFooter>
            )}
        </Card>
    )
}

export default AddressesCard
