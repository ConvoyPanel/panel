import { formatGib } from '@/features/servers/components/admin/Create/form.ts'
import { useUser } from '@/features/users/api.ts'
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
                    Edit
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
            <span key={index}>{item}</span>
        ))}
    </span>
)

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
            <ReviewCard title={'Guest'} step={GUEST} onEdit={onEdit}>
                <CardDetail label={'Guest'}>{guestName(preview)}</CardDetail>
                <CardDetail label={'Node'}>{preview.nodeName}</CardDetail>
                <CardDetail label={'VMID'}>{preview.vmid}</CardDetail>
            </ReviewCard>

            <ReviewCard title={'Details'} step={DETAILS} onEdit={onEdit}>
                <CardDetail label={'Owner'}>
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
                <CardDetail label={'Name'}>{values.name}</CardDetail>
                <CardDetail label={'Hostname'}>{values.hostname}</CardDetail>
                <CardDetail label={'Bandwidth'}>
                    {limit(values.bandwidth, 'Unmetered', formatGib)}
                </CardDetail>
                <CardDetail label={'Speed limit'}>
                    {limit(values.speedLimit, 'Uncapped', n => `${n} MB/s`)}
                </CardDetail>
                <CardDetail label={'Backups'}>
                    {limit(values.backupCount, 'Unlimited', String)}
                </CardDetail>
                <CardDetail label={'Backup storage'}>
                    {limit(values.backupSize, 'Unlimited', formatGib)}
                </CardDetail>
                <GuestResources preview={preview} />
            </ReviewCard>

            <ReviewCard title={'Network'} step={NETWORK} onEdit={onEdit}>
                <CardDetail label={'Bridge'}>{preview.bridge}</CardDetail>
                <CardDetail label={'VLAN'}>
                    {preview.vlanTag ?? 'None'}
                </CardDetail>
                {removedInterfaces.length > 0 && (
                    <CardDetail label={'Removed'}>
                        {removedInterfaces.join(', ')}
                    </CardDetail>
                )}
            </ReviewCard>

            <ReviewCard title={'Addresses'} step={NETWORK} onEdit={onEdit}>
                {groups.map(([block, ips]) => (
                    <CardDetail key={block} label={block}>
                        <Lines items={ips} />
                    </CardDetail>
                ))}
                {removed.length > 0 && (
                    <CardDetail label={'Removed'}>
                        <Lines items={removed} />
                    </CardDetail>
                )}
            </ReviewCard>
        </>
    )
}

export default ReviewStep
