import {
    createServerPreset,
    serverPresetQueries,
    serverPresetSchema,
} from '@/features/servers/presets/api.ts'
import {
    describePresetPlacement,
    describePresetSettings,
    presetSettingsFromForm,
} from '@/features/servers/presets/form-mapping.ts'
import useAfterClose from '@/hooks/use-after-close.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import type { ServerPreset, ServerPresetSettings } from '@/types/server-preset'
import { handleFormErrors, hasFieldErrorsOutside } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconBookmark } from '@tabler/icons-react'
import { ReactElement, useState } from 'react'
import { useForm, useFormContext } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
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
    ResponsiveDialogTrigger,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

/**
 * Saves the create form as it currently stands, so the next identical build is
 * one pick instead of fifteen fields.
 *
 * The create form is *not* validated first, on purpose: a preset is allowed to
 * be a partial answer, and demanding a name and hostname before you can save
 * the shape of a build would defeat the point.
 */
const SavePresetDialog = ({ trigger }: { trigger?: ReactElement }) => {
    const { t } = useLingui()
    const [open, setOpen] = useState(false)
    const { getValues } = useFormContext()
    const mutate = useQueryMutator<ServerPreset[]>(
        serverPresetQueries.list().queryKey
    )

    const form = useForm({
        resolver: zodResolver(serverPresetSchema),
        defaultValues: { name: '', description: '' },
    })

    // Read once per open so the summary under the fields cannot drift from what
    // the button will actually save.
    const settings = open
        ? (presetSettingsFromForm(getValues()) as ServerPresetSettings)
        : null

    const [afterClose, onOpenChangeComplete] = useAfterClose()

    const submit = async (data: z.infer<typeof serverPresetSchema>) => {
        try {
            const preset = await createServerPreset(
                data,
                presetSettingsFromForm(getValues())
            )

            await mutate(presets => [...(presets ?? []), preset], false)

            toast.add({ title: t`Preset saved`, type: 'success' })

            afterClose(() => form.reset())
            setOpen(false)
        } catch (e) {
            // The build's own values are checked too, and they aren't fields here.
            if (
                !handleFormErrors(e, form.setError) ||
                hasFieldErrorsOutside(e, ['name', 'description'])
            ) {
                toast.add({ title: t`Couldn't save the preset`, type: 'error' })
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
                    trigger ?? (
                        <Button type={'button'} variant={'outline'} size={'sm'}>
                            <IconBookmark className={'size-4'} />
                            <Trans>Save as preset</Trans>
                        </Button>
                    )
                }
            />
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Save as preset</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    {/* The dialog is portalled out of the create form in the
                        DOM but not in React, so its submit would bubble into
                        that form's handler and create the server. */}
                    <form
                        onSubmit={event => {
                            event.stopPropagation()
                            void form.handleSubmit(submit)(event)
                        }}
                    >
                        <ResponsiveDialogBody className={'space-y-3'}>
                            <InputForm name={'name'} label={t`Name`} />
                            <InputForm
                                name={'description'}
                                label={t`Description`}
                            />
                            {settings && (
                                <p
                                    className={
                                        'text-hint text-muted-foreground tabular-nums'
                                    }
                                >
                                    {describePresetPlacement(settings)} ·{' '}
                                    {describePresetSettings(settings)}
                                </p>
                            )}
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter className={'mt-4'}>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant={'ghost'} type={'button'}>
                                        <Trans>Cancel</Trans>
                                    </Button>
                                }
                            />
                            <FormButton>
                                <Trans>Save preset</Trans>
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default SavePresetDialog
