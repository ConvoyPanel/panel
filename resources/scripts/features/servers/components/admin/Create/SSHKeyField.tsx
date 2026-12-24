import { imageLoginAccount } from '@/features/images/login-account.ts'
import type { ImageDefinition } from '@/types/image.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useEffect } from 'react'
import { useFormContext } from 'react-hook-form'

import { InputForm } from '@/components/ui/Forms'

/** A public key for the new server. With one, the password can be left out. */
const SSHKeyField = ({ image }: { image: ImageDefinition | undefined }) => {
    const { t } = useLingui()
    const { setValue, getValues } = useFormContext()
    // Windows signs in with a password.
    const isWindows = !!image && imageLoginAccount(image) === 'Administrator'

    useEffect(() => {
        if (isWindows && getValues('sshKey')) setValue('sshKey', '')
    }, [isWindows, getValues, setValue])

    if (isWindows) return null

    return (
        <InputForm
            name={'sshKey'}
            technical
            label={t`SSH key`}
            labelAction={
                <span className={'text-hint text-faint'}>
                    <Trans>Optional</Trans>
                </span>
            }
            placeholder={'ssh-ed25519 …'}
            autoComplete={'off'}
        />
    )
}

export default SSHKeyField
