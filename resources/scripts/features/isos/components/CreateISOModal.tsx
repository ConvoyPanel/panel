import { UploadField } from '@/features/images/uploads/DiskUploadField'
import type { UploadedFile } from '@/features/images/uploads/api'
import useChunkedUpload from '@/features/images/uploads/use-chunked-upload'
import {
    createISO,
    isoQueries,
    isoSchema,
    queryRemoteFile,
} from '@/features/isos/api'
import { formatBytes } from '@/features/servers/storage/api.ts'
import {
    getApiErrorCode,
    getApiErrorReason,
    setFormError,
} from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconCloudUpload } from '@tabler/icons-react'
import { useQueryClient } from '@tanstack/react-query'
import { useCallback, useRef, useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import { DiscardGuard } from '@/components/ui/Dialog/dismissal.ts'
import { Form, FormButton } from '@/components/ui/Form'
import { CheckboxForm, InputForm } from '@/components/ui/Forms'
import { Label } from '@/components/ui/Label'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

interface LinkCheck {
    url: string
    state: 'checking' | 'read' | 'page' | 'failed'
    /** Why it couldn't be checked, when the panel knows. */
    reason?: string
}

interface Props {
    open: boolean
    onOpenChange: (open: boolean) => void
}

/**
 * Adds an ISO to the library.
 *
 * No node is chosen and nothing is transferred here: the panel is only being
 * told what the ISO is and where the bytes are. The first node someone mounts
 * it on is the one that fetches it.
 */
const CreateISOModal = ({ open, onOpenChange }: Props) => {
    const { t } = useLingui()
    const queryClient = useQueryClient()
    const [link, setLink] = useState<LinkCheck | null>(null)
    // Set while a link is read, and the last one read.
    const probed = useRef<string | null>(null)

    const form = useForm<
        z.input<typeof isoSchema>,
        unknown,
        z.output<typeof isoSchema>
    >({
        resolver: zodResolver(isoSchema),
        defaultValues: {
            name: '',
            fileName: '',
            url: '',
            path: null,
            sha256: null,
            size: null,
            isAdminOnly: false,
        },
    })

    const path = form.watch('path')
    const size = form.watch('size') as number | null
    const url = form.watch('url')
    const checked = link?.url === url.trim() ? link : null

    /** The source names the file, unless somebody typed a name themselves. */
    const { setValue, setError, clearErrors } = form
    const isNamed = !!form.formState.dirtyFields.fileName
    const suggestName = useCallback(
        (name: string) => {
            if (isNamed) return

            setValue('fileName', name)
            // The one an empty field left.
            clearErrors('fileName')
        },
        [isNamed, setValue, clearErrors]
    )

    const adopt = useCallback(
        (file: UploadedFile) => {
            setValue('url', '')
            setValue('path', file.path)
            setValue('sha256', file.sha256)
            setValue('size', file.size)
            suggestName(file.fileName)
        },
        [setValue, suggestName]
    )

    // Here rather than in the field, which goes once there is a file.
    const upload = useChunkedUpload({ kind: 'iso', onComplete: adopt })

    const removeUpload = () => {
        setValue('path', null)
        setValue('sha256', null)
        setValue('size', null)
        void upload.cancel()
    }

    /** One probe fills in the two fields nobody should be typing from a URL. */
    const probe = async (url: string) => {
        if (probed.current === url) return
        probed.current = url
        setValue('size', null)
        setLink({ url, state: 'checking' })

        const finish = (state: LinkCheck['state'], reason?: string) => {
            // Another link was entered in the meantime.
            if (probed.current === url) setLink({ url, state, reason })
        }

        try {
            const meta = await queryRemoteFile(url)
            if (probed.current !== url) return

            if (meta.mimeType?.startsWith('text/html')) {
                finish('page')
                return
            }

            suggestName(meta.fileName)
            setValue('size', meta.size)
            finish('read')
        } catch (e) {
            // A link Proxmox cannot inspect is still perfectly usable; the
            // admin just fills in the name themselves. For any other reason
            // the panel says which.
            finish(
                'failed',
                getApiErrorCode(e) === 'invalid_iso_link'
                    ? undefined
                    : getApiErrorReason(e)
            )
        }
    }

    const reset = () => {
        void upload.cancel()
        form.reset()
        probed.current = null
        setLink(null)
    }

    const webPage = t`This link opens a web page, not an ISO file.`
    const linkHint = {
        checking: t`Checking the link…`,
        page: webPage,
        failed:
            checked?.reason ??
            t`None of your nodes could check this link. Enter the file name yourself.`,
        read: size
            ? t`${formatBytes(size)}. Your nodes must be able to reach it.`
            : t`Your nodes must be able to reach it.`,
    }

    const submit = async (data: z.output<typeof isoSchema>) => {
        if (checked?.state === 'page') {
            setError('url', { message: webPage })
            return
        }

        try {
            await createISO(data)
            await queryClient.invalidateQueries({ queryKey: isoQueries.all() })

            onOpenChange(false)
            toast.add({ title: t`ISO added`, type: 'success' })
        } catch (e) {
            setFormError(form, e, t`Couldn’t add the ISO.`)
        }
    }

    return (
        <ResponsiveDialog open={open} onOpenChange={onOpenChange}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Add ISO</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                {/* A file is no less work than what was typed. */}
                <DiscardGuard
                    isDirty={upload.isBusy || path !== null}
                    reset={reset}
                />
                <Form {...form}>
                    <form noValidate onSubmit={form.handleSubmit(submit)}>
                        <ResponsiveDialogBody className={'flex flex-col gap-4'}>
                            <InputForm
                                name={'name'}
                                label={t`Name`}
                                description={t`Customers see this.`}
                            />

                            {path ? (
                                <div className={'flex flex-col gap-1.5'}>
                                    <Label>
                                        <Trans>File</Trans>
                                    </Label>
                                    <div className={'flex items-center gap-2'}>
                                        <IconCloudUpload
                                            aria-hidden
                                            className={
                                                'text-muted-foreground size-4 shrink-0'
                                            }
                                        />
                                        <p className={'min-w-0 grow truncate'}>
                                            <bdi>{upload.fileName}</bdi>{' '}
                                            <span
                                                className={
                                                    'text-muted-foreground tabular-nums'
                                                }
                                            >
                                                {formatBytes(size ?? 0)}
                                            </span>
                                        </p>
                                        <Button
                                            type={'button'}
                                            variant={'ghost'}
                                            size={'sm'}
                                            onClick={removeUpload}
                                        >
                                            <Trans>Remove</Trans>
                                        </Button>
                                    </div>
                                </div>
                            ) : (
                                <>
                                    <InputForm
                                        name={'url'}
                                        label={t`Link`}
                                        disabled={upload.isBusy}
                                        placeholder={
                                            'https://example.com/debian-12.iso'
                                        }
                                        description={
                                            linkHint[checked?.state ?? 'read']
                                        }
                                        formItemProps={{
                                            onBlur: () => {
                                                const link = url.trim()
                                                if (URL.canParse(link)) {
                                                    void probe(link)
                                                }
                                            },
                                        }}
                                    />

                                    <div className={'flex flex-col gap-1.5'}>
                                        <Label htmlFor={'iso-file'}>
                                            <Trans>Or upload a file</Trans>
                                        </Label>
                                        <UploadField
                                            id={'iso-file'}
                                            upload={upload}
                                            accept={'.iso'}
                                        />
                                    </div>
                                </>
                            )}

                            <InputForm
                                name={'fileName'}
                                technical
                                label={t`File name`}
                                description={t`The name on each node.`}
                            />
                            <CheckboxForm
                                name={'isAdminOnly'}
                                label={t`Admin only`}
                                description={t`Hidden from customers.`}
                            />
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter className={'mt-4'}>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant={'ghost'} type={'button'}>
                                        <Trans>Cancel</Trans>
                                    </Button>
                                }
                            />
                            <FormButton disabled={upload.isBusy}>
                                <Trans>Add ISO</Trans>
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default CreateISOModal
