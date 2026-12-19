import {
    createImageDefinition,
    imageDefinitionQueries,
    imageDefinitionSchema,
} from '@/features/images/definitions/api.ts'
import { OSTYPE_ITEMS } from '@/features/images/ostypes'
import ProvisionerPicker from '@/features/provisioners/components/ProvisionerPicker.tsx'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { ImageGroup } from '@/types/image.ts'
import { ImageDefinition } from '@/types/image.ts'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import { Form, FormButton } from '@/components/ui/Form'
import {
    CheckboxForm,
    InputForm,
    SelectForm,
    TextareaForm,
} from '@/components/ui/Forms'
import { toast } from '@/components/ui/Toast'

interface Props {
    imageGroup: ImageGroup
    onClose: () => void
}

const CreateImageCard = ({ imageGroup, onClose }: Props) => {
    const mutate = useQueryMutator<ImageDefinition[]>(
        imageDefinitionQueries.list(imageGroup.uuid, {}).queryKey
    )

    const form = useForm({
        resolver: zodResolver(imageDefinitionSchema),
        defaultValues: {
            name: '',
            description: '',
            // Sensible for the overwhelming majority of images, and the whole
            // hardware profile follows from it — so the form opens answered
            // rather than blank.
            ostype: 'l26',
            hardware: {},
            sortOrder: 0,
            isAdminOnly: false,
            provisionerUuids: [],
        },
    })

    const ostype: string = form.watch('ostype') ?? 'l26'

    const submit = async (data: z.infer<typeof imageDefinitionSchema>) => {
        try {
            // Provisioners cannot run on Windows, so picking it drops any
            // already chosen rather than failing on a disabled field.
            const image = await createImageDefinition(
                imageGroup.uuid,
                data.ostype.startsWith('win')
                    ? { ...data, provisionerUuids: [] }
                    : data
            )

            await mutate(definitions => {
                if (!definitions) return definitions
                return [...definitions, image].sort((a, b) =>
                    a.name.localeCompare(b.name)
                )
            })

            onClose()
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({ title: 'Couldn’t add the image.', type: 'error' })
            }
        }
    }

    return (
        <Form {...form}>
            <form
                className={'flex flex-col gap-4 p-4'}
                onSubmit={form.handleSubmit(submit as any)}
            >
                <InputForm name={'name'} label={'Name'} />
                <TextareaForm
                    name={'description'}
                    label={'Description'}
                    description={'Customers see this.'}
                />
                <SelectForm
                    name={'ostype'}
                    label={'Operating system'}
                    description={'Must match the guest.'}
                    items={OSTYPE_ITEMS}
                />
                <ProvisionerPicker
                    name={'provisionerUuids'}
                    unavailableReason={
                        ostype.startsWith('win')
                            ? 'Provisioners run on Linux images only.'
                            : undefined
                    }
                />
                <CheckboxForm
                    name={'isAdminOnly'}
                    label={'Admin only'}
                    description={'Hidden from customers.'}
                />

                <div className={'flex justify-end gap-2'}>
                    <Button
                        variant={'ghost'}
                        onClick={() => onClose()}
                        type={'button'}
                    >
                        Cancel
                    </Button>
                    <FormButton>Add image</FormButton>
                </div>
            </form>
        </Form>
    )
}

export default CreateImageCard
