import UserPicker from '@/features/servers/components/admin/Create/pickers/UserPicker.tsx'
import { formatBytes } from '@/features/servers/storage/api.ts'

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

/** `scsi0 · local-zfs · 200 GiB · boot`, the boot mark in the muted colour. */
export const DiskLine = ({ disk }: { disk: ImportDisk }) => (
    <span>
        {disk.interface} · {disk.storageName} · {formatBytes(disk.size)}
        {disk.isBoot && (
            <span className={'text-muted-foreground'}> · boot</span>
        )}
    </span>
)

/** What the guest already is, read from its config. */
export const GuestResources = ({ preview }: { preview: ImportPreview }) => (
    <>
        <CardDetail label={'vCPU'}>{preview.cpuCount}</CardDetail>
        <CardDetail label={'Memory'}>{formatBytes(preview.memory)}</CardDetail>
        <CardDetail label={'Disks'}>
            <span className={'flex flex-col items-end gap-1'}>
                {preview.disks.map(disk => (
                    <DiskLine key={disk.interface} disk={disk} />
                ))}
            </span>
        </CardDetail>
    </>
)

/** Step 2: who owns it, what it's called, and its limits. */
const DetailsStep = ({ preview }: { preview: ImportPreview }) => (
    <>
        <Card>
            <CardHeader>
                <CardTitle>Owner and name</CardTitle>
            </CardHeader>
            <CardContent className={'flex flex-col gap-4'}>
                <UserPicker />
                <div className={'grid grid-cols-1 gap-4 sm:grid-cols-2'}>
                    <InputForm
                        name={'name'}
                        label={'Name'}
                        autoComplete={'off'}
                    />
                    <InputForm
                        name={'hostname'}
                        label={'Hostname'}
                        autoComplete={'off'}
                    />
                </div>
            </CardContent>
        </Card>
        <Card>
            <CardHeader>
                <CardTitle>Limits</CardTitle>
            </CardHeader>
            <CardContent variant={'flush'}>
                <LimitField
                    name={'bandwidth'}
                    label={'Bandwidth'}
                    suffix={'GiB'}
                    offLabel={'Unmetered'}
                    inputMode={'decimal'}
                />
                <LimitField
                    name={'speedLimit'}
                    label={'Speed limit'}
                    suffix={'MB/s'}
                    offLabel={'Uncapped'}
                    inputMode={'decimal'}
                />
                <LimitField
                    name={'backupCount'}
                    label={'Backups'}
                    offLabel={'Unlimited'}
                    inputMode={'numeric'}
                />
                <LimitField
                    name={'backupSize'}
                    label={'Backup storage'}
                    suffix={'GiB'}
                    offLabel={'Unlimited'}
                    inputMode={'decimal'}
                />
            </CardContent>
        </Card>
        <Card>
            <CardHeader>
                <CardTitle>Resources</CardTitle>
                <CardAction>
                    <span className={'text-hint text-muted-foreground'}>
                        Read from the guest
                    </span>
                </CardAction>
            </CardHeader>
            <CardContent variant={'rows'} as={'dl'}>
                <GuestResources preview={preview} />
            </CardContent>
        </Card>
    </>
)

export default DetailsStep
