import {
    getServer,
    refreshServerTags,
    serverGeneralSchema,
    serverQueries,
    updateServerGeneral,
    updateServerTags,
} from '@/features/servers/admin/api.ts'
import UserPicker from '@/features/servers/components/admin/Create/pickers/UserPicker.tsx'
import ServerTagsField from '@/features/servers/components/admin/detail/ServerTagsField.tsx'
import { useUser, userQueries } from '@/features/users/api.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { Server } from '@/types/server.ts'
import { isolate } from '@/utils/bidi.ts'
import { keepEdits, pickDirty } from '@/utils/forms.ts'
import { getApiErrorReason, handleFormErrors } from '@/utils/http.ts'
import { applyListChange, listChange } from '@/utils/list.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { useEffect, useRef } from 'react'
import { useForm, useWatch } from 'react-hook-form'
import { z } from 'zod'

import { queryClient } from '@/lib/query-client.ts'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import {
    Card,
    CardContent,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
import { toast } from '@/components/ui/Toast'

type GeneralInput = z.infer<typeof serverGeneralSchema>

const valuesOf = (server: Server): GeneralInput => ({
    name: server.name,
    hostname: server.hostname,
    userId: String(server.userId),
    externalId: server.externalId ?? '',
    tags: server.tags,
})

/**
 * The name, hostname, owner, external ID and tags. They save through the
 * general-info endpoint, apart from the build form below. A new owner is confirmed first, since it
 * locks out the current owner and everyone the server is shared with.
 */
const ServerGeneralCard = ({ server }: { server: Server }) => {
    const { t } = useLingui()
    const confirm = useConfirmationStore(store => store.confirm)
    const mutateServer = useQueryMutator<Server>(
        serverQueries.detail(server.id).queryKey
    )
    const mutateServerLists = useQueryMutator(serverQueries.lists())

    const form = useForm<GeneralInput>({
        resolver: zodResolver(serverGeneralSchema),
        defaultValues: valuesOf(server),
    })
    const { isDirty, dirtyFields } = form.formState

    // The tags the edit started from: they're saved as a change to the list, so
    // a tag put on elsewhere in the meantime stays.
    const tagsBefore = useRef(server.tags)

    useEffect(() => {
        const change = listChange(tagsBefore.current, form.getValues('tags'))

        tagsBefore.current = server.tags
        form.reset(valuesOf(server), keepEdits)
        form.setValue('tags', applyListChange(server.tags, change), {
            shouldDirty: true,
        })
    }, [form, server])

    const ownerId = String(server.userId)
    const pickedId = useWatch({ control: form.control, name: 'userId' })
    const { data: owner } = useUser(server.userId)
    const { data: picked } = useUser(
        pickedId && pickedId !== ownerId ? Number(pickedId) : null
    )

    const { mutateAsync: save } = useMutation({
        mutationFn: async (data: GeneralInput) => {
            const { tags, ...general } = pickDirty(data, dirtyFields)

            if (tags) {
                await updateServerTags({
                    servers: [server.uuid],
                    ...listChange(tagsBefore.current, tags),
                })
            }

            return Object.keys(general).length > 0
                ? updateServerGeneral(server.id, general)
                : getServer(server.id)
        },
    })

    const submit = async (data: GeneralInput) => {
        const ownerChanged = !!dirtyFields.userId && data.userId !== ownerId

        if (ownerChanged) {
            const name = isolate(server.name)
            const newOwner = isolate(picked?.name ?? '')
            const currentOwner = isolate(owner?.name ?? '')
            const ok = await confirm({
                title: t`Change the owner of ${name}?`,
                description:
                    newOwner && currentOwner
                        ? t`${newOwner} gets the server and its backups. ${currentOwner} and anyone it's shared with lose access. Passwords and SSH keys set on the server itself keep working until it's reinstalled.`
                        : t`The new owner gets the server and its backups. The current owner and anyone it's shared with lose access. Passwords and SSH keys set on the server itself keep working until it's reinstalled.`,
                confirmText: t`Change owner`,
                confirmButton: { variant: 'destructive' },
            })
            if (!ok) return
        }

        try {
            const updatedServer = await save(data)
            await mutateServer(() => updatedServer, false)
            await mutateServerLists()
            if (dirtyFields.tags) void refreshServerTags()
            form.reset(valuesOf(updatedServer))
            if (ownerChanged) {
                // Both accounts' server counts changed.
                await Promise.all(
                    [ownerId, data.userId].map(id =>
                        queryClient.invalidateQueries({
                            queryKey: userQueries.detail(Number(id)).queryKey,
                        })
                    )
                )
            }
            toast.add({
                title: ownerChanged ? t`Owner changed` : t`Server updated`,
                description:
                    data.hostname !== server.hostname
                        ? t`The hostname changes inside the server the next time it restarts.`
                        : undefined,
                type: 'success',
            })
        } catch (error) {
            if (!handleFormErrors(error, form.setError)) {
                toast.add({
                    title: t`Couldn't update the server`,
                    description: getApiErrorReason(error),
                    type: 'error',
                })
            }
        }
    }

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>General</Trans>
                </CardTitle>
            </CardHeader>
            <Form {...form} permission='servers.manage'>
                <form noValidate onSubmit={form.handleSubmit(submit)}>
                    <CardContent
                        className={'grid grid-cols-1 gap-4 @md:grid-cols-2'}
                    >
                        <InputForm
                            name={'name'}
                            technical
                            label={t`Name`}
                            autoComplete={'off'}
                            data-1p-ignore
                            data-lpignore={'true'}
                            data-bwignore
                            data-form-type={'other'}
                        />
                        <InputForm
                            name={'hostname'}
                            technical
                            label={t`Hostname`}
                            autoComplete={'off'}
                        />
                        <UserPicker />
                        <InputForm
                            name={'externalId'}
                            technical
                            label={t`External ID`}
                            autoComplete={'off'}
                        />
                        <div className={'@md:col-span-2'}>
                            <ServerTagsField />
                        </div>
                    </CardContent>
                    <CardFooter className={'justify-end'}>
                        <FormButton className={'flex'} disabled={!isDirty}>
                            <Trans>Save changes</Trans>
                        </FormButton>
                    </CardFooter>
                </form>
            </Form>
        </Card>
    )
}

export default ServerGeneralCard
