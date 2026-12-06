import UpdateStatusCard from '@/features/updates/components/UpdateStatusCard.tsx'
import { createLazyFileRoute } from '@tanstack/react-router'

import { Heading } from '@/components/ui/Typography'

const UpdateSettingsPage = () => (
    <div className={'mx-auto flex w-full max-w-180 flex-col gap-5'}>
        <Heading>Updates</Heading>
        <UpdateStatusCard />
    </div>
)

export const Route = createLazyFileRoute('/_app/admin/settings/updates')({
    component: UpdateSettingsPage,
})
