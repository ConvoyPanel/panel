import {
    renameServer,
    renameServerSchema,
    serverQueries,
} from '@/features/servers/detail/api.ts'
import type { Server } from '@/types/server.ts'
import { getApiErrorMessage, handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useParams } from '@tanstack/react-router'
import { useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { queryClient } from '@/lib/query-client.ts'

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
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

type RenameInput = z.infer<typeof renameServerSchema>

interface Props {
    server: Server
    open: boolean
    onOpenChange: (open: boolean) => void
}

/** The server's name and hostname, from the overview's ⋯ menu. */
const RenameServerDialog = ({ server, open, onOpenChange }: Props) => {
    const { t } = useLingui()
    // The route's key, short or full, which the server's cache is kept under.
    const { serverUuid } = useParams({ strict: false }) as {
        serverUuid: string
    }

    const form = useForm<RenameInput>({
        resolver: zodResolver(renameServerSchema),
        defaultValues: { name: server.name, hostname: server.hostname },
    })

    // Reopening starts from what the server is called now.
    useEffect(() => {
        if (open) form.reset({ name: server.name, hostname: server.hostname })
    }, [open, form, server.name, server.hostname])

    const submit = async (data: RenameInput) => {
        try {
            await renameServer(server.uuid, data)
            await queryClient.invalidateQueries({
                queryKey: serverQueries.all(serverUuid),
                exact: true,
            })
            onOpenChange(false)
            toast.add({
                title: t`Server renamed`,
                description:
                    data.hostname !== server.hostname
                        ? t`The hostname changes inside the server the next time it restarts.`
                        : undefined,
                type: 'success',
            })
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({
                    title: t`Couldn’t rename the server`,
                    description: getApiErrorMessage(e, '') || undefined,
                    type: 'error',
                })
            }
        }
    }

    return (
        <ResponsiveDialog open={open} onOpenChange={onOpenChange}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Rename server</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form
                        onSubmit={form.handleSubmit(submit)}
                        className={'contents'}
                    >
                        <ResponsiveDialogBody className={'flex flex-col gap-4'}>
                            <InputForm
                                name={'name'}
                                label={t`Name`}
                                autoComplete={'off'}
                                data-1p-ignore
                                data-lpignore={'true'}
                                data-bwignore
                                data-form-type={'other'}
                            />
                            <InputForm
                                name={'hostname'}
                                label={t`Hostname`}
                                autoComplete={'off'}
                                description={t`A new hostname applies inside the server the next time it restarts.`}
                            />
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant={'ghost'} type={'button'}>
                                        <Trans>Cancel</Trans>
                                    </Button>
                                }
                            />
                            <FormButton disabled={!form.formState.isDirty}>
                                <Trans>Rename</Trans>
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default RenameServerDialog
