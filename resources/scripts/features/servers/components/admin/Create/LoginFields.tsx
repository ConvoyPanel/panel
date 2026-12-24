import AccountPasswordField from '@/features/images/components/AccountPasswordField.tsx'
import { useImageDefinitions } from '@/features/images/definitions/api.ts'
import { useWatch } from 'react-hook-form'

import SSHKeyField from './SSHKeyField'

/** The new server's password and SSH key, for the account of the image in the form. */
const LoginFields = () => {
    const [imageGroupId, imageUuid] = useWatch({
        name: ['imageGroupId', 'imageUuid'],
    })
    const { data: images } = useImageDefinitions(imageGroupId || null, {})
    const image = images?.find(image => image.uuid === imageUuid)

    return (
        <>
            <AccountPasswordField image={image} />
            <SSHKeyField image={image} />
        </>
    )
}

export default LoginFields
