import { UploadedDisk } from '@/features/images/uploads/api'
import useImageDiskUpload from '@/features/images/uploads/use-image-disk-upload'
import { formatBytes } from '@/features/servers/storage/api.ts'
import { Trans, useLingui } from '@lingui/react/macro'

import { Button } from '@/components/ui/Button'
import { Input } from '@/components/ui/Input'
import { LinearProgressBar } from '@/components/ui/Progress'

interface Props {
    onUploaded: (disk: UploadedDisk) => void
}

/**
 * Hands one disk image to the panel to host.
 *
 * The file travels in chunks, so the controls are the ones a multi-gigabyte
 * transfer actually needs: how far it has got, a way to stop, and a way to pick
 * up from where a dropped connection left it rather than from zero.
 */
const DiskUploadField = ({ onUploaded }: Props) => {
    const { t } = useLingui()
    const upload = useImageDiskUpload({ onComplete: onUploaded })
    const sent = formatBytes(upload.sent)
    const total = formatBytes(upload.total)

    return (
        <div className={'flex flex-col gap-2'}>
            <Input
                type={'file'}
                accept={'.qcow2,.img,.raw'}
                disabled={upload.isBusy}
                onChange={event => {
                    const file = event.target.files?.[0]
                    if (file) void upload.start(file)
                }}
            />

            {upload.status !== 'idle' && upload.status !== 'done' && (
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
