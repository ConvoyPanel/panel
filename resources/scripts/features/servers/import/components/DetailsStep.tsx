import UserPicker from '@/features/servers/components/admin/Create/pickers/UserPicker.tsx'
import { formatBytes } from '@/features/servers/storage/api.ts'
import { Trans, useLingui } from '@lingui/react/macro'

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
                    <div className={'grid grid-cols-1 gap-4 sm:grid-cols-2'}>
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
