import { type ISO, isoQueries, updateISO } from '@/features/isos/api'
import { setFormError } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { useQueryClient } from '@tanstack/react-query'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import { FieldGroup } from '@/components/ui/Field'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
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

const schema = z.object({
    name: z.string().trim().min(1).max(40),
    fileName: z
        .string()
        .trim()
        .min(1)
        .max(191)
        .endsWith('.iso', { error: () => t`The file name must end in .iso` }),
    url: z.string().trim(),
    sha256: z
        .string()
        .trim()
        .regex(/^([a-f0-9]{64})?$/i, {
            error: () => t`A SHA-256 is 64 hex characters.`,
        }),
})

type Values = z.infer<typeof schema>

interface Props {
    iso: ISO | null
    onClose: () => void
}

/**
 * The label, file name and, for a linked ISO, its URL and checksum. A node
 * keeps any copy it has under the file name, so a different file needs a new
 * one; the server refuses a new checksum without it.
 */
const EditISOModal = ({ iso, onClose }: Props) => {
    const queryClient = useQueryClient()
    const form = useForm<Values>({ resolver: zodResolver(schema) })

    useEffect(() => {
        if (iso)
            form.reset({
                name: iso.name,
                fileName: iso.fileName,
                url: iso.url ?? '',
                sha256: iso.sha256 ?? '',
            })
    }, [form, iso])

    const submit = async (values: Values) => {
        if (!iso) return

        try {
            await updateISO(iso.uuid, {
                name: values.name,
                isAdminOnly: iso.isAdminOnly,
                fileName: values.fileName,
                sha256: values.sha256 === '' ? null : values.sha256,
                ...(iso.isHosted ? {} : { url: values.url }),
            })
            await queryClient.invalidateQueries({ queryKey: isoQueries.all() })
            onClose()
            toast.add({ title: t`ISO updated`, type: 'success' })
        } catch (e) {
            setFormError(form, e, t`Couldn’t update the ISO.`)
        }
    }

    return (
        <ResponsiveDialog
            open={!!iso}
            onOpenChange={open => !open && onClose()}
        >
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Edit ISO</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form noValidate onSubmit={form.handleSubmit(submit)}>
                        <ResponsiveDialogBody>
                            <FieldGroup>
                                <InputForm name={'name'} label={t`Name`} />
                                <InputForm
                                    name={'fileName'}
                                    technical
                                    label={t`File name`}
                                    className={'font-mono'}
                                    description={t`Nodes keep the copy they have under this name. Change it when the file changes, so they fetch the new one.`}
                                />
                                {!iso?.isHosted && (
                                    <InputForm
                                        name={'url'}
                                        technical
                                        label={'URL'}
                                        className={'font-mono'}
                                    />
                                )}
                                <InputForm
                                    name={'sha256'}
                                    technical
                                    label={'SHA-256'}
                                    className={'font-mono'}
                                    placeholder={t`Not checked`}
                                />
                            </FieldGroup>
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter className={'mt-4'}>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant={'ghost'} type={'button'}>
                                        <Trans>Cancel</Trans>
                                    </Button>
                                }
                            />
                            <FormButton disabled={!form.formState.isDirty}>
                                <Trans>Save</Trans>
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default EditISOModal
