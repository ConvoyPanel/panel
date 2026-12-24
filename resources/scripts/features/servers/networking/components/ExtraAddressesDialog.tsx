import CommandBlock from '@/features/anchors/components/CommandBlock.tsx'
import { extraAddressCommands } from '@/features/servers/networking/extra-addresses.ts'
import type { Address } from '@/types/address.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useState } from 'react'

import { Button } from '@/components/ui/Button'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogContent,
    ResponsiveDialogDescription,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
    ResponsiveDialogTrigger,
} from '@/components/ui/ResponsiveDialog'
import {
    SegmentedControl,
    SegmentedControlItem,
} from '@/components/ui/ToggleGroup'

interface Props {
    /** The ones cloud-init doesn't set up. */
    addresses: Address[]
}

/** A button that shows how to set up the addresses cloud-init leaves out. */
const ExtraAddressesDialog = ({ addresses }: Props) => {
    const { t } = useLingui()
    const [system, setSystem] = useState<'netplan' | 'ifupdown'>('netplan')

    return (
        <ResponsiveDialog>
            <ResponsiveDialogTrigger
                render={
                    <Button variant='outline' size='sm'>
                        <Trans>Show commands</Trans>
                    </Button>
                }
            />
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Set up the other addresses</Trans>
                    </ResponsiveDialogTitle>
                    <ResponsiveDialogDescription>
                        <Trans>
                            Run this on the server. If its network interface
                            isn’t eth0, change the name first. “ip link” lists
                            the interfaces.
                        </Trans>
                    </ResponsiveDialogDescription>
                </ResponsiveDialogHeader>
                <ResponsiveDialogBody className='flex flex-col gap-3'>
                    <SegmentedControl<'netplan' | 'ifupdown'>
                        value={system}
                        onValueChange={setSystem}
                        aria-label={t`Operating system`}
                        className='w-fit'
                    >
                        <SegmentedControlItem value='netplan'>
                            <Trans>Ubuntu, Debian 12 or later</Trans>
                        </SegmentedControlItem>
                        <SegmentedControlItem value='ifupdown'>
                            <Trans>Debian 11</Trans>
                        </SegmentedControlItem>
                    </SegmentedControl>
                    <CommandBlock
                        command={extraAddressCommands(addresses, system)}
                        label={t`commands`}
                    />
                </ResponsiveDialogBody>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default ExtraAddressesDialog
