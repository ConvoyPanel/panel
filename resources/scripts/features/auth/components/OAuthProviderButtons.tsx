import { oauthProviders, oauthRedirectUrl } from '@/features/auth/oauth.ts'
import { Trans } from '@lingui/react/macro'
import {
    type Icon,
    IconBrandGithub,
    IconBrandGitlab,
    IconBrandGoogle,
    IconLogin2,
} from '@tabler/icons-react'

import { Button } from '@/components/ui/Button'

interface Props {
    // The SPA path to return to after a successful login (from the login page's `redirect` search).
    redirectTo?: string
}

const ICONS: Record<string, Icon> = {
    google: IconBrandGoogle,
    github: IconBrandGithub,
    gitlab: IconBrandGitlab,
}

const OAuthProviderButtons = ({ redirectTo }: Props) => {
    const providers = oauthProviders()

    if (providers.length === 0) {
        return null
    }

    return (
        <div className='flex w-full flex-col gap-2'>
            {providers.map(provider => {
                const ProviderIcon = ICONS[provider.id] ?? IconLogin2
                const name = provider.label

                return (
                    <Button
                        key={provider.id}
                        type='button'
                        variant='outline'
                        className='w-full'
                        onClick={() => {
                            window.location.href = oauthRedirectUrl(
                                provider.id,
                                redirectTo
                            )
                        }}
                    >
                        <ProviderIcon className='size-4' />
                        <Trans>Continue with {name}</Trans>
                    </Button>
                )
            })}
        </div>
    )
}

export default OAuthProviderButtons
