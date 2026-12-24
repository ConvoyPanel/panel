import { useUser } from '@/features/auth/api.ts'
import { addressBlockGroupQueries, attachNode } from '@/features/ipam/api.ts'
import {
    unreserveAddress,
    updateAddress,
} from '@/features/ipam/blocks/addresses/api.ts'
import {
    createNetworkInterface,
    networkInterfaceQueries,
    updateNetworkInterface,
} from '@/features/nodes/network-interfaces/api.ts'
import { serverQueries } from '@/features/servers/admin/api.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconSelector } from '@tabler/icons-react'
import { ReactNode, useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'
import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Button } from '@/components/ui/Button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/DropdownMenu'
import { toast } from '@/components/ui/Toast'

import {
    type ImportAddress,
    type ImportPreview,
    claimsAddress,
    describeOpenAddress,
} from '../api'
import {
    type Decisions,
    hasNoBridge,
    isAddressSettled,
    isBridgeSettled,
    isVlanSettled,
    pickedBlock,
} from '../form'
import AddBlockDialog from './AddBlockDialog'
import CheckRow from './CheckRow'

const without = (list: string[], item: string) =>
    list.filter(entry => entry !== item)

interface Props {
    preview: ImportPreview
    decisions: Decisions
    onChange: (decisions: Decisions) => void
    /** Read the guest again, after a fix changed what Convoy knows. */
    refresh: () => Promise<unknown>
    /** What the import request refused on this step, if anything. */
    error: string | null
}

/**
 * Step 3: every row gets its check before the import can go on. An address
 * either ends up in a block (as it is, or after a fix here) or is removed
 * from the guest; NICs past net0 are removed.
 */
