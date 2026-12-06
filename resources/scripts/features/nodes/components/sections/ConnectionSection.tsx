import { useRelays } from '@/features/anchors/api.ts'
import TestConnectionButton from '@/features/nodes/components/TestConnectionButton.tsx'
import { ReactNode } from 'react'

import { Button } from '@/components/ui/Button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { FieldGroup } from '@/components/ui/Field'
import { InputForm, SelectForm, SwitchRow } from '@/components/ui/Forms'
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

interface Props {
    /**
     * `create` requires the token pair and asks for the two privilege
     * confirmations; `edit` treats an empty token as "keep the stored one" and
     * drops the confirmations, which only describe the token being entered.
     */
    mode: 'create' | 'edit'
    /** Present on `edit`, so the test can run against the saved credentials. */
    nodeId?: number
}

/**
 * Where the node's Proxmox API is and the token Convoy signs in with. The
 * fields in one card, the switches in a second, and the connection test in
 * the tray's footer, where it reports its result beside the button.
 */
const ConnectionSection = ({ mode, nodeId }: Props) => {
    const isEdit = mode === 'edit'
    const { data: relays } = useRelays({ perPage: 100 })

    return (
        <Card className={'@container'}>
            <CardHeader>
                <CardTitle>Connection</CardTitle>
            </CardHeader>
            <CardContent>
                <FieldGroup>
                    {/* Port is fixed at 6rem: it holds four digits, and letting
                        it share the row's free space just pads it with air. */}
                    <div
                        className={
                            'grid grid-cols-1 gap-3 @2xl:grid-cols-[1fr_6rem_1fr]'
                        }
                    >
                        <InputForm
                            name={'fqdn'}
                            label={'FQDN'}
                            placeholder={'pve.example.com'}
                        />
                        <InputForm
                            name={'port'}
                            label={'Port'}
                            type={'number'}
                        />
                        <InputForm
                            name={'name'}
                            label={'Node name'}
                            labelAction={
                                <HintPopover>
                                    <p className={'text-sm'}>
                                        The node’s name in Proxmox, listed
                                        under Datacenter. Usually its hostname.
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

                    {/* On edit the placeholders say what a blank field does:
                        the stored token stays. */}
                    <div className={'grid grid-cols-1 gap-3 @lg:grid-cols-2'}>
                        <InputForm
                            name={'tokenId'}
                            label={'Token ID'}
                            autoComplete={'off'}
                            placeholder={isEdit ? 'Unchanged' : 'root@pam!convoy'}
                            labelAction={
                                <HintPopover>
                                    <p className={'text-sm'}>
                                        An API token from Proxmox, under
                                        Datacenter, Permissions, API Tokens.
                                    </p>
                                </HintPopover>
                            }
                        />
                        <InputForm
                            name={'tokenSecret'}
                            label={'Token secret'}
                            type={'password'}
                            autoComplete={'off'}
                            placeholder={isEdit ? 'Unchanged' : undefined}
                        />
                    </div>

                    {/* Only offered once a relay exists: with none, the only
                        choice is the one already made. */}
                    {isEdit && (relays?.items.length ?? 0) > 0 && (
                        <SelectForm
                            name={'relayId'}
                            label={'Relay'}
                            description={
                                'Console sessions to this node go through the relay.'
                            }
                            items={[
                                { value: 'none', label: 'None' },
                                ...(relays?.items ?? []).map(relay => ({
                                    value: String(relay.id),
                                    label: relay.name,
                                })),
                            ]}
                        />
                    )}
                </FieldGroup>
            </CardContent>

            <CardContent variant={'flush'}>
                {/* Only asked on create: they confirm a property of the token
                    being entered, and on edit there may not be a new token to
                    confirm anything about. */}
                {!isEdit && (
                    <>
                        <SwitchRow
                            name={'rootPrivileges'}
                            label={'Token has root privileges'}
                        />
                        <SwitchRow
                            name={'privilegeSeparationDisabled'}
                            label={'Privilege separation disabled'}
                        />
                    </>
                )}
                <SwitchRow
                    name={'shouldVerifyTls'}
                    label={'Verify TLS certificate'}
                    description={'Turn off only on a trusted private network.'}
                />
            </CardContent>

            <TestConnectionButton nodeId={nodeId} />
        </Card>
    )
}

export default ConnectionSection
