import Can from '@/features/auth/components/Can.tsx'
import TestConnectionButton from '@/features/nodes/components/TestConnectionButton.tsx'
import { Trans, useLingui } from '@lingui/react/macro'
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
                <Trans>What’s this?</Trans>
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
    /** Set on the Connectivity card, and used instead of the address. */
    agentUrlOverride: string | null
}) => {
    const { t } = useLingui()

    return (
        <Card className={'@container'}>
            <CardHeader>
                <CardTitle>
                    <Trans>Connection</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent>
                <FieldGroup>
                    <div className={'grid grid-cols-1 gap-3 @2xl:grid-cols-2'}>
                        <InputForm
                            name={'fqdn'}
                            technical
                            label={t`Address`}
                            placeholder={'pve.example.com'}
                            description={
                                agentUrlOverride
                                    ? t`The panel reaches Anchor at ${agentUrlOverride}, set on the node’s Connectivity card.`
                                    : t`Anchor answers here on port 2115.`
                            }
                        />
                        <InputForm
                            name={'name'}
                            technical
                            label={t`Node name`}
                            labelAction={
                                <HintPopover>
                                    <p className={'text-sm'}>
                                        <Trans>
                                            The node’s name in Proxmox, listed
                                            under Datacenter. Usually its
                                            hostname.
                                        </Trans>
                                    </p>
                                    <img
                                        className={'mt-3 rounded-md'}
                                        alt={t`Proxmox VE interface with the node ‘us-southeast-2’ selected under Datacenter (cluster01).`}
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
                    label={t`Verify TLS certificate`}
                    description={t`Turn off only on a trusted private network.`}
                />
            </CardContent>

            <Can permission='nodes.manage'>
                <TestConnectionButton nodeId={nodeId} />
            </Can>
        </Card>
    )
}

export default ConnectionSection
