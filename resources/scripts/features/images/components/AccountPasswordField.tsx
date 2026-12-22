import { imageLoginAccount } from '@/features/images/login-account.ts'
import type { ImageDefinition } from '@/types/image.ts'
import { useLingui } from '@lingui/react/macro'

import { InputForm } from '@/components/ui/Forms'

/**
 * The password a new install gets, naming the account it is for. Which account
 * that is depends on the image, so the label is plain until one is picked.
 */
const AccountPasswordField = ({
    image,
}: {
    image: ImageDefinition | undefined
}) => {
    const { t } = useLingui()
    const account = image ? imageLoginAccount(image) : null

    return (
        <InputForm
            name={'accountPassword'}
            label={account ? t`Password for ${account}` : t`Password`}
            type={'password'}
            autoComplete={'new-password'}
            description={
                image && !account
                    ? t`For the image’s default user, such as debian or ubuntu. The image doesn’t set another account.`
                    : undefined
            }
        />
    )
}

export default AccountPasswordField
