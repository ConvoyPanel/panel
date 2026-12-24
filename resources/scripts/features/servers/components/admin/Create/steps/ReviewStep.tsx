import ImageMark from '@/features/images/components/ImageMark.tsx'
import { imageLoginAccount } from '@/features/images/login-account.ts'
import NodeMark from '@/features/nodes/components/NodeMark.tsx'
import { listSeparator } from '@/utils/list.ts'
import { Trans, useLingui } from '@lingui/react/macro'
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
}) => {
    const { i18n } = useLingui()
    const label = steps[step]?.label

    return (
        <Card>
            <CardHeader>
                <CardTitle>{label && i18n._(label)}</CardTitle>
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
}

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
    const { t } = useLingui()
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
    const builds = !values.deferredOsSelection
    const account = image ? imageLoginAccount(image) : null
    const disks: { storageId: string; size: number }[] = values.disks ?? []

    return (
        <>
            <NodeTagsNotice onChangeNode={() => onEdit(0)} />
            <ReviewCard step={0} onEdit={onEdit}>
                <CardDetail label={t`Owner`}>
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
                <CardDetail label={t`Server name`}>{values.name}</CardDetail>
                <CardDetail label={t`Hostname`}>{values.hostname}</CardDetail>
                <CardDetail label={t`Node`}>
                    {node && (
                        <Marked mark={<NodeMark />}>{node.displayName}</Marked>
                    )}
                </CardDetail>
                <CardDetail label={t`Storage`}>
                    {storage?.displayName ?? storage?.name}
                </CardDetail>
                <CardDetail label={t`VM ID`}>
                    {values.vmid || t`Next free ID`}
                </CardDetail>
                <CardDetail label={t`Tags`}>
                    {values.tags?.length > 0
                        ? values.tags.join(listSeparator())
                        : t`None`}
                </CardDetail>
            </ReviewCard>

            <ReviewCard step={1} onEdit={onEdit}>
                <CardDetail label={t`Preset`}>
                    {preset?.name ?? t`None`}
                </CardDetail>
                <CardDetail label={t`vCPU`}>{Number(values.cpu)}</CardDetail>
                <CardDetail label={t`Memory`}>
                    {formatGib(values.memory)}
                </CardDetail>
                <CardDetail label={t`Primary disk`}>
                    {formatGib(values.disk)}
                </CardDetail>
                {disks.map((disk, index) => {
                    const number = index + 2
                    const size = formatGib(disk.size)
                    const diskStorage = storageOf(disk.storageId)
                    const storageName =
                        diskStorage?.displayName ?? diskStorage?.name

                    return (
                        <CardDetail key={index} label={t`Disk ${number}`}>
                            {diskStorage ? (
                                <Trans>
                                    {size} on <bdi>{storageName}</bdi>
                                </Trans>
                            ) : (
                                size
                            )}
                        </CardDetail>
                    )
                })}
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
            </ReviewCard>

            <ReviewCard step={2} onEdit={onEdit}>
                <CardDetail label={t`Network interface`}>
                    {networkInterface?.name}
                </CardDetail>
                <CardDetail label={t`VLAN`}>
                    {values.vlanTag ? `VLAN ${values.vlanTag}` : t`None`}
                </CardDetail>
                <CardDetail label={t`Addresses`}>
                    {describeAddressChoice(values) || t`None`}
                </CardDetail>
            </ReviewCard>

            <ReviewCard step={3} onEdit={onEdit}>
                {values.deferredOsSelection && (
                    <CardDetail label={t`Image`}>
                        <Trans>Owner chooses</Trans>
                    </CardDetail>
                )}
                {builds && (
                    <>
                        <CardDetail label={t`Image`}>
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
                        {values.sshKey && (
                            <CardDetail label={t`SSH key`}>{t`Set`}</CardDetail>
                        )}
                        <CardDetail label={t`Start once installed`}>
                            {values.shouldStartOnCompletion ? t`Yes` : t`No`}
                        </CardDetail>
                    </>
                )}
            </ReviewCard>
        </>
    )
}

export default ReviewStep
