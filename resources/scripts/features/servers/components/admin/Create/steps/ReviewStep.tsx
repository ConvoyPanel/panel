import ImageMark from '@/features/images/components/ImageMark.tsx'
import { imageLoginAccount } from '@/features/images/login-account.ts'
import NodeMark from '@/features/nodes/components/NodeMark.tsx'
import { useLingui } from '@lingui/react/macro'
import { ReactNode } from 'react'

import { Button } from '@/components/ui/Button'
import {
    Card,
    CardAction,
    CardContent,
    CardDetail,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import UserAvatar from '@/components/ui/UserAvatar.tsx'

import NodeTagsNotice from '../NodeTagsNotice'
import { formatGib, steps } from '../form'
import { describeAddressChoice, useChosen } from './use-step-summary'

const ReviewCard = ({
    step,
    onEdit,
    children,
}: {
    step: number
    onEdit: (step: number) => void
    children: ReactNode
}) => (
    <Card>
        <CardHeader>
            <CardTitle>{steps[step]?.label}</CardTitle>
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

/** A value with its mark beside it, right-aligned in a detail row. */
const Marked = ({
    mark,
    children,
}: {
    mark: ReactNode
    children: ReactNode
}) => (
    <span className={'inline-flex max-w-full items-center gap-2'}>
        {mark}
        <span className={'truncate'}>{children}</span>
    </span>
)

const limit = (value: unknown, off: string, format: (n: number) => string) =>
    Number(value) === -1 ? off : format(Number(value))

/** Step 5: everything the request will carry, a card per step. */
const ReviewStep = ({ onEdit }: { onEdit: (step: number) => void }) => {
    const {
        values,
        owner,
        node,
        storage,
        storageOf,
        networkInterface,
        preset,
        image,
        imageGroup,
    } = useChosen()
    const { t } = useLingui()
    const builds = !values.deferredOsSelection
    const account = image ? imageLoginAccount(image) : null
    const disks: { storageId: string; size: number }[] = values.disks ?? []

    return (
        <>
            <NodeTagsNotice onChangeNode={() => onEdit(0)} />
            <ReviewCard step={0} onEdit={onEdit}>
                <CardDetail label={'Owner'}>
                    {owner && (
                        <Marked
                            mark={
                                <UserAvatar
                                    name={owner.name}
                                    src={owner.avatarUrl}
                                    className={'size-5 text-[11px]'}
                                />
                            }
                        >
                            {owner.name}
                        </Marked>
                    )}
                </CardDetail>
                <CardDetail label={'Server name'}>{values.name}</CardDetail>
                <CardDetail label={'Hostname'}>{values.hostname}</CardDetail>
                <CardDetail label={'Node'}>
                    {node && (
                        <Marked mark={<NodeMark />}>{node.displayName}</Marked>
                    )}
                </CardDetail>
                <CardDetail label={'Storage'}>
                    {storage?.displayName ?? storage?.name}
                </CardDetail>
                <CardDetail label={'VM ID'}>
                    {values.vmid || 'Next free ID'}
                </CardDetail>
            </ReviewCard>

            <ReviewCard step={1} onEdit={onEdit}>
                <CardDetail label={'Preset'}>
                    {preset?.name ?? 'None'}
                </CardDetail>
                <CardDetail label={'vCPU'}>{Number(values.cpu)}</CardDetail>
                <CardDetail label={'Memory'}>
                    {formatGib(values.memory)}
                </CardDetail>
                <CardDetail label={'Primary disk'}>
                    {formatGib(values.disk)}
                </CardDetail>
                {disks.map((disk, index) => (
                    <CardDetail key={index} label={`Disk ${index + 2}`}>
                        {formatGib(disk.size)}
                        {storageOf(disk.storageId) && (
                            <>
                                {' '}
                                on{' '}
                                <bdi>
                                    {storageOf(disk.storageId)?.displayName ??
                                        storageOf(disk.storageId)?.name}
                                </bdi>
                            </>
                        )}
                    </CardDetail>
                ))}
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
            </ReviewCard>

            <ReviewCard step={2} onEdit={onEdit}>
                <CardDetail label={'Network interface'}>
                    {networkInterface?.name}
                </CardDetail>
                <CardDetail label={'VLAN'}>
                    {values.vlanTag ? `VLAN ${values.vlanTag}` : 'None'}
                </CardDetail>
                <CardDetail label={'Addresses'}>
                    {describeAddressChoice(values) || 'None'}
                </CardDetail>
            </ReviewCard>

            <ReviewCard step={3} onEdit={onEdit}>
                {values.deferredOsSelection && (
                    <CardDetail label={'Image'}>Owner chooses</CardDetail>
                )}
                {builds && (
                    <>
                        <CardDetail label={'Image'}>
                            {image && (
                                <Marked
                                    mark={
                                        <ImageMark
                                            size={'sm'}
                                            icon={imageGroup?.icon ?? null}
                                            name={
                                                imageGroup?.name ?? image.name
                                            }
                                        />
                                    }
                                >
                                    {image.name}
                                </Marked>
                            )}
                        </CardDetail>
                        <CardDetail
                            label={
                                account
                                    ? t`Password for ${account}`
                                    : t`Password`
                            }
                        >
                            {values.accountPassword ? t`Set` : null}
                        </CardDetail>
                        <CardDetail label={'Start once installed'}>
                            {values.shouldStartOnCompletion ? 'Yes' : 'No'}
                        </CardDetail>
                    </>
                )}
            </ReviewCard>
        </>
    )
}

export default ReviewStep
