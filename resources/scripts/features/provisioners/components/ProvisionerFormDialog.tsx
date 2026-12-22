import {
    FIELD_KEY_PATTERN,
    type ProvisionerInput,
    fieldEnvName,
    provisionerQueries,
    provisionerSchema,
    useCreateProvisionerMutation,
    useUpdateProvisionerMutation,
} from '@/features/provisioners/api.ts'
import type { Provisioner } from '@/features/provisioners/types.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconPlus, IconTrash } from '@tabler/icons-react'
import {
    useFieldArray,
    useForm,
    useFormContext,
    useWatch,
} from 'react-hook-form'

import { queryClient } from '@/lib/query-client.ts'

import { Button } from '@/components/ui/Button'
import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { Form, FormButton } from '@/components/ui/Form'
import {
    CheckboxItemForm,
    InputForm,
    TextareaForm,
} from '@/components/ui/Forms'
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

/** `'new'` opens an empty form; a provisioner opens it for editing. */
export type ProvisionerDialogTarget =
    | { mode: 'new' }
    | { mode: 'edit'; provisioner: Provisioner }

interface Props {
    target: ProvisionerDialogTarget | null
    close: () => void
}

/** Every variable the runner sets, as ProvisionerEnvironment builds them. */
const SERVER_VARIABLES = [
    'CONVOY_SERVER_UUID',
    'CONVOY_SERVER_NAME',
    'CONVOY_HOSTNAME',
    'CONVOY_IPV4',
    'CONVOY_IPV4_GATEWAY',
    'CONVOY_IPV6',
    'CONVOY_IPV6_GATEWAY',
    'CONVOY_CPU',
    'CONVOY_MEMORY',
    'CONVOY_DISK',
    'CONVOY_IMAGE',
]

const ScriptHint = () => {
    const variables = SERVER_VARIABLES.join(', ')

    return (
        <Trans>
            Runs as root on the first boot, with {variables} set. Memory and
            disk are in bytes.
        </Trans>
    )
}

const FieldRows = () => {
    const { t } = useLingui()
    const { control } = useFormContext<ProvisionerInput>()
    const { fields, append, remove } = useFieldArray({
        control,
        name: 'fields',
    })
    const values = useWatch({ control, name: 'fields' })

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Fields</Trans>
                </CardTitle>
                <CardAction>
                    <Button
                        type={'button'}
                        variant={'ghost'}
                        disabled={fields.length >= 20}
                        onClick={() =>
                            append({ key: '', label: '', required: false })
                        }
                    >
                        <IconPlus className={'size-4'} />{' '}
                        <Trans>Add field</Trans>
                    </Button>
                </CardAction>
            </CardHeader>

            {fields.length === 0 ? (
                <CardContent className={'text-muted-foreground'}>
                    <Trans>None</Trans>
                </CardContent>
            ) : (
                <CardContent variant={'rows'}>
                    {fields.map((field, index) => {
                        const key = values?.[index]?.key ?? ''

                        return (
                            <div
                                key={field.id}
                                className={
                                    'grid grid-cols-1 items-start gap-3 p-4 @md:grid-cols-[1fr_1fr_auto]'
                                }
                            >
                                <InputForm
                                    name={`fields.${index}.key`}
                                    label={t`Key`}
                                    autoComplete={'off'}
                                    spellCheck={false}
                                    description={
                                        FIELD_KEY_PATTERN.test(key)
                                            ? fieldEnvName(key)
                                            : undefined
                                    }
                                />
                                <InputForm
                                    name={`fields.${index}.label`}
                                    label={t`Label`}
                                    autoComplete={'off'}
                                />
                                <div
                                    className={
                                        'flex h-9 items-center justify-between gap-3 @md:mt-[26px]'
                                    }
                                >
                                    <CheckboxItemForm
                                        name={`fields.${index}.required`}
                                        label={t`Required`}
                                    />
                                    <Button
                                        type={'button'}
                                        variant={'ghost'}
                                        size={'icon'}
                                        className={'text-danger-text'}
                                        onClick={() => remove(index)}
                                        aria-label={t`Remove field`}
                                    >
                                        <IconTrash className={'size-4'} />
                                    </Button>
                                </div>
                            </div>
                        )
                    })}
                </CardContent>
            )}
        </Card>
    )
}

const ProvisionerFormDialog = ({ target, close }: Props) => {
    const { t } = useLingui()
    const editing = target?.mode === 'edit' ? target.provisioner : null
    const name = editing?.name

    const form = useForm<ProvisionerInput>({
        resolver: zodResolver(provisionerSchema),
        values: {
            name: editing?.name ?? '',
            description: editing?.description ?? '',
            script: editing?.script ?? '#!/bin/sh\nset -eu\n\n',
            fields: editing?.fields ?? [],
        },
    })

    const create = useCreateProvisionerMutation()
    const update = useUpdateProvisionerMutation(editing?.uuid ?? '')

    const submit = async (data: ProvisionerInput) => {
        try {
            if (editing) {
                await update.mutateAsync(data)
            } else {
                await create.mutateAsync(data)
            }

            await queryClient.invalidateQueries({
                queryKey: provisionerQueries.all(),
            })

            toast.add({
                title: editing ? t`Provisioner saved` : t`Provisioner added`,
                type: 'success',
            })
            close()
        } catch (error) {
            if (!handleFormErrors(error, form.setError)) {
                toast.add({
                    title: t`Couldn’t save the provisioner.`,
                    type: 'error',
                })
            }
        }
    }

    return (
        <ResponsiveDialog
            open={target !== null}
            onOpenChange={open => !open && close()}
        >
            <ResponsiveDialogContent className={'@container sm:max-w-3xl'}>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        {editing ? (
                            <Trans>
                                Edit <bdi>{name}</bdi>
                            </Trans>
                        ) : (
                            <Trans>Add provisioner</Trans>
                        )}
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit)}>
                        <ResponsiveDialogBody className={'flex flex-col gap-4'}>
                            <InputForm
                                name={'name'}
                                label={t`Name`}
                                autoComplete={'off'}
                            />
                            <InputForm
                                name={'description'}
                                label={t`Description`}
                                autoComplete={'off'}
                            />
                            <TextareaForm
                                name={'script'}
                                label={t`Script`}
                                // A shell script: indentation is part of it.
                                className={'min-h-64 font-mono text-xs'}
                                spellCheck={false}
                                description={<ScriptHint />}
                            />
                            <FieldRows />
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
                                {editing ? (
                                    <Trans>Save changes</Trans>
                                ) : (
                                    <Trans>Add provisioner</Trans>
                                )}
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default ProvisionerFormDialog
