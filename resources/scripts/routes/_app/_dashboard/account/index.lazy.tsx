import ProfileCard from '@/features/account/components/ProfileCard.tsx'
import { Trans } from '@lingui/react/macro'
import { createLazyFileRoute } from '@tanstack/react-router'

import { Heading } from '@/components/ui/Typography'

// One column at the settings width (Settings board), so a label and its
// control stay near each other on a wide screen.
const Profile = () => (
    <div className={'mx-auto flex w-full max-w-180 flex-col gap-5'}>
        <Heading>
            <Trans>Profile</Trans>
        </Heading>
        <ProfileCard />
    </div>
)

export const Route = createLazyFileRoute('/_app/_dashboard/account/')({
    component: Profile,
})
