import { useImageDefinitions } from '@/features/images/definitions/api.ts'
import ProvisionerFieldInputs from '@/features/provisioners/components/ProvisionerFieldInputs.tsx'
import { useEffect, useRef } from 'react'
import { useFormContext, useWatch } from 'react-hook-form'

/**
 * The values the chosen image's provisioners ask for, when it asks for any.
 * Cleared when the image changes, so a key one image asked for is never sent
 * with another.
 */
const ProvisionerFields = () => {
    const { setValue } = useFormContext()
    const [imageGroupId, imageUuid] = useWatch({
        name: ['imageGroupId', 'imageUuid'],
    })
    const { data: images } = useImageDefinitions(imageGroupId || null, {})
    const fields =
        images?.find(image => image.uuid === imageUuid)?.provisionerFields ?? []
    const previous = useRef(imageUuid)

    useEffect(() => {
        if (previous.current === imageUuid) return

        previous.current = imageUuid
        setValue('provisionerFields', {})
    }, [imageUuid, setValue])

    if (fields.length === 0) return null

    return <ProvisionerFieldInputs fields={fields} />
}

export default ProvisionerFields
