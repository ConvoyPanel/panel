import UserPicker from '@/features/servers/components/admin/Create/pickers/UserPicker.tsx'
import ServerTagsField from '@/features/servers/components/admin/detail/ServerTagsField.tsx'
import { formatBytes } from '@/features/servers/storage/api.ts'
import { listSeparator } from '@/utils/list.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useFormContext, useWatch } from 'react-hook-form'

import { Button } from '@/components/ui/Button'
import {
    Card,
    CardAction,
    CardContent,
    CardDetail,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { InputForm, LimitField } from '@/components/ui/Forms'

import type { ImportDisk, ImportPreview } from '../api'
import type { ImportFormInput } from '../form'

/** `scsi0 · local-zfs · 200 GiB · boot`, the boot mark in the muted color. */
export const DiskLine = ({ disk }: { disk: ImportDisk }) => (
    <span>
        {disk.interface} · {disk.storageName} · {formatBytes(disk.size)}
        {disk.isBoot && (
            <span className={'text-muted-foreground'}>
                {' '}
                · <Trans>boot</Trans>
            </span>
        )}
    </span>
)

/** What the guest already is, read from its config. */
export const GuestResources = ({ preview }: { preview: ImportPreview }) => {
    const { t } = useLingui()

    return (
        <>
            <CardDetail label={'vCPU'}>{preview.cpuCount}</CardDetail>
            <CardDetail label={t`Memory`}>
                {formatBytes(preview.memory)}
            </CardDetail>
            <CardDetail label={t`Disks`}>
                <span className={'flex flex-col items-end gap-1'}>
                    {preview.disks.map(disk => (
                        <DiskLine key={disk.interface} disk={disk} />
                    ))}
                </span>
            </CardDetail>
        </>
    )
}

/** Offers the tags the guest already has in Proxmox. */
const GuestTags = ({ tags }: { tags: string[] }) => {
    const { getValues, setValue } = useFormContext<ImportFormInput>()
    const chosen = useWatch<ImportFormInput, 'tags'>({ name: 'tags' })
    const left = tags.filter(tag => !chosen.includes(tag))
    const names = left.join(listSeparator())

    if (left.length === 0) return null

    return (
        <div
            className={
                'text-hint text-muted-foreground flex flex-wrap items-center gap-x-3 gap-y-1'
            }
        >
            <span>
                <Trans>
                    Tags in Proxmox:{' '}
                    <span className={'text-foreground'}>{names}</span>
                </Trans>
            </span>
            <Button
                type={'button'}
                variant={'outline'}
                size={'sm'}
                onClick={() =>
                    setValue('tags', [...getValues('tags'), ...left], {
                        shouldDirty: true,
                        shouldValidate: true,
                    })
                }
            >
                <Trans>Add them</Trans>
            </Button>
        </div>
    )
}

/** Step 2: who owns it, what it's called, and its limits. */
const DetailsStep = ({ preview }: { preview: ImportPreview }) => {
    const { t } = useLingui()

    return (
        <>
            <Card>
                <CardHeader>
                    <CardTitle>
                        <Trans>Owner and name</Trans>
                    </CardTitle>
                </CardHeader>
                <CardContent className={'flex flex-col gap-4'}>
                    <UserPicker />
                    <div className={'grid grid-cols-1 gap-4 @md:grid-cols-2'}>
                        <InputForm
                            name={'name'}
                            technical
                            label={t`Name`}
                            autoComplete={'off'}
                        />
                        <InputForm
                            name={'hostname'}
                            technical
                            label={t`Hostname`}
                            autoComplete={'off'}
                        />
                    </div>
                    <ServerTagsField />
                    <GuestTags tags={preview.tags} />
                </CardContent>
            </Card>
            <Card>
                <CardHeader>
                    <CardTitle>
                        <Trans>Limits</Trans>
                    </CardTitle>
                </CardHeader>
                <CardContent variant={'flush'}>
                    <LimitField
                        name={'bandwidth'}
                        label={t`Bandwidth`}
                        suffix={'GiB'}
                        offLabel={t`Unmetered`}
                        inputMode={'decimal'}
                    />
                    <LimitField
                        name={'speedLimit'}
                        label={t`Speed limit`}
                        suffix={'MB/s'}
                        offLabel={t`Uncapped`}
                        inputMode={'decimal'}
                    />
                    <LimitField
                        name={'backupCount'}
                        label={t`Backups`}
                        offLabel={t`Unlimited`}
                        inputMode={'numeric'}
                    />
                    <LimitField
                        name={'backupSize'}
                        label={t`Backup storage`}
                        suffix={'GiB'}
                        offLabel={t`Unlimited`}
                        inputMode={'decimal'}
                    />
                </CardContent>
            </Card>
            <Card>
                <CardHeader>
                    <CardTitle>
                        <Trans>Resources</Trans>
                    </CardTitle>
                    <CardAction>
                        <span className={'text-hint text-muted-foreground'}>
                            <Trans>Read from the guest</Trans>
                        </span>
                    </CardAction>
                </CardHeader>
                <CardContent variant={'rows'} as={'dl'}>
                    <GuestResources preview={preview} />
                </CardContent>
            </Card>
        </>
    )
}

export default DetailsStep
