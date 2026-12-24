import type { SSHKey } from '@/features/account/types.ts'
import type { ReinstallServerInput } from '@/features/servers/detail/api.ts'
import { Trans } from '@lingui/react/macro'
import { useEffect } from 'react'
import { useFormContext } from 'react-hook-form'

import { Checkbox } from '@/components/ui/Checkbox'
import { Field, FieldDescription, FieldTitle } from '@/components/ui/Field'
import { Label } from '@/components/ui/Label'

/** The account's keys for a first install, all of them ticked. */
const SSHKeysField = ({ keys }: { keys: SSHKey[] }) => {
    const form = useFormContext<ReinstallServerInput>()
    const chosen = form.watch('sshKeys')

    useEffect(() => {
        form.setValue(
            'sshKeys',
            keys.map(key => key.publicKey)
        )
        // Once: a refetch hands over a new list, which would tick them again.
    }, [form])

    const toggle = (publicKey: string, isChosen: boolean) =>
        form.setValue(
            'sshKeys',
            isChosen
                ? [...chosen, publicKey]
                : chosen.filter(key => key !== publicKey)
        )

    return (
        <Field>
            <FieldTitle>
                <Trans>SSH keys</Trans>
            </FieldTitle>
            <div className={'flex flex-col gap-2'}>
                {keys.map(key => (
                    <Label
                        key={key.id}
                        className={'flex items-center gap-2 font-normal'}
                    >
                        <Checkbox
                            checked={chosen.includes(key.publicKey)}
                            onCheckedChange={checked =>
                                toggle(key.publicKey, checked)
                            }
                        />
                        <bdi className={'truncate'}>{key.name}</bdi>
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
