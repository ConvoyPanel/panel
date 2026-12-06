import type { UserInvite } from '@/features/users/api.ts'

import { Button } from '@/components/ui/Button'
import CopyValue from '@/components/ui/CopyValue.tsx'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogContent,
    ResponsiveDialogDescription,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'

interface Props {
    invite: UserInvite | null
    title: string
    onClose: () => void
}

/**
 * A new invite link. It's shown rather than toasted because this is the only
 * time it's readable (the row stores a hash), and on an install with no mail
 * the link is the whole handover.
 */
const InviteLinkDialog = ({ invite, title, onClose }: Props) => (
    <ResponsiveDialog
        open={invite !== null}
        onOpenChange={open => !open && onClose()}
    >
        <ResponsiveDialogContent>
            <ResponsiveDialogHeader>
                <ResponsiveDialogTitle>{title}</ResponsiveDialogTitle>
                <ResponsiveDialogDescription>
                    {invite?.emailed
                        ? 'Invitation emailed. The link is below too.'
                        : "Mail isn't set up. Send this link yourself."}
                </ResponsiveDialogDescription>
            </ResponsiveDialogHeader>
            {invite && (
                <ResponsiveDialogBody className={'flex flex-col gap-2'}>
                    <CopyValue
                        variant={'field'}
                        label={'invitation link'}
                        value={invite.link}
                    />
                    <p className={'text-hint text-muted-foreground'}>
                        Single use. Expires{' '}
                        {new Date(invite.expiresAt).toLocaleDateString()}.
                    </p>
                </ResponsiveDialogBody>
            )}
            <ResponsiveDialogFooter>
                <Button onClick={onClose}>Done</Button>
            </ResponsiveDialogFooter>
        </ResponsiveDialogContent>
    </ResponsiveDialog>
)

export default InviteLinkDialog
