import TestConnectionButton from '@/features/nodes/components/TestConnectionButton.tsx'
import { ReactNode } from 'react'

import { Button } from '@/components/ui/Button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { FieldGroup } from '@/components/ui/Field'
import { InputForm, SwitchRow } from '@/components/ui/Forms'
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/Popover'

import ProxmoxNodeName from '@/assets/images/proxmox-node-name.png'

const HintPopover = ({ children }: { children: ReactNode }) => (
    <Popover>
        <PopoverTrigger asChild>
            <Button
                variant={'link'}
                type={'button'}
                className={'text-hint h-auto px-0 py-0'}
            >
                What’s this?
            </Button>
        </PopoverTrigger>
        <PopoverContent>{children}</PopoverContent>
    </Popover>
)

/**
 * Where the panel reaches the node's agent, which carries every Proxmox API
 * call to the node, and the node's name in Proxmox. The fields in one card,
 * the TLS switch below them, and the connection test in the footer, where it
 * reports its result beside the button.
 */
const ConnectionSection = ({
    nodeId,
    agentUrlOverride,
}: {
    nodeId: number
    /** Set on the Connectivity card, and used instead of the FQDN. */
    agentUrlOverride: string | null
}) => (
    <Card className={'@container'}>
        <CardHeader>
            <CardTitle>Connection</CardTitle>
        </CardHeader>
        <CardContent>
            <FieldGroup>
                <div className={'grid grid-cols-1 gap-3 @2xl:grid-cols-2'}>
                    <InputForm
                        name={'fqdn'}
                        label={'FQDN'}
                        placeholder={'pve.example.com'}
                        description={
                            agentUrlOverride
                                ? `The panel reaches Anchor at ${agentUrlOverride}, set on the node’s Connectivity card.`
                                : 'Anchor answers here on port 2115.'
                        }
                    />
                    <InputForm
                        name={'name'}
                        label={'Node name'}
                        labelAction={
                            <HintPopover>
                                <p className={'text-sm'}>
                                    The node’s name in Proxmox, listed under
                                    Datacenter. Usually its hostname.
                                </p>
                                <img
                                    className={'mt-3 rounded-md'}
                                    alt={
                                        'Proxmox VE interface with the node ‘us-southeast-2’ selected under Datacenter (cluster01).'
                                    }
                                    src={ProxmoxNodeName}
                                />
                            </HintPopover>
                        }
                    />
                </div>
            </FieldGroup>
        </CardContent>

        <CardContent variant={'flush'}>
            <SwitchRow
                name={'shouldVerifyTls'}
                label={'Verify TLS certificate'}
                description={'Turn off only on a trusted private network.'}
            />
        </CardContent>

        <TestConnectionButton nodeId={nodeId} />
    </Card>
)

export default ConnectionSection
