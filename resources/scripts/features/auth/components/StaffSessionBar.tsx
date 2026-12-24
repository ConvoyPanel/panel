import { returnToOwnAccount, useUser } from '@/features/auth/api.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'

import { Button } from '@/components/ui/Button'
import { StatusDot } from '@/components/ui/Status'
import { toast } from '@/components/ui/Toast'

/**
 * Whose account staff are in after "Sign in as", above every page, with the
 * way back to their own. `--app-bar` in app.css is its height, for everything
 * that is pinned to the top of the window.
 */
const StaffSessionBar = () => {
    const { t } = useLingui()
    const { data: user } = useUser()

    const { mutate, isPending, isSuccess } = useMutation({
        mutationFn: returnToOwnAccount,
        // A new page, so nothing of the customer's stays in memory. It asks
        // for a sign-in when staff can't be let back in without one.
        onSuccess: () => window.location.assign(`/admin/users/${user?.id}`),
        onError: e =>
            toast.add({
                title: t`Couldn't go back to your account`,
                description: getApiErrorReason(e),
                type: 'error',
            }),
    })

    if (!user?.isStaffSession) return null

    return (
        <div
            role={'region'}
            aria-label={t`Signed in as another user`}
            data-slot={'staff-session-bar'}
            className={
                'bg-background sticky top-0 z-40 flex h-(--app-bar) items-center justify-between gap-4 border-b pr-2 pl-4 sm:pl-[18px]'
            }
        >
            <StatusDot tone={'warning'} className={'text-foreground min-w-0'}>
                <span className={'truncate'}>
                    <Trans>
                        Signed in as{' '}
                        <span className={'font-medium'}>
                            <bdi>{user.name}</bdi>
                        </span>
                    </Trans>
                </span>
            </StatusDot>
            <Button
                variant={'outline'}
                size={'sm'}
                className={'shrink-0'}
                loading={isPending || isSuccess}
                onClick={() => mutate()}
            >
                <Trans>Back to your account</Trans>
            </Button>
        </div>
    )
}

export default StaffSessionBar
