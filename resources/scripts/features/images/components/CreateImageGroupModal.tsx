import {
    createImageGroup,
    imageGroupQueries,
    imageGroupSchema,
} from '@/features/images/api.ts'
import ImageIconSelect from '@/features/images/components/ImageIconSelect.tsx'
import useAfterClose from '@/hooks/use-after-close.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { ImageGroup } from '@/types/image.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { IconPlus } from '@tabler/icons-react'
import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import { Form, FormButton } from '@/components/ui/Form'
import { CheckboxForm, InputForm, TextareaForm } from '@/components/ui/Forms'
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

const CreateImageGroupModal = () => {
    const mutate = useQueryMutator<ImageGroup[]>(
        imageGroupQueries.list({}).queryKey
    )
    const [open, setOpen] = useState(false)

    const form = useForm<z.input<typeof imageGroupSchema>>({
        resolver: zodResolver(imageGroupSchema),
        defaultValues: {
            name: '',
            description: '',
            icon: null,
            isAdminOnly: false,
            sortOrder: 0,
        },
    })

    const [afterClose, onOpenChangeComplete] = useAfterClose()

    const submit = async (data: z.input<typeof imageGroupSchema>) => {
        try {
            const imageGroup = await createImageGroup(
                data as z.infer<typeof imageGroupSchema>
            )

            await mutate(currentData => {
                if (!currentData) return
                return [...currentData, imageGroup].sort((a, b) =>
                    a.name.localeCompare(b.name)
                )
            }, false)

            afterClose(() => form.reset())
            setOpen(false)
            toast.add({
                title: 'Image group added',
                type: 'success',
            })
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({
                    title: 'Couldn’t save the image group.',
                    type: 'error',
                })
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
                        <IconPlus className={'size-4'} /> Add image group
                    </Button>
                }
            />
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        Add image group
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit)}>
                        <ResponsiveDialogBody className={'space-y-4'}>
                            <InputForm name={'name'} label={'Name'} />
                            <TextareaForm
                                name={'description'}
                                label={'Description'}
                                description={'Customers see this.'}
                            />
                            <ImageIconSelect />
                            <InputForm
                                name={'sortOrder'}
                                label={'Sort order'}
                                type={'number'}
                                min={0}
                                description={'Lower first. Ties sort by name.'}
                            />
                            <CheckboxForm
                                name={'isAdminOnly'}
                                label={'Admin only'}
                                description={'Hidden from customers.'}
                            />
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter className={'mt-4'}>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant={'ghost'} type={'button'}>
                                        Cancel
                                    </Button>
                                }
                            />
                            <FormButton>Add image group</FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default CreateImageGroupModal
