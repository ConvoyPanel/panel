import AddressText from '@/features/servers/components/AddressText.tsx'
import useClipboard from '@/hooks/use-clipboard.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconCheck, IconCopy, IconEye, IconEyeOff } from '@tabler/icons-react'
import { useState } from 'react'

import { Button } from '@/components/ui/Button'
import {
    Card,
    CardAction,
    CardContent,
    CardDetail,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'

export interface ServerLogin {
    address: string | null
    /** Null when the image leaves it to its distribution's default user. */
    user: string | null
    /** Null with only an SSH key. */
    password: string | null
}

/** How to sign in to a server that was just created, to pass on. */
const LoginDetails = ({ address, user, password }: ServerLogin) => {
    const { t } = useLingui()
    const { copy, copied } = useClipboard({ timeout: 1400 })
    const [isShown, setIsShown] = useState(false)

    const text = [
        address && t`Address: ${address}`,
        user && t`User: ${user}`,
        password && t`Password: ${password}`,
    ]
        .filter(Boolean)
        .join('\n')

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Login details</Trans>
                </CardTitle>
                {text && (
                    <CardAction>
                        <Button
                            type={'button'}
                            variant={'outline'}
                            size={'sm'}
                            onClick={() => copy(text)}
                        >
                            {copied ? <IconCheck /> : <IconCopy />}
                            {copied ? t`Copied` : t`Copy`}
                        </Button>
                    </CardAction>
                )}
            </CardHeader>
            <CardContent variant={'rows'} as={'dl'}>
                <CardDetail
                    label={t`Address`}
                    valueClassName={'[overflow-wrap:anywhere]'}
                >
                    {address ? <AddressText address={address} /> : t`None`}
                </CardDetail>
                <CardDetail label={t`User`}>
                    {user ?? t`The image’s default user`}
                </CardDetail>
                {password && (
                    <CardDetail label={t`Password`}>
                        <span className={'-mr-2 flex items-center gap-1'}>
                            <span
                                className={'min-w-0 [overflow-wrap:anywhere]'}
                            >
                                {isShown ? password : '••••••••••••'}
                            </span>
                            <Button
                                type={'button'}
                                variant={'ghost'}
                                size={'icon-sm'}
                                aria-label={
                                    isShown
                                        ? t`Hide password`
                                        : t`Show password`
                                }
                                onClick={() => setIsShown(shown => !shown)}
                            >
                                {isShown ? <IconEyeOff /> : <IconEye />}
                            </Button>
                        </span>
                    </CardDetail>
                )}
            </CardContent>
        </Card>
    )
}

export default LoginDetails
