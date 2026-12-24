import type { SSHKey } from '@/features/account/types.ts'
import type { ReinstallServerInput } from '@/features/servers/detail/api.ts'
import { describeSSHKey } from '@/features/servers/security/api.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useEffect } from 'react'
import { useFormContext } from 'react-hook-form'

import { Checkbox } from '@/components/ui/Checkbox'
import { Field, FieldDescription, FieldTitle } from '@/components/ui/Field'
import { Label } from '@/components/ui/Label'

interface Props {
    /** The account's. */
    keys: SSHKey[]
    /**
     * The keys of a failed install, none of them included. Left out, all of the
     * account's are ticked.
     */
    initial?: string[]
}

/** The keys for a first install, or for another try at one. */
const SSHKeysField = ({ keys, initial }: Props) => {
    const { t } = useLingui()
    const { setValue, watch } = useFormContext<ReinstallServerInput>()
    const chosen = watch('sshKeys')

    useEffect(() => {
        setValue('sshKeys', initial ?? keys.map(key => key.publicKey))
        // Once, or it ticks them again: a refetch hands over a new list, and the
        // form's context is another object after every change.
    }, [setValue])

    const toggle = (publicKey: string, isChosen: boolean) =>
        setValue(
            'sshKeys',
            isChosen
                ? [...chosen, publicKey]
                : chosen.filter(key => key !== publicKey)
        )

    const options = [
        ...keys.map(({ id, publicKey, name }) => ({ id, publicKey, name })),
        // An administrator can start an install with keys that aren't saved in
        // the account. They're listed, so that none is installed unseen.
        ...(initial ?? [])
            .filter(key => !keys.some(({ publicKey }) => publicKey === key))
            .map(publicKey => ({
                id: publicKey,
                publicKey,
                name: describeSSHKey(publicKey).comment ?? t`One-off key`,
            })),
    ]

    return (
        <Field>
            <FieldTitle>
                <Trans>SSH keys</Trans>
            </FieldTitle>
            <div className={'flex flex-col gap-2'}>
                {options.map(({ id, publicKey, name }) => (
                    <Label
                        key={id}
                        className={'flex items-center gap-2 font-normal'}
                    >
                        <Checkbox
                            checked={chosen.includes(publicKey)}
                            onCheckedChange={checked =>
                                toggle(publicKey, checked)
                            }
                        />
                        <bdi className={'truncate'}>{name}</bdi>
                    </Label>
                ))}
            </div>
            <FieldDescription>
                <Trans>With a key, the password is optional.</Trans>
            </FieldDescription>
        </Field>
    )
}

export default SSHKeysField
