import { UploadedDisk } from '@/features/images/uploads/api'
import useChunkedUpload, {
    type ChunkedUpload,
} from '@/features/images/uploads/use-chunked-upload'
import { formatBytes } from '@/features/servers/storage/api.ts'
import { Trans, useLingui } from '@lingui/react/macro'

import { Button } from '@/components/ui/Button'
import { DiscardGuard } from '@/components/ui/Dialog/dismissal.ts'
import { Input } from '@/components/ui/Input'
import { LinearProgressBar } from '@/components/ui/Progress'

/** Hands one disk image to the panel to host. */
const DiskUploadField = ({
    onUploaded,
}: {
    onUploaded: (disk: UploadedDisk) => void
}) => {
    const upload = useChunkedUpload({ kind: 'image', onComplete: onUploaded })

    return (
        <>
            {/* Closing would stop the upload. */}
            <DiscardGuard isDirty={upload.isBusy} />
            <UploadField upload={upload} accept={'.qcow2,.img,.raw'} />
        </>
    )
}

/**
 * The control of a file that travels in chunks, with what a multi-gigabyte
 * transfer needs: how far it has got, a way to stop, and a way to pick up from
 * where a dropped connection left it rather than from zero.
 */
export const UploadField = ({
    upload,
    accept,
    ...props
}: {
    upload: ChunkedUpload
    accept: string
    id?: string
}) => {
    const { t } = useLingui()
    const sent = formatBytes(upload.sent)
    const total = formatBytes(upload.total)

    return (
        <div className={'flex flex-col gap-2'}>
            <Input
                {...props}
                type={'file'}
                accept={accept}
                disabled={upload.isBusy}
                // Choosing the same file again is a change too.
                onClick={event => {
                    event.currentTarget.value = ''
                }}
                onChange={event => {
                    const file = event.target.files?.[0]
                    if (file) void upload.start(file)
                }}
            />

            {(upload.isBusy || upload.status === 'interrupted') && (
                <>
                    <LinearProgressBar value={upload.percent} />
                    <div className={'flex items-center gap-2'}>
                        <p
                            className={
                                'text-hint text-muted-foreground grow tabular-nums'
                            }
                        >
                            {upload.status === 'finalizing'
                                ? t`Checking the file`
                                : t`${sent} of ${total}`}
                        </p>
                        {upload.status === 'interrupted' && (
                            <Button
                                type={'button'}
                                variant={'outline'}
                                size={'sm'}
                                onClick={() => void upload.resume()}
                            >
                                <Trans>Resume</Trans>
                            </Button>
                        )}
                        <Button
                            type={'button'}
                            variant={'ghost'}
                            size={'sm'}
                            onClick={() => void upload.cancel()}
                        >
                            <Trans>Cancel</Trans>
                        </Button>
                    </div>
                </>
            )}

            {upload.error && (
                <p className={'text-hint text-danger-text'}>{upload.error}</p>
            )}
        </div>
    )
}

export default DiskUploadField