const NetworkStep = ({
    preview,
    decisions,
    onChange,
    refresh,
    error,
}: Props) => {
    const { t } = useLingui()
    const { data: user } = useUser()
    const confirm = useConfirmationStore(state => state.confirm)
    const [busy, setBusy] = useState<string | null>(null)
    const [addingBlockFor, setAddingBlockFor] = useState<ImportAddress | null>(
        null
    )

    const can = (permission: App.Enums.Admin.AdminPermission) =>
        user?.adminPermissions?.includes(permission) ?? false
    const canManageNodes = can('nodes.manage')
    const canManageIpam = can('address-block-groups.manage')

    const nodeName = isolate(preview.nodeName)
    const bridge = preview.bridge ?? 'net0'

    /** Run a fix, then read the guest again so its row can settle. */
    const run = async (
        key: string,
        action: () => Promise<unknown>,
        failure: string
    ) => {
        setBusy(key)
        try {
            await action()
            await refresh()
        } catch (e) {
            toast.add({ title: getApiErrorMessage(e, failure), type: 'error' })
        } finally {
            setBusy(null)
        }
    }

    const addBridge = () =>
        run(
            'bridge',
            async () => {
                // Proxmox sets the VLAN mode of a bridge it lists, so it isn't
                // sent. A tagged guest on a bridge Proxmox doesn't list gets
                // "Make VLAN-aware" on the VLAN row after this.
                await createNetworkInterface(preview.nodeId, {
                    name: preview.bridge!,
                    description: '',
                    vlanTag: null,
                })
                await queryClient.invalidateQueries({
                    queryKey: networkInterfaceQueries.all(preview.nodeId),
                })
            },
            t`Couldn't add ${bridge}`
        )

    const makeVlanAware = () =>
        run(
            'vlan',
            async () => {
                const interfaces = await queryClient.fetchQuery(
                    networkInterfaceQueries.list(preview.nodeId)
                )
                const current = interfaces.find(
                    item => item.id === preview.networkInterfaceId
                )
                if (!current) throw new Error()

                await updateNetworkInterface(preview.nodeId, current.id, {
                    name: current.name,
                    description: current.description ?? '',
                    isVlanAware: true,
                    vlanTag: current.vlanTag,
                })
                await queryClient.invalidateQueries({
                    queryKey: networkInterfaceQueries.all(preview.nodeId),
                })
            },
            t`Couldn't make ${bridge} VLAN-aware`
        )

    /** Proxmox sets this bridge's VLAN mode; reading the guest again reads it too. */
    const checkVlanAgain = () =>
        run('vlan', async () => {}, t`Couldn't read ${bridge} again`)

    /** A network card added in Proxmox shows up when the guest is read again. */
    const checkAgain = () =>
        run('bridge', async () => {}, t`Couldn't read the guest again`)

    const changedIpam = () =>
        Promise.all([
            queryClient.invalidateQueries({
                queryKey: addressBlockGroupQueries.all(),
            }),
            queryClient.invalidateQueries({ queryKey: serverQueries.all() }),
        ])

    const release = async (address: ImportAddress) => {
        const { ip } = address
        const holder = address.holder && isolate(address.holder.name)
        const ok = await confirm({
            title: holder
                ? t`Release ${ip} from ${holder}?`
                : t`Release ${ip} from the other server?`,
            description: holder
                ? t`${holder} stops holding it in Convoy. If ${holder}'s guest still uses it, the two will clash.`
                : t`The other server stops holding it in Convoy. If its guest still uses it, the two will clash.`,
            confirmText: t`Release`,
            confirmButton: { variant: 'destructive' },
        })
        if (!ok) return

        await run(
            address.ip,
            async () => {
                await updateAddress(
                    address.pool!.id,
                    address.block!.id,
                    address.addressId!,
                    null
                )
                await changedIpam()
            },
            t`Couldn't release ${ip}`
        )
    }

    const unreserve = (address: ImportAddress) => {
        const { ip } = address

        return run(
            address.ip,
            async () => {
                await unreserveAddress(
                    address.pool!.id,
                    address.block!.id,
                    address.addressId!
                )
                await changedIpam()
            },
            t`Couldn't unreserve ${ip}`
        )
    }

    const attach = (address: ImportAddress) => {
        const pool = isolate(address.pool!.name)

        return run(
            address.ip,
            async () => {
                await attachNode(address.pool!.id, preview.networkInterfaceId!)
                await changedIpam()
            },
            t`Couldn't attach ${pool}`
        )
    }

    const setRemoved = (ip: string, removed: boolean) =>
        onChange({
            ...decisions,
            removed: removed
                ? [...without(decisions.removed, ip), ip]
                : without(decisions.removed, ip),
        })

    const action = (
        label: ReactNode,
        onClick: () => void,
        key: string,
        disabled = false
    ) => (
        <Button
            type={'button'}
            size={'sm'}
            variant={'outline'}
            disabled={disabled || busy !== null}
            loading={busy === key}
            onClick={onClick}
        >
            {label}
        </Button>
    )

    /** The fix an address can have here, if the admin may make it. */
    const fixFor = (address: ImportAddress): ReactNode => {
        switch (address.verdict) {
            case 'ambiguous': {
                const picked = pickedBlock(address, decisions)

                return (
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button
                                type={'button'}
                                size={'sm'}
                                variant={'outline'}
                                disabled={busy !== null}
                            >
                                {picked ? t`Change block` : t`Pick a block`}
                                <IconSelector
                                    className={'text-muted-foreground size-3.5'}
                                />
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align={'end'}>
                            {address.candidates.map(candidate => (
                                <DropdownMenuItem
                                    key={candidate.id}
                                    onClick={() =>
                                        onChange({
                                            ...decisions,
                                            removed: without(
                                                decisions.removed,
                                                address.ip
                                            ),
                                            blocks: {
                                                ...decisions.blocks,
                                                [address.ip]: candidate.id,
                                            },
                                        })
                                    }
                                >
                                    {candidate.name}
                                </DropdownMenuItem>
                            ))}
                        </DropdownMenuContent>
                    </DropdownMenu>
                )
            }
            case 'outside':
                return (
                    canManageIpam &&
                    preview.networkInterfaceId !== null &&
                    action(
                        t`Add a block`,
                        () => setAddingBlockFor(address),
                        address.ip
                    )
                )
            case 'unreachable': {
                if (!address.pool) return null

                const pool = isolate(address.pool.name)

                return (
                    canManageIpam &&
                    preview.networkInterfaceId !== null &&
                    action(t`Attach ${pool}`, () => attach(address), address.ip)
                )
            }
            case 'conflict': {
                const holder = address.holder && isolate(address.holder.name)

                return (
                    canManageIpam &&
                    address.addressId !== null &&
                    action(
                        holder
                            ? t`Release from ${holder}`
                            : t`Release from its server`,
                        () => release(address),
                        address.ip
                    )
                )
            }
            case 'admin_reserved':
                return (
                    canManageIpam &&
                    address.addressId !== null &&
                    action(t`Unreserve`, () => unreserve(address), address.ip)
                )
            default:
                return null
        }
    }

    const addressRow = (address: ImportAddress) => {
        const removed = decisions.removed.includes(address.ip)
        const label = `${address.ip}/${address.prefixLength}`

        if (claimsAddress(address.verdict)) {
            return (
                <CheckRow key={address.ip} settled>
                    {label}
                </CheckRow>
            )
        }

        if (removed) {
            return (
                <CheckRow
                    key={address.ip}
                    settled
                    detail={t`Removed from the guest`}
                    actions={
                        <Button
                            type={'button'}
                            size={'sm'}
                            variant={'ghost'}
                            onClick={() => setRemoved(address.ip, false)}
                        >
                            <Trans>Undo</Trans>
                        </Button>
                    }
                >
                    {label}
                </CheckRow>
            )
        }

        const picked = pickedBlock(address, decisions)
        const block = picked && isolate(picked.name)

        return (
            <CheckRow
                key={address.ip}
                settled={isAddressSettled(address, decisions)}
                detail={
                    block
                        ? t`In ${block}`
                        : describeOpenAddress(address, preview.bridge)
                }
                actions={
                    <>
                        {fixFor(address)}
                        {action(
                            t`Remove`,
                            () => setRemoved(address.ip, true),
                            `remove:${address.ip}`
                        )}
                    </>
                }
            >
                {label}
            </CheckRow>
        )
    }

    return (
        <>
            {error && (
                <Alert variant={'destructive'}>
                    <AlertTitle>
                        <Trans>The import was refused</Trans>
                    </AlertTitle>
                    <AlertDescription>{error}</AlertDescription>
                </Alert>
            )}

            <Card>
                <CardHeader>
                    <CardTitle>net0</CardTitle>
                </CardHeader>
                <CardContent variant={'rows'}>
                    <CheckRow
                        settled={isBridgeSettled(preview)}
                        label={t`Bridge`}
                        detail={
                            hasNoBridge(preview)
                                ? t`The guest has no network card. Add one in Proxmox, or import it without a network.`
                                : isBridgeSettled(preview)
                                  ? undefined
                                  : t`Not added to ${nodeName}`
                        }
                        actions={
                            hasNoBridge(preview)
                                ? action(t`Check again`, checkAgain, 'bridge')
                                : !isBridgeSettled(preview) &&
                                  canManageNodes &&
                                  action(t`Add ${bridge}`, addBridge, 'bridge')
                        }
                    >
                        {preview.bridge ?? t`None`}
                    </CheckRow>
                    {preview.vlanTag !== null && (
                        <CheckRow
                            settled={isVlanSettled(preview)}
                            label={t`VLAN tag`}
                            detail={
                                isVlanSettled(preview)
                                    ? undefined
                                    : !isBridgeSettled(preview)
                                      ? t`Settled once ${bridge} is added`
                                      : preview.isVlanAwareSetInProxmox
                                        ? t`Turn on VLAN aware for ${bridge} in Proxmox`
                                        : t`${bridge} isn't VLAN-aware`
                            }
                            actions={
                                !isVlanSettled(preview) &&
                                isBridgeSettled(preview) &&
                                (preview.isVlanAwareSetInProxmox
                                    ? action(
                                          t`Check again`,
                                          checkVlanAgain,
                                          'vlan'
                                      )
                                    : canManageNodes &&
                                      action(
                                          t`Make VLAN-aware`,
                                          makeVlanAware,
                                          'vlan'
                                      ))
                            }
                        >
                            {preview.vlanTag}
                        </CheckRow>
                    )}
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>
                        <Trans>Addresses</Trans>
                    </CardTitle>
                </CardHeader>
                <CardContent variant={'rows'}>
                    {preview.addresses.map(addressRow)}
                </CardContent>
            </Card>

            {preview.extraInterfaces.length > 0 && (
                <Card>
                    <CardHeader>
                        <CardTitle>
                            <Trans>Other interfaces</Trans>
                        </CardTitle>
                    </CardHeader>
                    <CardContent variant={'rows'}>
                        {preview.extraInterfaces.map(name => {
                            const removed = decisions.interfaces.includes(name)

                            return (
                                <CheckRow
                                    key={name}
                                    settled={removed}
                                    detail={
                                        removed
                                            ? t`Removed from the guest`
                                            : t`Convoy manages one interface per server`
                                    }
                                    actions={
                                        <Button
                                            type={'button'}
                                            size={'sm'}
                                            variant={
                                                removed ? 'ghost' : 'outline'
                                            }
                                            onClick={() =>
                                                onChange({
                                                    ...decisions,
                                                    interfaces: removed
                                                        ? without(
                                                              decisions.interfaces,
                                                              name
                                                          )
                                                        : [
                                                              ...decisions.interfaces,
                                                              name,
                                                          ],
                                                })
                                            }
                                        >
                                            {removed ? t`Undo` : t`Remove`}
                                        </Button>
                                    }
                                >
                                    {name}
                                </CheckRow>
                            )
                        })}
                    </CardContent>
                </Card>
            )}

            <AddBlockDialog
                address={addingBlockFor}
                preview={preview}
                onClose={() => setAddingBlockFor(null)}
                onAdded={refresh}
            />
        </>
    )
}

export default NetworkStep
