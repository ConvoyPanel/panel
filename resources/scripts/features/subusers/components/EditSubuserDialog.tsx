import { accessLevelOf } from '@/features/subusers/access-levels.ts'
import { subuserQueries, updateSubuser } from '@/features/subusers/api.ts'
import AccessPicker from '@/features/subusers/components/AccessPicker.tsx'
import {
    type Subuser,
    type SubuserPermissionsInput,
    subuserPermissionsSchema,
} from '@/features/subusers/types.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'

import { queryClient } from '@/lib/query-client.ts'

import { Button } from '@/components/ui/Button'
import { Form, FormButton } from '@/components/ui/Form'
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

interface Props {
    server: string
    subuser: Subuser | null
    close: () => void
}

const EditSubuserDialog = ({ server, subuser, close }: Props) => {
    const { t } = useLingui()
    const form = useForm<SubuserPermissionsInput>({
        resolver: zodResolver(subuserPermissionsSchema),
        values: {
            level: accessLevelOf(subuser?.permissions ?? []),
            permissions: subuser?.permissions ?? [],
        },
    })

    const { mutateAsync: save } = useMutation({
        mutationFn: (data: SubuserPermissionsInput) =>
            updateSubuser(server, subuser!.uuid, data),
    })

    const onSubmit = async (data: SubuserPermissionsInput) => {
        try {
            await save(data)
            await queryClient.invalidateQueries({
                queryKey: subuserQueries.all(server),
            })

            toast.add({ title: t`Access updated`, type: 'success' })
            close()
        } catch {
            // The access picker has no field for what the server refuses, so
            // this toast is the only message.
            toast.add({ title: t`Couldn't update access`, type: 'error' })
        }
    }

    return (
        <ResponsiveDialog
            open={subuser !== null}
            onOpenChange={open => !open && close()}
        >
            <ResponsiveDialogContent className={'@container sm:max-w-lg'}>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        {subuser?.name}
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form noValidate onSubmit={form.handleSubmit(onSubmit)}>
                        <ResponsiveDialogBody className={'flex flex-col gap-5'}>
                            <AccessPicker />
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
                                <Trans>Save</Trans>
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default EditSubuserDialog
