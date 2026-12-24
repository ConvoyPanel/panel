import AddressText from '@/features/servers/components/AddressText.tsx'
import { formatGib } from '@/features/servers/components/admin/Create/form.ts'
import { useUser } from '@/features/users/api.ts'
import { isolate } from '@/utils/bidi.ts'
import { listSeparator } from '@/utils/list.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { ReactNode } from 'react'
import { useWatch } from 'react-hook-form'

import { Button } from '@/components/ui/Button'
import {
    Card,
    CardAction,
    CardContent,
    CardDetail,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { NoticeLine } from '@/components/ui/Notice'

import type { ImportAddress, ImportPreview } from '../api'
import {
    DETAILS,
    type Decisions,
    GUEST,
    type ImportFormInput,
    NETWORK,
    landsIn,
} from '../form'
import { GuestResources } from './DetailsStep'
import { guestName } from './GuestStep'

const ReviewCard = ({
    title,
    step,
    onEdit,
    children,
}: {
    title: string
    step: number
    onEdit: (step: number) => void
    children: ReactNode
}) => (
    <Card>
        <CardHeader>
            <CardTitle>{title}</CardTitle>
            <CardAction>
                <Button
                    type={'button'}
                    variant={'outline'}
                    size={'sm'}
                    onClick={() => onEdit(step)}
                >
                    <Trans>Edit</Trans>
                </Button>
            </CardAction>
        </CardHeader>
        <CardContent variant={'rows'} as={'dl'}>
            {children}
        </CardContent>
    </Card>
)

const limit = (value: unknown, off: string, format: (n: number) => string) =>
    Number(value) === -1 ? off : format(Number(value))

const Lines = ({ items }: { items: ReactNode[] }) => (
    <span className={'flex flex-col items-end gap-1'}>
        {items.map((item, index) => (
            <span key={index} className={'wrap-anywhere'}>
                {item}
            </span>
        ))}
    </span>
)

const addressText = (address: string) => <AddressText address={address} />

/**
 * The addresses by where they end up: the block is the label, so no row
 * needs a verb. Removed ones come last.
 */
const groupAddresses = (addresses: ImportAddress[], decisions: Decisions) => {
    const groups = new Map<string, string[]>()
    const removed: string[] = []

    for (const address of addresses) {
        const block = landsIn(address, decisions)
        const label = `${address.ip}/${address.prefixLength}`

        if (block === null) {
            removed.push(label)
            continue
        }

        groups.set(block.name, [...(groups.get(block.name) ?? []), label])
    }

    return { groups: [...groups.entries()], removed }
}

/** The two often have the same name, so it says where the other one is. */
const PreviousServer = ({
    server,
}: {
    server: NonNullable<ImportPreview['previousServer']>
}) => {
    const name = isolate(server.name)
    const node = isolate(server.nodeName)
    const { vmid } = server

    return (
        <NoticeLine>
            <Trans>
                This VM has the UUID of {name}, which Convoy has on {node}, VMID{' '}
                {vmid}. Check that it's the current VM and not an old copy. The
                old server's addresses above move to the new one. After the
                import, delete the old server with "Keep the VM on Proxmox"
                ticked. Its backups stay on their storage, but Convoy no longer
                lists them.
            </Trans>
        </NoticeLine>
    )
}

/** Step 4: everything the import will record, a card per step. */
const ReviewStep = ({
    preview,
    decisions,
    onEdit,
}: {
    preview: ImportPreview
    decisions: Decisions
    onEdit: (step: number) => void
}) => {
    const { t } = useLingui()
    const values = useWatch() as ImportFormInput
    const { data: owner } = useUser(
        values.userId ? Number(values.userId) : null
    )
    const { groups, removed } = groupAddresses(preview.addresses, decisions)
    const removedInterfaces = preview.extraInterfaces.filter(name =>
        decisions.interfaces.includes(name)
    )

    return (
        <>
            <ReviewCard
                title={t({ message: 'Guest', context: 'virtual machine' })}
                step={GUEST}
                onEdit={onEdit}
            >
                <CardDetail
                    label={t({ message: 'Guest', context: 'virtual machine' })}
                >
                    {guestName(preview)}
                </CardDetail>
                <CardDetail label={t`Node`}>{preview.nodeName}</CardDetail>
                <CardDetail label={'VMID'}>{preview.vmid}</CardDetail>
            </ReviewCard>

            <ReviewCard title={t`Details`} step={DETAILS} onEdit={onEdit}>
                <CardDetail label={t`Owner`}>
                    {owner && (
                        <>
                            {owner.name}
                            <span
                                className={'text-muted-foreground font-normal'}
                            >
                                {' '}
                                · {owner.email}
                            </span>
                        </>
                    )}
                </CardDetail>
                <CardDetail label={t`Name`}>{values.name}</CardDetail>
                <CardDetail label={t`Hostname`}>{values.hostname}</CardDetail>
                <CardDetail label={t`Tags`}>
                    {values.tags.length > 0
                        ? values.tags.join(listSeparator())
                        : t`None`}
                </CardDetail>
                <CardDetail label={t`Bandwidth`}>
                    {limit(values.bandwidth, t`Unmetered`, formatGib)}
                </CardDetail>
                <CardDetail label={t`Speed limit`}>
                    {limit(values.speedLimit, t`Uncapped`, n => `${n} MB/s`)}
                </CardDetail>
                <CardDetail label={t`Backups`}>
                    {limit(values.backupCount, t`Unlimited`, String)}
                </CardDetail>
                <CardDetail label={t`Backup storage`}>
                    {limit(values.backupSize, t`Unlimited`, formatGib)}
                </CardDetail>
                <GuestResources preview={preview} />
            </ReviewCard>

            <ReviewCard title={t`Network`} step={NETWORK} onEdit={onEdit}>
                <CardDetail label={t`Bridge`}>
                    {preview.bridge ?? t`None`}
                </CardDetail>
                <CardDetail label={'VLAN'}>
                    {preview.vlanTag ?? t`None`}
                </CardDetail>
                {removedInterfaces.length > 0 && (
                    <CardDetail label={t`Removed`}>
                        {removedInterfaces.join(', ')}
                    </CardDetail>
                )}
            </ReviewCard>

            <ReviewCard title={t`Addresses`} step={NETWORK} onEdit={onEdit}>
                {groups.map(([block, ips]) => (
                    <CardDetail key={block} label={block}>
                        <Lines items={ips.map(addressText)} />
                    </CardDetail>
                ))}
                {removed.length > 0 && (
                    <CardDetail label={t`Removed`}>
                        <Lines items={removed.map(addressText)} />
                    </CardDetail>
                )}
                <CardDetail label={t`Firewall`}>
                    <Trans>
                        On after the import. The server can use only the
                        addresses above.
                    </Trans>
                </CardDetail>
            </ReviewCard>

            {preview.previousServer && (
                <PreviousServer server={preview.previousServer} />
            )}

            {preview.hasDormantFirewallRules && (
                <NoticeLine>
                    <Trans>
                        The import turns on this VM's firewall. It has rules or
                        a blocking policy that aren't in effect yet and can cut
                        off traffic, so check them in Proxmox first.
                    </Trans>
                </NoticeLine>
            )}
        </>
    )
}

export default ReviewStep
