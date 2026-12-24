import {
    createISO,
    isoQueries,
    isoSchema,
    queryRemoteFile,
    uploadISO,
} from '@/features/isos/api'
import useAfterClose from '@/hooks/use-after-close.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconPlus } from '@tabler/icons-react'
import { useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import { Form, FormButton } from '@/components/ui/Form'
import { CheckboxForm, InputForm } from '@/components/ui/Forms'
import { Input } from '@/components/ui/Input'
import { Label } from '@/components/ui/Label'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
    ResponsiveDialogTrigger,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

/**
 * Adds an ISO to the library.
 *
 * No node is chosen and nothing is transferred here: the panel is only being
 * told what the ISO is and where the bytes are. The first node someone mounts
 * it on is the one that fetches it.
 */
const CreateISOModal = () => {
    const { t, i18n } = useLingui()
    const queryClient = useQueryClient()
    const [open, setOpen] = useState(false)
    const [uploading, setUploading] = useState(false)
    const [progress, setProgress] = useState(0)

    const form = useForm<z.input<typeof isoSchema>>({
        resolver: zodResolver(isoSchema),
        defaultValues: {
            name: '',
            fileName: '',
            url: null,
            path: null,
            sha256: null,
            size: null,
            isAdminOnly: false,
        },
    })

    const path = form.watch('path')
    const percent = i18n.number(progress, { style: 'percent' })

    /** Unless one was typed. Also clears the error an empty field left. */
    const fillFileName = (fileName: string) => {
        if (form.getValues('fileName')) return

        form.setValue('fileName', fileName)
        form.clearErrors('fileName')
    }

    /** One probe fills in the two fields nobody should be typing from a URL. */
    const probe = async (url: string) => {
        try {
            const meta = await queryRemoteFile(url)

            fillFileName(meta.fileName)

            form.setValue('size', meta.size)
        } catch {
            // A link Proxmox cannot inspect is still perfectly usable; the
            // admin just fills in the name themselves.
        }
    }

    const upload = async (file: File) => {
        setUploading(true)
        setProgress(0)

        try {
            const uploaded = await uploadISO(file, setProgress)

            form.setValue('url', null)
            form.setValue('path', uploaded.path)
            form.setValue('sha256', uploaded.sha256)
            form.setValue('size', uploaded.size)

            fillFileName(uploaded.fileName)
        } catch {
            toast.add({ title: t`Couldn’t upload the ISO.`, type: 'error' })
        } finally {
            setUploading(false)
        }
    }

    const [afterClose, onOpenChangeComplete] = useAfterClose()

    const submit = async (data: z.input<typeof isoSchema>) => {
        try {
            await createISO(data as z.infer<typeof isoSchema>)
            await queryClient.invalidateQueries({ queryKey: isoQueries.all() })

            afterClose(() => form.reset())
            setOpen(false)
            toast.add({ title: t`ISO added`, type: 'success' })
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({ title: t`Couldn’t add the ISO.`, type: 'error' })
            }
        }
    }

    return (
        <ResponsiveDialog
            open={open}
            onOpenChange={setOpen}
            onOpenChangeComplete={onOpenChangeComplete}
        >
            <ResponsiveDialogTrigger
                render={
                    <Button>
                        <IconPlus className={'size-4'} /> <Trans>Add ISO</Trans>
                    </Button>
                }
            />
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Add ISO</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit)}>
                        <ResponsiveDialogBody className={'flex flex-col gap-4'}>
                            <InputForm
                                name={'name'}
                                label={t`Name`}
                                description={t`Customers see this.`}
                            />

                            {path ? (
                                <p className={'text-muted-foreground'}>
                                    <Trans>
                                        Uploaded. Convoy serves this file to
                                        your nodes.
                                    </Trans>
                                </p>
                            ) : (
                                <>
                                    <div className={'flex flex-col gap-1.5'}>
                                        <Label>
                                            <Trans>Link</Trans>
                                        </Label>
                                        <Input
                                            placeholder={
                                                'https://example.com/debian-12.iso'
                                            }
                                            onChange={event => {
                                                form.setValue(
                                                    'url',
                                                    event.target.value || null
                                                )
                                            }}
                                            onBlur={event =>
                                                event.target.value &&
                                                probe(event.target.value)
                                            }
                                        />
                                        <p
                                            className={
                                                'text-hint text-muted-foreground'
                                            }
                                        >
                                            <Trans>
                                                Your nodes must be able to reach
                                                it.
                                            </Trans>
                                        </p>
                                    </div>

                                    <div className={'flex flex-col gap-1.5'}>
                                        <Label>
                                            <Trans>Or upload a file</Trans>
                                        </Label>
                                        <Input
                                            type={'file'}
                                            accept={'.iso'}
                                            disabled={uploading}
                                            onChange={event => {
                                                const file =
                                                    event.target.files?.[0]
                                                if (file) void upload(file)
                                            }}
                                        />
                                        {uploading && (
                                            <p
                                                className={
                                                    'text-hint text-muted-foreground tabular-nums'
                                                }
                                            >
                                                <Trans>
                                                    Uploading {percent}
                                                </Trans>
                                            </p>
                                        )}
                                    </div>
                                </>
                            )}

                            <InputForm
                                name={'fileName'}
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
                            <FormButton disabled={uploading}>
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
