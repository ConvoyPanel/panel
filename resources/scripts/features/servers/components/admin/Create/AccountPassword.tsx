import AccountPasswordField from '@/features/images/components/AccountPasswordField.tsx'
import { useImageDefinitions } from '@/features/images/definitions/api.ts'
import { useWatch } from 'react-hook-form'

/** The new server's password, for the account of the image in the form. */
const AccountPassword = () => {
    const [imageGroupId, imageUuid] = useWatch({
        name: ['imageGroupId', 'imageUuid'],
    })
    const { data: images } = useImageDefinitions(imageGroupId || null, {})

    return (
        <AccountPasswordField
            image={images?.find(image => image.uuid === imageUuid)}
        />
    )
}

export default AccountPassword
